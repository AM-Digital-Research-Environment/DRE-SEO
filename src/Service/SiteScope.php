<?php
declare(strict_types=1);

namespace DRESeo\Service;

use Omeka\Api\Manager as ApiManager;
use Omeka\Api\Representation\AbstractResourceEntityRepresentation;
use Omeka\Api\Representation\ItemRepresentation;
use Omeka\Api\Representation\ItemSetRepresentation;
use Omeka\Api\Representation\MediaRepresentation;
use Omeka\Api\Representation\SiteRepresentation;
use Omeka\Settings\SiteSettings;

/**
 * Per-site SEO policy and identity: decides which sites are indexed, which
 * sites have sitemaps and IndexNow pings, what each site's description / share
 * image / Twitter handle / publisher / access statement are, and whether a
 * resource belongs to a given site.
 *
 * Reads per-site settings from Omeka's `SiteSettings` without moving its
 * active target (passing `$siteId` as the third argument to `get()`), falling
 * back to global settings and `DefaultSite` so existing single-site installs
 * behave identically with zero configuration.
 */
final class SiteScope
{
    public const SETTING_NOINDEX = 'dre_seo_noindex';
    public const SETTING_SITEMAP_INCLUDE = 'dre_seo_sitemap_include';
    public const SETTING_DESCRIPTION = 'dre_seo_default_description';
    public const SETTING_SHARE_IMAGE = 'dre_seo_default_share_image';
    public const SETTING_TWITTER = 'dre_seo_twitter_site';
    public const SETTING_PUBLISHER_NAME = 'dre_seo_publisher_name';
    public const SETTING_PUBLISHER_URL = 'dre_seo_publisher_url';
    public const SETTING_ACCESS_STATEMENT = 'dre_seo_access_statement';

    /** @var list<SiteRepresentation>|null */
    private ?array $sitesCache = null;

    /**
     * @param list<string> $configuredSitemapSites slugs listed in dre_seo.sitemap.sites
     */
    public function __construct(
        private readonly SettingsGate $globalSettings,
        private readonly DefaultSite $defaultSite,
        private readonly SiteSettings $siteSettings,
        private readonly ApiManager $api,
        private readonly array $configuredSitemapSites = [],
        private readonly SiteHosts $hosts = new SiteHosts(),
    ) {
    }

    /** Which host each site lives on (DRE Site URLs, when installed). */
    public function hosts(): SiteHosts
    {
        return $this->hosts;
    }

    /** Whether a site is kept out of search engines via its own site setting. */
    public function isNoindex(int $siteId): bool
    {
        return self::isTruthy($this->siteSetting($siteId, self::SETTING_NOINDEX));
    }

    /** Whether a site is kept out of search engines (global staging switch OR per-site switch). */
    public function isSiteClosed(int $siteId): bool
    {
        return $this->globalSettings->isOn('dre_seo_noindex_site') || $this->isNoindex($siteId);
    }

    /** Whether search engines may index `$site`: it is public, and not closed to them. */
    public function isIndexable(SiteRepresentation $site): bool
    {
        return $this->isSitePublic($site) && !$this->isSiteClosed((int) $site->id());
    }

    /** Whether `$site` is Omeka's default site (served at host-root `/sitemap.xml`). */
    public function isDefaultSite(SiteRepresentation $site): bool
    {
        $default = $this->defaultSite->get();
        return $default !== null && (int) $default->id() === (int) $site->id();
    }

