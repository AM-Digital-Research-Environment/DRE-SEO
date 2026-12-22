<?php
declare(strict_types=1);

namespace DRESeo\Service;

use DRESeo\Service\Citation\Creator;
use DRESeo\Service\Concern\ResourceValueReader;
use Laminas\View\Renderer\PhpRenderer;
use Omeka\Api\Representation\AbstractResourceEntityRepresentation;
use Omeka\Api\Representation\ItemRepresentation;
use Omeka\Api\Representation\ItemSetRepresentation;
use Omeka\Api\Representation\MediaRepresentation;
use Omeka\Api\Representation\SitePageRepresentation;
use Omeka\Api\Representation\SiteRepresentation;

/**
 * Decides every <head> SEO signal of a public page and has {@see HeadWriter}
 * put it into Omeka's request-global head placeholder helpers (headTitle /
 * headMeta / headLink / headScript). The theme echoes those helpers in
 * <head>, so nothing here needs a theme edit.
 *
 * One shared instance lives for the whole request (registered shared in the
 * service manager). The Module's listeners call it in two phases:
 *
 *   1. During the action view render (view.show.after / view.browse.after) the
 *      resource- or page-specific signals are applied — these always win.
 *   2. During the layout render (view.layout, fired last) applyGlobals() adds
 *      the site-wide constants (og:site_name, verification tags, …) and
 *      gap-fills anything the first phase did not set.
 *
 * Which signals phase 1 produced is tracked by {@see HeadWriter}, which also
 * performs every write, so phase 2 only fills gaps and never clobbers a
 * resource value. This class is the policy — what a record, page or listing
 * should say — and keeps only what that policy needs across the two phases:
 * whether phase 1 described a record, and the memoised default share image.
 */
class HeadMetadata
{
    use ResourceValueReader;

    private const DESCRIPTION_MAX = 160;

    /**
     * Query parameters that only track a visit and never change the page:
     * dropped from canonicals and ignored when deciding whether a URL is a
     * variant to keep out of the index.
     */
    private const TRACKING_PARAMS = [
        'fbclid', 'gclid', 'dclid', 'gbraid', 'wbraid', 'msclkid', 'yclid', 'igshid',
        'mc_cid', 'mc_eid', '_ga', '_gl', '_hsenc', '_hsmi', 'mkt_tok',
    ];

    /**
     * The only parameters a record page keeps indexable: paging through its
     * connection lists (DRE-theme's ConnectionQuery). The canonical still
     * names the record itself.
     */
    private const RECORD_PAGING_PARAMS = ['page', 'lr_page', 'lr_property'];

    /** Open Graph locales for the languages a site is likely to be set to. */
    private const OG_LOCALES = [
        'en' => 'en_US', 'fr' => 'fr_FR', 'de' => 'de_DE', 'pt' => 'pt_BR',
        'es' => 'es_ES', 'sw' => 'sw_KE', 'ar' => 'ar_AR',
    ];

    /** Whether phase 1 described a record page (item, item set or media). */
    private bool $recordPage = false;

    /** @var array<int,?string> default share image URL memoised per site id (0 = global) */
    private array $defaultImageUrls = [];

    public function __construct(
        private readonly SettingsGate $settings,
        private readonly HeadWriter $head,
        private readonly StructuredData $structuredData,
        private readonly CitationMeta $citationMeta,
        private readonly CitationKindMap $kinds,
        private readonly ResourceSummary $summary,
        private readonly Signposting $signposting,
        private readonly LinkedDataIdentity $identity,
        private readonly ImageDimensions $imageDimensions,
        private readonly SiteScope $siteScope,
        private readonly ?SiteLanguages $languages = null,
    ) {
    }

    // ─── Phase 1: resource pages ────────────────────────────────────────────

