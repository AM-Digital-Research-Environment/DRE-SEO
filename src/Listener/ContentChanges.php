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
 * is created, edited, made private, taken off a site or deleted is queued for
 * IndexNow.
 *
 * The API listeners of the Module delegate here. The pre-events note what the
 * post-events can no longer read: where a record was before an update moved,
 * hid or renamed it, or a delete removed it. Those notes are the only state,
 * held in a map keyed by the API request object, so an entry lives
 * exactly as long as its request (batch operations finalize each sub-request
 * separately). The services are fetched when an event needs them, so a
 * request that saves nothing builds none of them, and nothing here may make
 * the save fail.
 */
final class ContentChanges
{
    /**
     * Where a record was before the request changed it: the sites whose
     * sitemap could list it (null when that cannot be told), and its public
     * URLs, one per indexed site that held it.
     *
     * @var \WeakMap<ApiRequest,array{sites:list<int>|null,urls:list<string>}>
     */
    private \WeakMap $before;

    public function __construct(private readonly ContainerInterface $services)
    {
        $this->before = new \WeakMap();
    }

    /**
     * Note where a public record is before an update changes it. The update
     * can make it private, take it off a site or give a page another slug,
     * and the address it leaves is then to be recrawled and the sitemap that
     * listed it rebuilt. api.hydrate.pre is the last point at which the
     * entity still holds its stored state. A private record was on no
     * sitemap and at no public address, so there is nothing to note.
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
            || !is_object($entity) || !method_exists($entity, 'isPublic') || !$entity->isPublic()
            || (!$this->pingEnabled() && !$this->sitemapEnabled())
        ) {
            return;
        }
        $this->note($request, $event->getTarget(), $entity);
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
        if (
            !$request instanceof ApiRequest || !is_object($adapter) || !method_exists($adapter, 'findEntity')
            || (!$this->pingEnabled() && !$this->sitemapEnabled())
        ) {
            return;
        }
        try {
            $entity = $adapter->findEntity($request->getId(), $request);
        } catch (\Throwable $e) {
            return;
        }
        if (is_object($entity)) {
            $this->note($request, $adapter, $entity);
        }
    }

    private function note(ApiRequest $request, mixed $adapter, object $entity): void
    {
        $resource = $this->representation($adapter, $entity);
        if ($resource === null) {
            return;
        }
        $this->before[$request] = [
            'sites' => $this->sitemapEnabled() ? $this->affectedSiteIds($resource) : [],
            'urls' => $this->pingEnabled() && self::isPublic($entity) ? $this->resourcePublicUrls($resource) : [],
        ];
    }

    /**
     * A record a save changed: invalidate the sitemaps of the sites it is on
     * and of those it left, then queue it for IndexNow. A public record is
     * queued at the URLs it now has, so engines crawl the change; the URLs
     * noted before the change are queued too, so that they recrawl a page
     * that was made private, moved or deleted and drop it.
     *
     * @param EventInterface<object|string|null, array<mixed>|object> $event
     */
    public function handleContentChange(EventInterface $event): void
    {
        // Read what the request's pre-event noted, whether or not a ping follows.
        $request = $event->getParam('request');
        $before = null;
        if ($request instanceof ApiRequest) {
            $before = $this->before[$request] ?? null;
            unset($this->before[$request]);
        }

        $pingEnabled = $this->pingEnabled();
        $sitemapEnabled = $this->sitemapEnabled();
        if (!$pingEnabled && !$sitemapEnabled) {
            return;
        }

        $isDelete = (string) $event->getName() === 'api.delete.post';
        $entity = null;
        $resource = null;
        if (!$isDelete) {
            $response = $event->getParam('response');
            $entity = is_object($response) && method_exists($response, 'getContent') ? $response->getContent() : null;
            if (is_object($entity)) {
                $resource = $this->representation($event->getTarget(), $entity);
            }
        }

        if ($sitemapEnabled) {
            $sitesBefore = $before !== null ? $before['sites'] : ($isDelete ? null : []);
            $sitesNow = $isDelete ? [] : ($resource !== null ? $this->affectedSiteIds($resource) : null);
            $this->invalidateSitemap(
                $sitesBefore === null || $sitesNow === null
                    ? null
                    : array_values(array_unique([...$sitesNow, ...$sitesBefore]))
            );
        }

        if (!$pingEnabled) {
            return;
        }
        $urls = is_object($entity) && $resource !== null && self::isPublic($entity)
            ? $this->resourcePublicUrls($resource)
            : [];
        foreach (array_unique([...$urls, ...($before['urls'] ?? [])]) as $url) {
            $this->queuePing($url);
        }
    }

    private function pingEnabled(): bool
    {
        return $this->services->get(PingQueue::class)->isEnabled();
    }

    private function sitemapEnabled(): bool
    {
        return $this->services->get(SettingsGate::class)->isOn('dre_seo_sitemap_enabled', true);
    }

    private static function isPublic(object $entity): bool
    {
        return !method_exists($entity, 'isPublic') || (bool) $entity->isPublic();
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
            if (!$this->sitemapEnabled()) {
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
