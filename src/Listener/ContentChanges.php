<?php
declare(strict_types=1);

namespace DRESeo\Listener;

use DRESeo\Service\DefaultSite;
use DRESeo\Service\PageSeoStore;
use DRESeo\Service\PingQueue;
use DRESeo\Service\ProjectResolver;
use DRESeo\Service\SettingsGate;
use DRESeo\Service\SiteHosts;
use DRESeo\Service\SiteScope;
use DRESeo\Service\SitemapGenerator;
use Laminas\EventManager\EventInterface;
use Omeka\Api\Representation\AbstractResourceEntityRepresentation;
use Omeka\Api\Representation\ItemSetRepresentation;
use Omeka\Api\Representation\SitePageRepresentation;
use Omeka\Api\Representation\SiteRepresentation;
use Omeka\Api\Request as ApiRequest;
use Psr\Container\ContainerInterface;

/**
 * What a save does to the module's view of the site: the sitemap cache is
 * told of the change, and a public item, item set or default-site page that
 * is created, edited, made private or deleted is queued for IndexNow.
 *
 * The API listeners of the Module delegate here. The pre-events note what the
 * post-events can no longer read: the visibility a record had before an
 * update, and the URL of a record being deleted. Those notes are the only
 * state, held in maps keyed by the API request object, so an entry lives
 * exactly as long as its request (batch operations finalize each sub-request
 * separately). The services are fetched when an event needs them, so a
 * request that saves nothing builds none of them, and nothing here may make
 * the save fail.
 */
final class ContentChanges
{
    /**
     * Whether the record an update changes was public before.
     *
     * @var \WeakMap<ApiRequest,bool>
     */
    private \WeakMap $wasPublic;

    /**
     * The URLs of a record a delete removes (one per indexed site that held it).
     *
     * @var \WeakMap<ApiRequest,list<string>>
     */
    private \WeakMap $deletedUrls;

    /**
     * The site ids affected by a delete (noted before Doctrine clears relations).
     *
     * @var \WeakMap<ApiRequest,list<int>>
     */
    private \WeakMap $deletedSites;

    public function __construct(private readonly ContainerInterface $services)
    {
        $this->wasPublic = new \WeakMap();
        $this->deletedUrls = new \WeakMap();
        $this->deletedSites = new \WeakMap();
    }

    /**
     * Note whether a record was public before an update changes it, so an
     * edit that makes it private can be pinged too. api.hydrate.pre is the
     * last point at which the entity still holds its stored visibility.
     *
     * @param EventInterface<object|string|null, array<mixed>|object> $event
     */
    public function noteVisibility(EventInterface $event): void
    {
        $request = $event->getParam('request');
        $entity = $event->getParam('entity');
        if (
            !$request instanceof ApiRequest
            || $request->getOperation() !== ApiRequest::UPDATE
            || !is_object($entity) || !method_exists($entity, 'isPublic')
        ) {
            return;
        }
        $this->wasPublic[$request] = (bool) $entity->isPublic();
    }

    /**
     * Note the URL of a public record about to be deleted, so engines recrawl
     * it and find it gone. By api.delete.post Doctrine has cleared the
     * entity's id, so the URL can no longer be built. The ping itself waits
     * for the post-event: a delete that fails pings nothing.
     *
     * @param EventInterface<object|string|null, array<mixed>|object> $event
     */
    public function noteDeletion(EventInterface $event): void
    {
        $request = $event->getParam('request');
        $adapter = $event->getTarget();
        if (!$request instanceof ApiRequest || !is_object($adapter) || !method_exists($adapter, 'findEntity')) {
            return;
        }
        $pingEnabled = $this->services->get(PingQueue::class)->isEnabled();
        $sitemapEnabled = $this->services->get(SettingsGate::class)->isOn('dre_seo_sitemap_enabled', true);
        if (!$pingEnabled && !$sitemapEnabled) {
            return;
        }
        try {
            $entity = $adapter->findEntity($request->getId(), $request);
        } catch (\Throwable $e) {
            return;
        }
        if (!is_object($entity)) {
            return;
        }
        $resource = $this->representation($adapter, $entity);
        if ($sitemapEnabled && $resource !== null) {
            $siteIds = $this->affectedSiteIds($resource);
            if ($siteIds !== null) {
                $this->deletedSites[$request] = $siteIds;
            }
        }
        if (!$pingEnabled) {
            return;
        }
        if (method_exists($entity, 'isPublic') && !$entity->isPublic()) {
            return;
        }
        $urls = $resource !== null ? $this->resourcePublicUrls($resource) : [];
        if ($urls !== []) {
            $this->deletedUrls[$request] = $urls;
        }
    }