    public function applyResource(
        PhpRenderer $view,
        AbstractResourceEntityRepresentation $resource,
        SiteRepresentation $site
    ): void {
        $this->recordPage = true;

        // A record requested under a site that does not hold it (e.g. an ICDL
        // record under /s/amira/ when it belongs to multiple or private sites
        // and was not 301-redirected) must never advertise itself as canonical
        // or citable under this site.
        if (!$this->siteScope->isResourceInSite($resource, $site)) {
            $this->head->robots($view, 'noindex, follow', true);
            $this->head->mark('canonical');
            $this->head->mark('og:url');
            return;
        }

        $title = $this->resourceTitle($resource);
        $fullDescription = $this->summary->describe($resource, $site->title());
        $description = $this->truncate($fullDescription);
        $canonical = $this->absoluteResourceUrl($resource, $site);
        $ownImage = $this->resourceImage($view, $resource);

        $this->head->openGraph($view, [
            'og:type'  => $this->ogType($resource),
            'og:title' => $title,
            'og:url'   => $canonical,
        ]);
        $this->head->description($view, $description);
        $this->head->openGraph($view, ['og:description' => $description]);
        $this->ogTypeDetails($view, $resource);
        if ($canonical !== null) {
            $this->head->canonical($view, $canonical);
            $this->resourceLanguages($view, $resource, $site, $canonical);
        }
        // A link preview may fall back to the site's share image; the
        // structured data may not, or it would say the logo depicts the record.
        // Nor may its alt text: the fallback is described as the site's image,
        // as on every other page.
        if ($ownImage !== null) {
            $this->setImage($view, $ownImage, $title);
        } else {
            $default = $this->resolveDefaultImage($view, $site);
            if ($default !== null) {
                $this->setImage($view, $default, $site->title());
            }
        }
        $this->head->mark('og:title');

        // A media page shows one file of an item, whose own page is the one to
        // index; the media page stays crawlable so its links are followed.
        if ($resource instanceof MediaRepresentation) {
            $this->head->robots($view, 'noindex, follow');
        }

        if ($this->jsonLdEnabled()) {
            $this->jsonLd(
                $view,
                $this->structuredData->forResource($resource, $site, $canonical, $ownImage, $fullDescription),
                $site
            );
            $breadcrumb = $this->structuredData->breadcrumb($view, $resource, $site, $canonical);
            if ($breadcrumb !== null) {
                $this->jsonLd($view, $breadcrumb, $site);
            }
        }

        // Highwire Press + Dublin Core <meta> so Zotero / Google Scholar capture
        // the page as a reference, and FAIR Signposting links that point
        // machines at the same record in citation and RDF formats.
        if ($this->citationsEnabled()) {
            $this->citationMeta->apply($view, $resource, $canonical, $this->identity->uri($resource) ?? $canonical);
        }
        if ($canonical !== null) {
            // A file's page points back at the record it belongs to.
            $collection = null;
            if ($resource instanceof MediaRepresentation) {
                try {
                    $collection = $this->absoluteResourceUrl($resource->item(), $site);
                } catch (\Throwable $e) {
                    $collection = null;
                }
            }
            $this->signpost($view, $resource, $canonical, $collection);
        }
    }

    /** Emit the record's Signposting links, kept for the HTTP Link header too. */
    private function signpost(
        PhpRenderer $view,
        AbstractResourceEntityRepresentation $resource,
        string $canonical,
        ?string $collection = null
    ): void {
        $this->head->signposts($view, $this->signposting->links(
            $resource,
            $canonical,
            $this->citationsEnabled()
                ? static fn (int $id, string $format): string => CitationExport::url($view, $id, $format)
                : null,
            $collection
        ));
    }

    /**
     * The Signposting links the resource page emitted, for the Module to
     * repeat as an HTTP `Link` header. Empty on any other page.
     *
     * @return array<int,array{rel:string,href:string,type?:string}>
     */
    public function signposts(): array
    {
        return $this->head->writtenSignposts();
    }

    // ─── Phase 1: static site pages ─────────────────────────────────────────

