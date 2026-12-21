<?php
declare(strict_types=1);

namespace DRESeo\Controller;

use DRESeo\Controller\Concern\SendsResponses;
use DRESeo\Service\DefaultSite;
use DRESeo\Service\IndexNowKey;
use DRESeo\Service\LlmsTxt;
use DRESeo\Service\PageSeoStore;
use DRESeo\Service\ProjectResolver;
use DRESeo\Service\RobotsTxt;
use DRESeo\Service\SettingsGate;
use DRESeo\Service\SiteHome;
use DRESeo\Service\SiteHosts;
use DRESeo\Service\SiteScope;
use DRESeo\Service\Sitemap\SitemapDocument;
use DRESeo\Service\SitemapGenerator;
use Laminas\Http\Response;
use Laminas\Log\LoggerInterface;
use Laminas\Mvc\Controller\AbstractActionController;
use Laminas\Mvc\MvcEvent;
use Omeka\Api\Representation\SiteRepresentation;

/**
 * Public, anonymous endpoints served at the host root (the routes fall through
 * nginx to Omeka's index.php — no web-server config needed):
 *
 *   /sitemap.xml               sitemap index
 *   /sitemap-pages.xml         site pages (+ home)
 *   /sitemap-item-sets.xml     item-set browse pages
 *   /sitemap-items-{n}.xml     items, chunked at 50k
 *   /robots.txt                points crawlers at the sitemap
 *   /llms.txt                  points language-model agents at the MCP server, API and data
 *   /{indexnow-key}.txt        IndexNow ownership key
 *
 * The host-root endpoints answer for the host they are requested on. With
 * DRE Site URLs giving a site a host of its own, that host's robots.txt names
 * only that site's sitemap and its `/sitemap*.xml` are that site's; the
 * primary host's robots.txt leaves such a site out ({@see SiteHosts}).
 *
 * A sitemap that cannot be built — the database is down and no recent copy
 * is cached, or another request is still rebuilding it — is answered 503 with
 * a Retry-After, which tells a crawler to come back rather than that the
 * sitemap is gone or empty.
 */
class SitemapController extends AbstractActionController
{
    use SendsResponses;

    public function __construct(
        private readonly SitemapGenerator $generator,
        private readonly SettingsGate $settings,
        private readonly DefaultSite $defaultSite,
        private readonly ?PageSeoStore $pageSeoStore = null,
        private readonly ?ProjectResolver $projects = null,
        private readonly ?LoggerInterface $logger = null,
        private readonly RobotsTxt $robots = new RobotsTxt(),
        private readonly ?SiteScope $siteScope = null,
        private readonly LlmsTxt $llms = new LlmsTxt(),
    ) {
    }

    public function onDispatch(MvcEvent $e): mixed
    {
        try {
            return parent::onDispatch($e);
        } catch (\Throwable $error) {
            $this->logger?->err('DRESeo: the sitemap is unavailable; answered 503.', [
                'exception' => $error,
            ]);
            return $this->respond('Temporarily unavailable', 'text/plain; charset=utf-8', 503, [
                'Retry-After' => '300',
                'Cache-Control' => 'no-store',
            ], false);
        }
    }

    public function indexAction(): Response
    {
        if (!$this->sitemapEnabled()) {
            return $this->respondWithStatus(404);
        }
        $site = $this->resolveSite();
        if (!$site) {
            return $this->respondWithStatus(404);
        }
        return $this->xml($this->generator->buildIndex(
            $this->hostUrl($site),
            $site->id(),
            $this->ttl(),
            $this->projectSetsRedirect($site),
            $this->childBaseUrl($site)
        ));
    }

    public function pagesAction(): Response
    {
        if (!$this->sitemapEnabled()) {
            return $this->respondWithStatus(404);
        }
        $site = $this->resolveSite();
        if (!$site) {
            return $this->respondWithStatus(404);
        }

        // Pass the site navigation tree + home page so the sitemap mirrors the
        // menu structure (order + depth-based priority) and lists the home
        // first. Guarded so a missing method or empty nav simply degrades to
        // listing every public page.
        $navTree = [];
        try {
            $nav = $site->navigation();
            $navTree = is_array($nav) ? $nav : [];
        } catch (\Throwable $e) {
            // degrade gracefully
        }

        return $this->xml($this->generator->buildPages(
            $this->siteUrl($site),
            $site->id(),
            $this->ttl(),
            $navTree,
            SiteHome::pageId($site),
            $this->noindexPageIds($site)
        ));
    }