    /**
     * A record a save changed: invalidate the affected sites' sitemaps, then
     * queue the record for IndexNow — a created or updated one when it is
     * public, so engines crawl the change, or when it has just been made
     * private, so they recrawl the page and drop it; a deleted one at the URLs
     * noted before the deletion.
     *
     * @param EventInterface<object|string|null, array<mixed>|object> $event
     */
    public function handleContentChange(EventInterface $event): void
    {
        // Read what the request's pre-events noted, whether or not a ping follows.
        $request = $event->getParam('request');
        $wasPublic = false;
        $deletedUrls = [];
        $deletedSites = null;
        if ($request instanceof ApiRequest) {
            $wasPublic = $this->wasPublic[$request] ?? false;
            $deletedUrls = $this->deletedUrls[$request] ?? [];
            $deletedSites = $this->deletedSites[$request] ?? null;
            unset($this->wasPublic[$request], $this->deletedUrls[$request], $this->deletedSites[$request]);
        }

        $pingEnabled = $this->services->get(PingQueue::class)->isEnabled();
        $sitemapEnabled = $this->services->get(SettingsGate::class)->isOn('dre_seo_sitemap_enabled', true);

        $isDelete = (string) $event->getName() === 'api.delete.post';
        $entity = null;
        $resource = null;
        if (!$isDelete && ($sitemapEnabled || $pingEnabled)) {
            $response = $event->getParam('response');
            $entity = is_object($response) && method_exists($response, 'getContent') ? $response->getContent() : null;
            if (is_object($entity)) {
                $resource = $this->representation($event->getTarget(), $entity);
            }
        }

        if ($sitemapEnabled) {
            $siteIds = $isDelete ? $deletedSites : ($resource !== null ? $this->affectedSiteIds($resource) : null);
            $this->invalidateSitemap($siteIds);
        }

        if (!$pingEnabled) {
            return;
        }
        if ($isDelete) {
            $urls = $deletedUrls;
        } else {
            if (!is_object($entity) || $resource === null) {
                return;
            }
            $isPublic = !method_exists($entity, 'isPublic') || $entity->isPublic();
            $urls = $isPublic || $wasPublic ? $this->resourcePublicUrls($resource) : [];
        }
        foreach ($urls as $url) {
            $this->queuePing($url);
        }
    }

    /**
     * A change that reshapes a sitemap without being one of its URLs: invalidate only.
     *
     * @param EventInterface<object|string|null, array<mixed>|object> $event
     */
    public function handleSitemapChange(EventInterface $event): void
    {
        $this->invalidateSitemap(null);
    }

    /**
     * Mark the sitemap cache changed — for the affected sites when known, or
     * globally when unknown — so changes settle (XmlCache::QUIET_PERIOD, five
     * minutes) before triggering a rebuild.
     *
     * @param list<int>|null $siteIds
     */
    private function invalidateSitemap(?array $siteIds = null): void
    {
        try {
            if (!$this->services->get(SettingsGate::class)->isOn('dre_seo_sitemap_enabled', true)) {
                return;
            }
            $generator = $this->services->get(SitemapGenerator::class);
            if ($siteIds === null) {
                $generator->markChanged(null);
                return;
            }
            foreach ($siteIds as $siteId) {
                $generator->markChanged($siteId);
            }
        } catch (\Throwable $e) {
            // never let SEO bookkeeping break a save
        }
    }