    /**
     * @param array{title?:string,description?:string,image?:int|string,robots?:string,jsonld?:bool} $overrides
     */
    public function applyPage(
        PhpRenderer $view,
        SitePageRepresentation $page,
        SiteRepresentation $site,
        array $overrides,
        bool $isHomepage
    ): void {
        // Every page is self-canonical, the home page included. Omeka renders
        // no page at the host root or the site root: `/` and `/s/{slug}` only
        // redirect (302) to this `/s/{slug}/page/{slug}` URL, so a canonical
        // there would name a redirect chain. The sitemap, IndexNow and the
        // WebSite node use the same URL ({@see SiteHome}).
        $canonical = $this->onHomeHost($page->siteUrl($site->slug(), true), $site);
        $this->head->canonical($view, $canonical);
        $this->pageLanguages($view, $page, $site, $canonical);

        // The home page is the site: its link preview carries the site's
        // name, not the page title ("Home").
        $title = isset($overrides['title']) && $overrides['title'] !== ''
            ? $overrides['title']
            : ($isHomepage ? (string) $site->title() : (string) $page->title());
        // Fully own the <title> when an editor set a custom one (clear the stack
        // first so the page's default title segment is replaced, not appended);
        // the theme appends the site + installation suffix afterwards.
        if (isset($overrides['title']) && $overrides['title'] !== '') {
            $this->head->title($view, $overrides['title']);
        }

        $description = isset($overrides['description']) && $overrides['description'] !== ''
            ? $this->truncate($overrides['description'])
            : null;
        if ($description !== null) {
            $this->head->description($view, $description);
        }

        $image = null;
        if (!empty($overrides['image'])) {
            $image = $this->assetUrl($view, (int) $overrides['image']);
        }
        if ($image !== null) {
            $this->setImage($view, $image, $title);
        }

        $this->head->openGraph($view, array_filter([
            'og:type'        => 'website',
            'og:title'       => $title,
            'og:url'         => $canonical,
            'og:description' => $description,
        ], static fn ($v) => $v !== null && $v !== ''));
        $this->head->mark('og:title');

        if (!empty($overrides['robots'])) {
            $this->head->robots($view, (string) $overrides['robots']);
        }

        // An editor can switch a page's JSON-LD off (the per-page override).
        if ($this->jsonLdEnabled() && ($overrides['jsonld'] ?? true) !== false) {
            if ($isHomepage) {
                $this->jsonLd($view, $this->structuredData->webSite($view, $site), $site);
            }
            // The catalogue as a Dataset, for Google Dataset Search, when DRE
            // Linked Data describes it: on the dataset's landing page (the
            // page carrying the Linked open data block, DRE Linked Data
            // 0.3.1+), else on the home page.
            $dataset = $this->identity->dataset();
            if ($dataset && $this->isDatasetPage($dataset, $canonical, $isHomepage, $site)) {
                $node = $this->structuredData->dataset($view, $site, $dataset);
                if ($node !== null) {
                    $this->jsonLd($view, $node, $site);
                }
            }
        }
    }

    /**
     * Whether this page is where the dataset is described: its landing page
     * when DRE Linked Data names one, the default site's home page otherwise.
     * Compared by path, so a base URI written with another host form still matches.
     *
     * @param array<string,mixed> $dataset
     */
    private function isDatasetPage(array $dataset, string $canonical, bool $isHomepage, SiteRepresentation $site): bool
    {
        $landing = is_string($dataset['landingPage'] ?? null) ? trim($dataset['landingPage']) : '';
        if ($landing === '') {
            return $isHomepage && $this->siteScope->isDefaultSite($site);
        }
        $path = static fn (string $url): string => rtrim((string) parse_url($url, PHP_URL_PATH), '/');
        return $path($landing) !== '' && $path($landing) === $path($canonical);
    }

    // ─── Phase 1: browse / search listing pages ─────────────────────────────