    public function itemSetsAction(): Response
    {
        if (!$this->sitemapEnabled()) {
            return $this->respondWithStatus(404);
        }
        $site = $this->resolveSite();
        if (!$site) {
            return $this->respondWithStatus(404);
        }
        return $this->xml($this->generator->buildItemSets(
            $this->siteUrl($site),
            $site->id(),
            $this->ttl(),
            $this->projectSetsRedirect($site)
        ));
    }

    public function itemsAction(): Response
    {
        if (!$this->sitemapEnabled()) {
            return $this->respondWithStatus(404);
        }
        $site = $this->resolveSite();
        if (!$site) {
            return $this->respondWithStatus(404);
        }
        $chunk = (int) $this->params()->fromRoute('chunk', 1);
        if ($chunk < 1) {
            return $this->respondWithStatus(404);
        }
        try {
            return $this->xml($this->generator->buildItems($this->siteUrl($site), $site->id(), $chunk, $this->ttl()));
        } catch (\OutOfRangeException $e) {
            // A chunk past the last one, found only when it is not cached.
            return $this->respondWithStatus(404);
        }
    }

    public function robotsAction(): Response
    {
        // The staging switch closes the whole site, and then names no
        // sitemap ({@see sitemapEnabled()}). A crawler that gets a 5xx for
        // robots.txt stops crawling, so a database it cannot read only
        // leaves the Sitemap lines out.
        $sitemaps = [];
        if ($this->sitemapEnabled()) {
            if ($this->siteScope !== null) {
                foreach ($this->siteScope->sitemapSitesHere() as $site) {
                    $sitemaps[] = $this->siteScope->sitemapUrl($site, $this->hostUrl($site), $this->siteUrl($site));
                }
            } else {
                $site = $this->defaultSite->get();
                if ($site !== null && $this->hosts()->listedHere((string) $site->slug())) {
                    $sitemaps[] = $this->hostUrl($site) . '/sitemap.xml';
                }
            }
        }
        return $this->text($this->robots->render(
            $sitemaps !== [] ? $sitemaps : null,
            $this->settings->isOn('dre_seo_noindex_site')
        ));
    }

    /**
     * The agents' guide ({@see LlmsTxt}). Not served while the staging switch
     * is on, for the reason a staging site names no sitemap: it would send
     * agents to a site that is not to be used. Not served either when the
     * instance configured none, or has no default site for `{site}` links,
     * or on a site's own host (DRE Site URLs): the guide describes the
     * default site, and a sub-site's host would send agents elsewhere.
     */
    public function llmsAction(): Response
    {
        if (
            !$this->llms->isConfigured() || $this->settings->isOn('dre_seo_noindex_site')
            || $this->hosts()->onDedicatedHost()
        ) {
            return $this->respondWithStatus(404);
        }
        $site = $this->defaultSite->resolve();
        if ($site === null) {
            return $this->respondWithStatus(404);
        }
        $body = $this->llms->render($this->hostUrl($site), $this->siteUrl($site));
        if ($body === null) {
            return $this->respondWithStatus(404);
        }
        // Plain text, which every browser shows rather than downloads; the
        // format is Markdown, and the agents that read it parse it as such.
        // noindex like the other machine-readable documents: it is no page
        // for a search result.
        return $this->respondCacheable($body, 'text/plain; charset=utf-8');
    }

    public function indexNowKeyAction(): Response
    {
        $configured = $this->settings->text('dre_seo_indexnow_key');
        $requested = (string) $this->params()->fromRoute('key', '');
        // A staging site proves no ownership: it is not to be submitted.
        if (
            !IndexNowKey::isValid($configured) || !hash_equals($configured, $requested)
            || $this->settings->isOn('dre_seo_noindex_site')
        ) {
            return $this->respondWithStatus(404);
        }
        return $this->text($configured . "\n");
    }

    // ─── Helpers ────────────────────────────────────────────────────────────