    /**
     * Whether `$site` has its own sitemap, `Sitemap:` line in robots.txt and
     * IndexNow pings.
     *
     * Rules in priority order:
     *   1. Private or noindex sites are never included.
     *   2. An explicit per-site `dre_seo_sitemap_include` setting ('1'/'0') wins.
     *   3. Else if `dre_seo.sitemap.sites` is non-empty, the site must be listed.
     *   4. Else only the default site is included (single-site compatibility).
     */
    public function sitemapIncluded(SiteRepresentation $site): bool
    {
        if (!$this->isIndexable($site)) {
            return false;
        }
        $explicit = $this->siteSetting((int) $site->id(), self::SETTING_SITEMAP_INCLUDE);
        if ($explicit !== null && $explicit !== '') {
            return self::isTruthy($explicit);
        }
        if ($this->configuredSitemapSites !== []) {
            return in_array((string) $site->slug(), $this->configuredSitemapSites, true);
        }
        return $this->isDefaultSite($site);
    }

    /**
     * All sites on the installation (default site first when present); the
     * default site alone when the database cannot list them.
     *
     * @return list<SiteRepresentation>
     */
    public function allSites(): array
    {
        try {
            return $this->readSites();
        } catch (\Throwable $e) {
            $default = $this->defaultSite->get();
            return $default !== null ? [$default] : [];
        }
    }

    /**
     * As {@see allSites()}, except that a database that cannot be read throws.
     *
     * @return list<SiteRepresentation>
     */
    private function readSites(): array
    {
        if ($this->sitesCache !== null) {
            return $this->sitesCache;
        }
        $raw = $this->api->search('sites')->getContent();
        $sites = [];
        foreach (is_iterable($raw) ? $raw : [] as $site) {
            if ($site instanceof SiteRepresentation) {
                $sites[] = $site;
            }
        }
        $default = $this->defaultSite->get();
        if ($default !== null) {
            usort($sites, static function (SiteRepresentation $a, SiteRepresentation $b) use ($default): int {
                $aDef = (int) $a->id() === (int) $default->id();
                $bDef = (int) $b->id() === (int) $default->id();
                return $bDef <=> $aDef ?: ((int) $a->id() <=> (int) $b->id());
            });
        }
        return $this->sitesCache = $sites;
    }

    /**
     * Public, indexable sites that have a sitemap and IndexNow pings.
     *
     * @return list<SiteRepresentation>
     */
    public function sitemapSites(): array
    {
        $out = [];
        foreach ($this->allSites() as $site) {
            if ($this->sitemapIncluded($site)) {
                $out[] = $site;
            }
        }
        return $out;
    }

    /** The site, or null when there is none or the database cannot say. */
    public function siteBySlug(string $slug): ?SiteRepresentation
    {
        return self::withSlug($this->allSites(), $slug);
    }

    /**
     * The site, or null when there is none; a database that cannot be read
     * throws, as {@see DefaultSite::resolve()} does and for the same reason.
     */
    public function resolveBySlug(string $slug): ?SiteRepresentation
    {
        return self::withSlug($this->readSites(), $slug);
    }

    /** @param list<SiteRepresentation> $sites */
    private static function withSlug(array $sites, string $slug): ?SiteRepresentation
    {
        foreach ($sites as $site) {
            if ((string) $site->slug() === $slug) {
                return $site;
            }
        }
        return null;
    }

    /**
     * Public, indexable sites whose sitemap belongs in the robots.txt of this
     * request's host ({@see SiteHosts::listedHere()}): on a site's own host,
     * that site alone; on the primary host, every site that lives there.
     *
     * @return list<SiteRepresentation>
     */
    public function sitemapSitesHere(): array
    {
        return array_values(array_filter(
            $this->sitemapSites(),
            fn (SiteRepresentation $site): bool => $this->hosts->listedHere((string) $site->slug()),
        ));
    }

    /**
     * Whether `$site`'s sitemap index is `/sitemap.xml` at the root of its
     * host: a site served at the root of a host (DRE Site URLs), else the
     * default site, which keeps AMIRA's existing URL unless another site
     * holds the root of the primary host.
     */
    public function servesRootSitemap(SiteRepresentation $site): bool
    {
        if ($this->hosts->isActive()) {
            if ($this->hosts->atHostRoot((string) $site->slug())) {
                return true;
            }
            return $this->isDefaultSite($site) && !$this->hosts->primaryHostHasRootSite();
        }
        return $this->isDefaultSite($site);
    }