    /**
     * A browse listing. An item set's landing page (/item-set/{id}) is a
     * browse of its items, and is where readers arrive from search, so it is
     * described by the item set: its title, description and image, and a
     * CollectionPage in JSON-LD.
     */
    public function applyBrowse(PhpRenderer $view, SiteRepresentation $site, ?ItemSetRepresentation $itemSet = null): void
    {
        if ($itemSet !== null && !$this->siteScope->isResourceInSite($itemSet, $site)) {
            $this->head->robots($view, 'noindex, follow', true);
            $this->head->mark('canonical');
            $this->head->mark('og:url');
            return;
        }

        // Self-referential canonical (the current URL, less tracking
        // parameters) keeps facet/sort variants from looking like duplicate
        // content while staying safe for paginated pages (no collapsing page
        // 2 onto page 1).
        $current = $this->onHomeHost(self::withoutTracking($view->serverUrl(true)), $site);
        $this->head->canonical($view, $current);

        // Only noindex faceted / paginated / sorted variants (which carry a
        // query string). Clean landing pages stay indexable — crucially the
        // item-set pages (/item-set/{id}), which are listed in the sitemap;
        // marking them noindex made Search Console reject that sitemap.
        $hasQuery = ((string) (parse_url($current, PHP_URL_QUERY) ?? '')) !== '';
        if ($hasQuery && $this->settings->isOn('dre_seo_noindex_browse', true)) {
            $this->head->robots($view, 'noindex, follow');
        }

        if ($itemSet === null) {
            return;
        }
        $this->resourceLanguages($view, $itemSet, $site, $current);
        $title = (string) $itemSet->displayTitle();
        $description = $this->summary->describe($itemSet, $site->title());
        $this->head->description($view, $this->truncate($description));
        $this->head->openGraph($view, [
            'og:type'        => 'website',
            'og:title'       => $title,
            'og:url'         => $current,
            'og:description' => $this->truncate($description),
        ]);
        $image = $this->resourceImage($view, $itemSet);
        if ($image !== null) {
            $this->setImage($view, $image, $title);
        }
        if (!$hasQuery && $this->jsonLdEnabled()) {
            $this->jsonLd($view, $this->structuredData->collectionPage($view, $itemSet, $site, $current, $description), $site);
            // The trail the theme shows above the item set (dreBreadcrumb()),
            // ending at the item set's own page URL as the helper's does.
            try {
                $breadcrumb = $this->structuredData->breadcrumb($view, $itemSet, $site, $this->onHomeHost($itemSet->siteUrl($site->slug(), true), $site));
            } catch (\Throwable $e) {
                $breadcrumb = null;
            }
            if ($breadcrumb !== null) {
                $this->jsonLd($view, $breadcrumb, $site);
            }
        }
        // The landing page is the item set's page: it is signposted like a
        // record (cite-as, the RDF descriptions), on its clean URL only.
        if (!$hasQuery) {
            $this->signpost($view, $itemSet, $current);
        }
    }

    // ─── Phase 2: site-wide constants + gap-fill (view.layout) ──────────────