    /**
     * The API representation of an entity. The api.*.post events carry the
     * entity itself — the response is turned into a representation only
     * after they run — so it is built from the adapter.
     */
    private function representation(mixed $adapter, object $entity): ?object
    {
        if ($entity instanceof AbstractResourceEntityRepresentation || $entity instanceof SitePageRepresentation) {
            return $entity;
        }
        if (!is_object($adapter) || !method_exists($adapter, 'getRepresentation')) {
            return null;
        }
        try {
            return $adapter->getRepresentation($entity);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Put a URL in the outbox, then start a drain job if none was started in
     * the last quarter hour; the cron drains it in any case.
     */
    private function queuePing(string $url): void
    {
        try {
            $queue = $this->services->get(PingQueue::class);
            $queue->push($url);
            $queue->dispatchIfDue();
        } catch (\Throwable $e) {
            // SEO bookkeeping must never make the underlying resource save fail.
            try {
                $this->services->get('Omeka\Logger')->err('DRESeo: failed to queue an IndexNow URL.', [
                    'url' => $url,
                    'exception' => $e,
                ]);
            } catch (\Throwable) {
                // The logger itself is best-effort at this boundary.
            }
        }
    }

    /**
     * The URLs a record is pinged at: one per indexed sitemap site that holds
     * it. Only URLs the site's sitemap would list are pinged: not a page set
     * to noindex, not a record or item set outside the site, and not an item
     * set whose page redirects to its research project.
     *
     * Each URL names its site's home host ({@see SiteHosts::onHomeHost()}):
     * IndexNow takes one host per submission and checks the key on that
     * host, and a save made through the API on another name (a sync calling
     * an internal host) must not submit that name.
     *
     * @return list<string>
     */
    private function resourcePublicUrls(object $resource): array
    {
        if (!method_exists($resource, 'siteUrl')) {
            return [];
        }
        $sites = $this->targetSitemapSites();
        if ($sites === []) {
            return [];
        }
        $urls = [];
        $hosts = $this->services->has(SiteScope::class)
            ? $this->services->get(SiteScope::class)->hosts()
            : SiteHosts::fromContainer($this->services);
        foreach ($sites as $site) {
            $url = $this->resourceUrlForSite($resource, $site);
            if ($url !== null) {
                $url = $hosts->onHomeHost($url, (string) $site->slug());
            }
            if ($url !== null && !in_array($url, $urls, true)) {
                $urls[] = $url;
            }
        }
        return $urls;
    }

    private function resourceUrlForSite(object $resource, SiteRepresentation $site): ?string
    {
        try {
            if ($resource instanceof SitePageRepresentation) {
                if ((int) $resource->site()->id() !== (int) $site->id() || $this->isNoindexPage((int) $site->id(), (int) $resource->id())) {
                    return null;
                }
                return $resource->siteUrl($site->slug(), true);
            }
            if ($resource instanceof ItemSetRepresentation) {
                $setIds = SiteScope::siteItemSetIds($site);
                if ($setIds !== null && !isset($setIds[(int) $resource->id()])) {
                    return null;
                }
                if (
                    $this->services->has(ProjectResolver::class)
                    && $this->services->get(ProjectResolver::class)->redirectTarget($resource, $site) !== null
                ) {
                    return null;
                }
                return $resource->siteUrl($site->slug(), true);
            }
            $sites = method_exists($resource, 'sites') ? $resource->sites() : null;
            if (is_array($sites) && !array_key_exists((int) $site->id(), $sites)) {
                return null;
            }
            return $resource->siteUrl($site->slug(), true);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * The sites whose sitemap cache could be affected by `$resource`, or null
     * when site membership cannot be determined (falling back to global).
     *
     * @return list<int>|null
     */
    private function affectedSiteIds(object $resource): ?array
    {
        try {
            if ($resource instanceof SitePageRepresentation) {
                return [(int) $resource->site()->id()];
            }
            if ($resource instanceof ItemSetRepresentation) {
                if (!$this->services->has(SiteScope::class)) {
                    return null;
                }
                $ids = [];
                foreach ($this->services->get(SiteScope::class)->allSites() as $site) {
                    $setIds = SiteScope::siteItemSetIds($site);
                    if ($setIds === null) {
                        return null;
                    }
                    if (isset($setIds[(int) $resource->id()])) {
                        $ids[] = (int) $site->id();
                    }
                }
                return $ids;
            }
            if (method_exists($resource, 'sites')) {
                $sites = $resource->sites();
                if (is_array($sites)) {
                    $ids = [];
                    foreach ($sites as $key => $site) {
                        $ids[] = $site instanceof SiteRepresentation ? (int) $site->id() : (int) $key;
                    }
                    return array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
                }
            }
        } catch (\Throwable $e) {
            return null;
        }
        return null;
    }

    /** @return list<SiteRepresentation> */
    private function targetSitemapSites(): array
    {
        if ($this->services->has(SiteScope::class)) {
            return $this->services->get(SiteScope::class)->sitemapSites();
        }
        $default = $this->services->get(DefaultSite::class)->get();
        return $default !== null ? [$default] : [];
    }

    private function isNoindexPage(int $siteId, int $pageId): bool
    {
        return $this->services->has(PageSeoStore::class)
            && $this->services->get(PageSeoStore::class)->isNoindex($siteId, $pageId);
    }
}