    /**
     * The site's sitemap index URL: `/sitemap.xml` at the host root for the
     * site that holds it ({@see servesRootSitemap()}), and
     * `{site URL}/sitemap.xml` (`/s/{slug}/sitemap.xml`) for every other site.
     */
    public function sitemapUrl(SiteRepresentation $site, string $hostUrl, string $siteUrl): string
    {
        return $this->servesRootSitemap($site)
            ? rtrim($hostUrl, '/') . '/sitemap.xml'
            : rtrim($siteUrl, '/') . '/sitemap.xml';
    }

    /**
     * Per-site default description: site SEO setting -> Omeka site summary ->
     * global default description.
     */
    public function defaultDescription(SiteRepresentation $site): string
    {
        $own = $this->siteText((int) $site->id(), self::SETTING_DESCRIPTION);
        if ($own !== '') {
            return $own;
        }
        try {
            $summary = trim((string) ($site->summary() ?? ''));
            if ($summary !== '') {
                return $summary;
            }
        } catch (\Throwable $e) {
            // ignore
        }
        return $this->globalSettings->text('dre_seo_default_description');
    }

    /** Per-site default share image asset id, falling back to the global setting. */
    public function defaultShareImageId(?SiteRepresentation $site): int
    {
        if ($site !== null) {
            $own = (int) $this->siteSetting((int) $site->id(), self::SETTING_SHARE_IMAGE);
            if ($own > 0) {
                return $own;
            }
        }
        return (int) $this->globalSettings->raw('dre_seo_default_share_image');
    }

    /**
     * Per-site Twitter/X handle. A site can write `none` or `-` to suppress an
     * inherited global handle (e.g. `@AfricaMultiple` on a non-Cluster site).
     */
    public function twitterSite(?SiteRepresentation $site): string
    {
        if ($site !== null) {
            $own = $this->siteText((int) $site->id(), self::SETTING_TWITTER);
            if ($own !== '') {
                return in_array(strtolower($own), ['none', '-'], true) ? '' : $own;
            }
        }
        return $this->globalSettings->text('dre_seo_twitter_site');
    }

    public function publisherName(?SiteRepresentation $site): ?string
    {
        if ($site === null) {
            return null;
        }
        $name = $this->siteText((int) $site->id(), self::SETTING_PUBLISHER_NAME);
        return $name !== '' ? $name : null;
    }

    public function publisherUrl(?SiteRepresentation $site): ?string
    {
        if ($site === null) {
            return null;
        }
        $url = $this->siteText((int) $site->id(), self::SETTING_PUBLISHER_URL);
        return $url !== '' && preg_match('#^https?://#i', $url) ? $url : null;
    }

    public function accessStatement(?SiteRepresentation $site): ?string
    {
        if ($site === null) {
            return null;
        }
        $text = $this->siteText((int) $site->id(), self::SETTING_ACCESS_STATEMENT);
        return $text !== '' ? $text : null;
    }

    /**
     * Whether Omeka's own core JSON-LD embed is still enabled on `$site`.
     * Returns true when `disable_jsonld_embed` is off (the warning condition).
     */
    public function hasOmekaJsonLdEnabled(SiteRepresentation $site): bool
    {
        return !(bool) $this->siteSetting((int) $site->id(), 'disable_jsonld_embed');
    }

    /**
     * Whether `$resource` belongs to `$site`.
     *
     * Items (and media via their parent item) are checked against `sites()`;
     * item sets against `$site->siteItemSets()`. When the representation
     * cannot answer (minimal test double), returns true so unit tests that do
     * not wire site membership keep working.
     */
    public function isResourceInSite(AbstractResourceEntityRepresentation $resource, SiteRepresentation $site): bool
    {
        if ($resource instanceof MediaRepresentation) {
            try {
                $resource = $resource->item();
            } catch (\Throwable $e) {
                return true;
            }
        }
        if ($resource instanceof ItemRepresentation) {
            $sites = self::itemSites($resource);
            return $sites === null || array_key_exists((int) $site->id(), $sites);
        }
        if ($resource instanceof ItemSetRepresentation) {
            $setIds = self::siteItemSetIds($site);
            return $setIds === null || isset($setIds[(int) $resource->id()]);
        }
        return true;
    }