    /**
     * @param bool $isSearch whether the page is a search results page (core's
     *                       index/search and advanced search, DRE Search's
     *                       results page), which is never worth indexing
     */
    public function applyGlobals(PhpRenderer $view, ?SiteRepresentation $site, bool $isSearch = false): void
    {
        // Master noindex (staging) or per-site noindex overrides everything.
        $siteClosed = $this->settings->isOn('dre_seo_noindex_site')
            || ($site !== null && $this->siteScope->isNoindex((int) $site->id()));
        if ($siteClosed) {
            $this->head->robots($view, 'noindex, nofollow', true);
        }
        // Search results and query-string variants of any page stay out of
        // the index; crawlers still follow their links to the records. A
        // record paging through its connection lists, or a URL that only
        // carries tracking parameters, is not a variant.
        if (
            $this->settings->isOn('dre_seo_noindex_browse', true)
            && ($isSearch || $this->isQueryVariant($view->serverUrl(true)))
        ) {
            $this->head->robots($view, 'noindex, follow');
        }
        // An indexable page lets Google show its image at full width in Search
        // and Discover, where the default is a small thumbnail.
        $this->head->robots($view, 'max-image-preview:large');

        // Verification tags — site-wide, on every public page.
        $gsc = $this->extractToken($this->settings->raw('dre_seo_gsc_verification'), 'google-site-verification');
        if ($gsc !== '') {
            $this->head->appendName($view, 'google-site-verification', $gsc);
        }
        $bing = $this->extractToken($this->settings->raw('dre_seo_bing_verification'), 'msvalidate.01');
        if ($bing !== '') {
            $this->head->appendName($view, 'msvalidate.01', $bing);
        }

        // Open Graph / Twitter constants.
        if ($site !== null) {
            $this->head->property($view, 'og:site_name', $site->title());
            $this->head->property($view, 'og:locale', $this->ogLocale($view));
        }
        $this->head->appendName($view, 'twitter:card', 'summary_large_image');
        $twitter = $this->siteScope->twitterSite($site);
        if ($twitter !== '') {
            $this->head->appendName($view, 'twitter:site', $twitter);
        }

        // Gap-fills (only when phase 1 set nothing).
        if (!$this->head->has('description')) {
            $default = $site !== null
                ? $this->siteScope->defaultDescription($site)
                : $this->settings->text('dre_seo_default_description');
            if ($default !== '') {
                $this->head->description($view, $this->truncate($default));
            }
        }
        if (!$this->head->has('image')) {
            $img = $this->resolveDefaultImage($view, $site);
            if ($img !== null) {
                $this->setImage($view, $img, $site ? $site->title() : null);
            }
        }
        // A page nothing else described (a search page, another module's page)
        // is canonical without its query string.
        if (!$this->head->has('canonical')) {
            $this->head->canonical($view, $this->onHomeHost(self::withoutQuery($view->serverUrl(true)), $site));
        }
        if (!$this->head->has('og:title')) {
            // Mirror the rendered <title>'s leading segment as og/twitter title.
            $title = $this->head->leadingTitle($view) ?? ($site ? $site->title() : '');
            if ($title !== '') {
                $this->head->openGraph($view, ['og:title' => (string) $title, 'og:type' => 'website']);
            }
        }
        // Mirror description → og/twitter description if still missing.
        $description = $this->head->writtenDescription();
        if ($description !== null && !$this->head->has('og:description')) {
            $this->head->openGraph($view, ['og:description' => $description]);
        }
        if (!$this->head->has('og:url')) {
            $this->head->property($view, 'og:url', $this->onHomeHost(self::withoutQuery($view->serverUrl(true)), $site));
        }
    }

    // ─── The page in other languages ────────────────────────────────────────

    /**
     * The language versions of a record: the same record in each site of the
     * group that holds it. The query string of an item set's page (its
     * filters, its page number) means the same in every language, so it is kept.
     */
    private function resourceLanguages(
        PhpRenderer $view,
        AbstractResourceEntityRepresentation $resource,
        SiteRepresentation $site,
        string $canonical
    ): void {
        if (!$this->hasLanguages($site)) {
            return;
        }
        $query = (string) parse_url($canonical, PHP_URL_QUERY);
        try {
            $sites = $this->languages?->versionsOfResource($resource, $site) ?? [];
        } catch (\Throwable $e) {
            // The record's sites cannot be read: it is served without its translations.
            $sites = [];
        }
        $versions = [];
        foreach ($sites as $version) {
            $url = $this->absoluteResourceUrl($resource, $version->site);
            if ($url !== null) {
                $versions[] = [$version, $url . ($query !== '' ? '?' . $query : '')];
            }
        }
        $this->languageVersions($view, $site, $canonical, $versions);
    }

    /** The language versions of a static page: the page paired with it in each site of the group. */
    private function pageLanguages(
        PhpRenderer $view,
        SitePageRepresentation $page,
        SiteRepresentation $site,
        string $canonical
    ): void {
        if (!$this->hasLanguages($site)) {
            return;
        }
        try {
            $pages = $this->languages?->versionsOfPage($page, $site) ?? [];
        } catch (\Throwable $e) {
            // The pairs cannot be read: the page is served without its translations.
            $pages = [];
        }
        $versions = [];
        foreach ($pages as ['version' => $version, 'slug' => $slug]) {
            $url = (string) $view->url(
                'site/page',
                ['site-slug' => $version->slug(), 'page-slug' => $slug],
                ['force_canonical' => true]
            );
            $versions[] = [$version, $this->onHomeHost($url, $version->site)];
        }
        $this->languageVersions($view, $site, $canonical, $versions);
    }