    /**
     * The site the sitemap speaks for: the route's `site-slug` for per-site
     * sitemaps (`/s/{slug}/sitemap*.xml`), else the site at the root of this
     * request's host (DRE Site URLs), else the default site, unless its
     * sitemap lives at another address. A database that cannot be read
     * throws, and {@see onDispatch()} answers 503: a 404 would tell a crawler
     * the sitemap is gone.
     */
    private function resolveSite(): ?SiteRepresentation
    {
        $slug = (string) $this->params()->fromRoute('site-slug', '');
        if ($slug !== '') {
            if ($this->siteScope !== null) {
                $site = $this->siteScope->siteBySlug($slug);
                return ($site !== null && $this->siteScope->sitemapIncluded($site)) ? $site : null;
            }
            $default = $this->defaultSite->resolve();
            return ($default !== null && (string) $default->slug() === $slug) ? $default : null;
        }
        $hostSite = $this->hosts()->currentHostSite();
        if ($hostSite !== null) {
            $site = $this->siteScope?->siteBySlug($hostSite);
            return ($site !== null && $this->siteScope?->sitemapIncluded($site)) ? $site : null;
        }
        $site = $this->defaultSite->resolve();
        if ($site === null) {
            return null;
        }
        if ($this->siteScope !== null && (!$this->siteScope->sitemapIncluded($site) || !$this->siteScope->servesRootSitemap($site))) {
            return null;
        }
        return $site;
    }

    /**
     * Base URL for child sitemap locs inside an index: `/s/{slug}` for per-site
     * sitemaps, host root for a root `/sitemap.xml`.
     */
    private function childBaseUrl(SiteRepresentation $site): string
    {
        $slug = (string) $this->params()->fromRoute('site-slug', '');
        return $slug !== '' ? $this->siteUrl($site) : $this->hostUrl($site);
    }

    /**
     * The site's base URL, absolute. On the site's home host when DRE Site
     * URLs knows it, so a request on another name (an IP address, an
     * internal host) cannot put that name into a sitemap; else the router's,
     * on the request's host as ever.
     */
    private function siteUrl(SiteRepresentation $site): string
    {
        return $this->hosts()->siteUrl((string) $site->slug()) ?? rtrim(
            $this->url()->fromRoute('site', ['site-slug' => $site->slug()], ['force_canonical' => true]),
            '/'
        );
    }

    private function hostUrl(SiteRepresentation $site): string
    {
        return SiteHosts::origin($this->siteUrl($site));
    }

    private function hosts(): SiteHosts
    {
        return $this->siteScope?->hosts() ?? new SiteHosts();
    }

    /**
     * Whether the site redirects a project's item-set page to the project,
     * so the sitemap lists the project item and not the redirecting page.
     */
    private function projectSetsRedirect(SiteRepresentation $site): bool
    {
        return $this->projects?->redirectsEnabled((int) $site->id()) ?? false;
    }

    private function ttl(): int
    {
        return $this->settings->int('dre_seo_sitemap_ttl', 86400);
    }

    /**
     * Sitemaps are served when switched on and the site is not kept out of
     * the index as a whole: a sitemap listing pages that all say noindex is
     * what Search Console reports as an error.
     */
    private function sitemapEnabled(): bool
    {
        return $this->settings->isOn('dre_seo_sitemap_enabled', true)
            && !$this->settings->isOn('dre_seo_noindex_site');
    }

    /**
     * The pages an editor set to noindex (Admin → SEO → Static pages).
     *
     * @return int[]
     */
    private function noindexPageIds(SiteRepresentation $site): array
    {
        if ($this->pageSeoStore === null) {
            return [];
        }
        try {
            $this->pageSeoStore->setSite($site->id());
            return $this->pageSeoStore->noindexPageIds();
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * A sitemap document. It carries its own generation time, so
     * Last-Modified is honest whether the cache served it or it was built
     * just now.
     */
    private function xml(SitemapDocument $document): Response
    {
        // noindex: the sitemap file itself is no page to index.
        return $this->respond($document->xml, 'application/xml; charset=utf-8', 200, [
            'Last-Modified' => $document->lastModifiedHeader(),
        ]);
    }

    /** robots.txt and the IndexNow key file: plain text, sent without noindex as ever. */
    private function text(string $body): Response
    {
        return $this->respond($body, 'text/plain; charset=utf-8', 200, [], false);
    }
}