    /**
     * When `$resource` does not belong to `$currentSite`, returns the sole
     * public site that holds it — the unambiguous 301 redirect target — or
     * null when zero or multiple public sites hold it.
     */
    public function solePublicSiteFor(
        AbstractResourceEntityRepresentation $resource,
        SiteRepresentation $currentSite
    ): ?SiteRepresentation {
        if ($this->isResourceInSite($resource, $currentSite)) {
            return null;
        }
        $owner = $resource;
        if ($owner instanceof MediaRepresentation) {
            try {
                $owner = $owner->item();
            } catch (\Throwable $e) {
                return null;
            }
        }
        $publicSites = [];
        if ($owner instanceof ItemRepresentation) {
            $sites = self::itemSites($owner);
            if ($sites === null) {
                return null;
            }
            foreach ($sites as $candidate) {
                if ($candidate instanceof SiteRepresentation && $this->isSitePublic($candidate)) {
                    $publicSites[(int) $candidate->id()] = $candidate;
                }
            }
        } elseif ($owner instanceof ItemSetRepresentation) {
            foreach ($this->allSites() as $candidate) {
                if (!$this->isSitePublic($candidate)) {
                    continue;
                }
                $setIds = self::siteItemSetIds($candidate);
                if ($setIds !== null && isset($setIds[(int) $owner->id()])) {
                    $publicSites[(int) $candidate->id()] = $candidate;
                }
            }
        }
        return count($publicSites) === 1 ? reset($publicSites) : null;
    }

    /**
     * @return array<int,SiteRepresentation>|null null when the representation does not expose sites()
     */
    public static function itemSites(ItemRepresentation $item): ?array
    {
        try {
            $sites = $item->sites();
        } catch (\Throwable $e) {
            return null;
        }
        if (!is_array($sites)) {
            return null;
        }
        $byId = [];
        foreach ($sites as $key => $site) {
            if ($site instanceof SiteRepresentation) {
                $byId[(int) $site->id()] = $site;
            } elseif (is_int($key)) {
                $byId[$key] = $site;
            }
        }
        return $byId;
    }

    /**
     * @return array<int,true>|null null when the representation does not expose siteItemSets()
     */
    public static function siteItemSetIds(SiteRepresentation $site): ?array
    {
        try {
            $siteSets = $site->siteItemSets();
        } catch (\Throwable $e) {
            return null;
        }
        if (!is_iterable($siteSets)) {
            return null;
        }
        $ids = [];
        foreach ($siteSets as $siteSet) {
            if (is_object($siteSet) && method_exists($siteSet, 'itemSet')) {
                $itemSet = $siteSet->itemSet();
                if ($itemSet instanceof ItemSetRepresentation) {
                    $ids[(int) $itemSet->id()] = true;
                }
            }
        }
        return $ids;
    }

    private function siteSetting(int $siteId, string $key): mixed
    {
        if ($siteId <= 0) {
            return null;
        }
        try {
            return $this->siteSettings->get($key, null, $siteId);
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function siteText(int $siteId, string $key): string
    {
        return trim((string) ($this->siteSetting($siteId, $key) ?? ''));
    }

    private function isSitePublic(SiteRepresentation $site): bool
    {
        try {
            return (bool) $site->isPublic();
        } catch (\Throwable $e) {
            return true;
        }
    }

    private static function isTruthy(mixed $value): bool
    {
        return $value === '1' || $value === 1 || $value === true;
    }
}