    /** Whether Internationalisation groups the site with another, public or not. */
    private function hasLanguages(SiteRepresentation $site): bool
    {
        return $this->languages !== null && count($this->languages->groupIds($site)) > 1;
    }

    /**
     * Write the versions as `hreflang` links and `og:locale:alternate`. The
     * page's own link is its canonical, to the letter.
     *
     * A page with no version in another language names only itself. That says
     * nothing new, and is there for Internationalisation, which would
     * otherwise link the address the page would have in the other site: one
     * that is missing, private or closed to search engines.
     *
     * @param list<array{SiteVersion,string}> $versions
     */
    private function languageVersions(PhpRenderer $view, SiteRepresentation $site, string $canonical, array $versions): void
    {
        $own = null;
        $links = [];
        $default = null;
        foreach ($versions as [$version, $url]) {
            if ($version->siteId() === (int) $site->id()) {
                $own = $version;
                $url = $canonical;
            }
            $links[] = ['hreflang' => $version->hreflang, 'href' => $url];
            if ($version->isDefault) {
                $default = $url;
            }
        }
        if ($own === null || count($links) < 2) {
            $tag = str_replace('_', '-', ViewLocale::resolve($view));
            $this->head->languageVersions($view, [['hreflang' => $tag, 'href' => $canonical]]);
            return;
        }
        if ($default !== null) {
            $links[] = ['hreflang' => 'x-default', 'href' => $default];
        }
        if ($this->head->has('hreflang')) {
            return;
        }
        $this->head->languageVersions($view, $links);
        foreach ($versions as [$version]) {
            if ($version !== $own) {
                $this->head->appendProperty($view, 'og:locale:alternate', self::openGraphLocale($version->hreflang));
            }
        }
    }

    // ─── The share image ────────────────────────────────────────────────────

    /**
     * The share image, with its size when it is a local file: a preview can
     * then be laid out before it loads. Unknown sizes are left out, never
     * guessed.
     */
    public function setImage(PhpRenderer $view, string $url, ?string $alt = null): void
    {
        $this->head->image($view, $url, $alt, $this->imageDimensions->of($url));
    }

    // ─── Helpers ────────────────────────────────────────────────────────────

    /**
     * Whether a URL is a query-string variant of a page: it carries a
     * parameter that is neither tracking nor, on a record page, paging
     * through the record's connection lists.
     */
    private function isQueryVariant(string $url): bool
    {
        $query = (string) (parse_url(self::withoutTracking($url), PHP_URL_QUERY) ?? '');
        if ($query === '') {
            return false;
        }
        if (!$this->recordPage) {
            return true;
        }
        parse_str($query, $params);
        return array_diff(array_keys($params), self::RECORD_PAGING_PARAMS) !== [];
    }

    /** $url without its query string (and fragment). */
    private static function withoutQuery(string $url): string
    {
        return (string) preg_replace('/[?#].*\z/s', '', $url);
    }

    /** $url without utm_* and the other tracking parameters, its other parameters untouched. */
    private static function withoutTracking(string $url): string
    {
        $parts = explode('?', (string) preg_replace('/#.*\z/s', '', $url), 2);
        if (!isset($parts[1]) || $parts[1] === '') {
            return $parts[0];
        }
        $kept = array_filter(explode('&', $parts[1]), static function (string $pair): bool {
            $name = strtolower(urldecode(explode('=', $pair, 2)[0]));
            return $name !== '' && !str_starts_with($name, 'utm_') && !in_array($name, self::TRACKING_PARAMS, true);
        });
        return $kept ? $parts[0] . '?' . implode('&', $kept) : $parts[0];
    }

    /**
     * Open Graph type: a person's page is a profile, a book a book, a video a
     * video; any other work is an article, and a descriptive record, an item
     * set or a media page is a website.
     */
    private function ogType(AbstractResourceEntityRepresentation $resource): string
    {
        if (!$resource instanceof ItemRepresentation) {
            return 'website';
        }
        $kind = $this->kinds->forResource($resource);
        return match (true) {
            $kind === CitationKind::Person => 'profile',
            $kind->isAuthorityRecord() => 'website',
            $kind === CitationKind::Book => 'book',
            $kind === CitationKind::Video => 'video.other',
            default => 'article',
        };
    }

    /** The properties each Open Graph type defines, where the record has them. */
    private function ogTypeDetails(PhpRenderer $view, AbstractResourceEntityRepresentation $resource): void
    {
        if (!$resource instanceof ItemRepresentation) {
            return;
        }
        $type = $this->ogType($resource);
        $tags = [];
        if ($type === 'profile') {
            $creator = Creator::parse((string) $resource->displayTitle(), false);
            if ($creator->given !== null) {
                $tags['profile:first_name'] = $creator->given;
                $tags['profile:last_name'] = (string) $creator->family;
            }
        } elseif ($type === 'book') {
            $tags['book:isbn'] = $this->isbn($resource);
        } elseif ($type === 'article') {
            try {
                $modified = $resource->modified();
            } catch (\Throwable $e) {
                $modified = null;
            }
            if ($modified instanceof \DateTimeInterface) {
                $tags['article:modified_time'] = $modified->format(DATE_ATOM);
            }
        }
        foreach ($tags as $property => $content) {
            if ($content !== null && $content !== '') {
                $this->head->property($view, $property, $content);
            }
        }
    }

    /**
     * The resource's own image: a thumbnail chosen for it, else the large
     * derivative of its primary media. Omeka gives a media with no derivative
     * a generic icon (an audio or a PDF symbol) as its thumbnail URL; that is
     * no picture of the record, so it is not used. Null when there is none.
     */
    private function resourceImage(PhpRenderer $view, AbstractResourceEntityRepresentation $resource): ?string
    {
        try {
            $asset = $resource->thumbnail();
            if ($asset) {
                return $this->absolutize($view, $asset->assetUrl());
            }
        } catch (\Throwable $e) {
            // no chosen thumbnail
        }

        $media = null;
        if ($resource instanceof ItemRepresentation) {
            $media = $resource->primaryMedia();
        } elseif ($resource instanceof MediaRepresentation) {
            $media = $resource;
        }
        if ($media instanceof MediaRepresentation && $media->hasThumbnails()) {
            $thumb = $media->thumbnailUrl('large');
            if ($thumb) {
                return $this->absolutize($view, $thumb);
            }
        }
        return null;
    }

    /**
     * Omeka file/asset URLs are already absolute (scheme + host); leave those
     * untouched and only prepend the host to a root-relative path.
     */
    private function absolutize(PhpRenderer $view, string $url): string
    {
        if ($url === '' || preg_match('#^https?://#i', $url)) {
            return $url;
        }
        return $view->serverUrl($url);
    }

    private function absoluteResourceUrl(
        AbstractResourceEntityRepresentation $resource,
        SiteRepresentation $site
    ): ?string {
        try {
            return $this->onHomeHost($resource->siteUrl($site->slug(), true), $site);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * A JSON-LD block, with every URL the router built on the request's host
     * moved to the site's home host ({@see onHomeHost()}). The breadcrumb, the
     * WebSite and DataCatalog nodes and linked records take their URLs from
     * the router, which copies the request's host; this is the one place all
     * of them pass. URLs on any other origin (the linked-data base, an
     * authority, a site on another host) are left alone.
     *
     * @param array<mixed> $node
     */
    private function jsonLd(PhpRenderer $view, array $node, SiteRepresentation $site): void
    {
        $hosts = $this->siteScope->hosts();
        if ($hosts->isActive()) {
            $requestOrigin = rtrim((string) $view->serverUrl(), '/') . '/';
            $slug = (string) $site->slug();
            array_walk_recursive($node, static function (mixed &$value) use ($requestOrigin, $hosts, $slug): void {
                if (is_string($value) && str_starts_with($value, $requestOrigin)) {
                    $value = $hosts->onHomeHost($value, $slug);
                }
            });
        }
        $this->head->jsonLd($view, $node);
    }

    /**
     * An absolute URL on the home host of the site it belongs to. The router
     * and serverUrl() copy the request's host, and a request on a name DRE
     * Site URLs does not know (an IP address, an internal host) must not
     * advertise that name as canonical. Untouched without that module.
     */
    private function onHomeHost(string $url, ?SiteRepresentation $site): string
    {
        return $this->siteScope->hosts()->onHomeHost($url, $site !== null ? (string) $site->slug() : null);
    }

    private function resolveDefaultImage(PhpRenderer $view, ?SiteRepresentation $site = null): ?string
    {
        $siteKey = $site !== null ? (int) $site->id() : 0;
        if (array_key_exists($siteKey, $this->defaultImageUrls)) {
            return $this->defaultImageUrls[$siteKey];
        }
        $assetId = $this->siteScope->defaultShareImageId($site);
        $this->defaultImageUrls[$siteKey] = $assetId > 0 ? $this->assetUrl($view, $assetId) : null;
        return $this->defaultImageUrls[$siteKey];
    }

    private function assetUrl(PhpRenderer $view, int $assetId): ?string
    {
        if ($assetId <= 0) {
            return null;
        }
        try {
            $asset = $view->api()->read('assets', $assetId)->getContent();
            return $this->absolutize($view, $asset->assetUrl());
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Accept either a full <meta …> snippet pasted from the search console or a
     * bare token, and return just the token. A snippet for another meta (the
     * Bing tag pasted into the Google field) yields nothing rather than a tag
     * under the wrong name.
     */
    private function extractToken(string $raw, string $metaName): string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return '';
        }
        if (stripos($raw, '<meta') !== false) {
            if (
                preg_match('/\bname\s*=\s*(["\'])(.*?)\1/i', $raw, $name)
                && strcasecmp(trim($name[2]), $metaName) !== 0
            ) {
                return '';
            }
            return preg_match('/\bcontent\s*=\s*(["\'])(.*?)\1/i', $raw, $m) ? trim($m[2]) : '';
        }
        // Strip accidental surrounding quotes/markup.
        return trim(strip_tags($raw), " \t\n\r\0\x0B\"'");
    }

    private function truncate(string $text): string
    {
        $text = trim(preg_replace('/\s+/', ' ', $text) ?? '');
        if (mb_strlen($text) <= self::DESCRIPTION_MAX) {
            return $text;
        }
        $cut = mb_substr($text, 0, self::DESCRIPTION_MAX - 1);
        $lastSpace = mb_strrpos($cut, ' ');
        if ($lastSpace !== false && $lastSpace > 0) {
            $cut = mb_substr($cut, 0, $lastSpace);
        }
        return rtrim($cut, " ,.;:") . '…';
    }

    /**
     * og:locale is language_TERRITORY ("en_US"). The page language comes from
     * ViewLocale — `lang` is a view helper, so a method_exists() guard never
     * finds it, which is how every page used to say "en".
     */
    private function ogLocale(PhpRenderer $view): string
    {
        return self::openGraphLocale(ViewLocale::resolve($view));
    }

    /** A language tag ("fr", "en-US") as Open Graph writes it. */
    private static function openGraphLocale(string $lang): string
    {
        $lang = str_replace('-', '_', $lang);
        if (str_contains($lang, '_')) {
            [$language, $territory] = explode('_', $lang, 2);
            return strtolower($language) . '_' . strtoupper($territory);
        }
        return self::OG_LOCALES[strtolower($lang)] ?? strtolower($lang);
    }

    private function jsonLdEnabled(): bool
    {
        return $this->settings->isOn('dre_seo_jsonld_enabled', true);
    }

    private function citationsEnabled(): bool
    {
        return $this->settings->isOn('dre_seo_citation_meta', true);
    }
}
