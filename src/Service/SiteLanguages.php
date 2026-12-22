<?php
declare(strict_types=1);

namespace DRESeo\Service;

use Omeka\Api\Representation\AbstractResourceEntityRepresentation;
use Omeka\Api\Representation\ItemSetRepresentation;
use Omeka\Api\Representation\SitePageRepresentation;
use Omeka\Api\Representation\SiteRepresentation;
use Omeka\Settings\Settings;
use Omeka\Settings\SiteSettings;

/**
 * Which sites are one site in several languages, and which of them have a
 * given record or page: the one place this module asks that question.
 *
 * AMIRA has one Omeka site per language over the same records. The
 * Internationalisation module groups them in a global setting, which is read
 * here; a site is never recognised by its slug. The module is optional: without
 * it no site has a language version, and nothing this class feeds (the
 * `hreflang` links, their copy in the sitemaps, `og:locale:alternate`, the
 * language of a citation download) is written.
 *
 * Only versions a search engine may index count: a public site that is not
 * closed to them. A French site still in preparation is therefore named
 * nowhere until it is made public.
 */
final class SiteLanguages
{
    /** Internationalisation's groups: site slug => the slugs of its group, itself included. */
    public const GROUPS_SETTING = 'internationalisation_site_groups';

    /** The language whose version is the `x-default`. */
    private const DEFAULT_LANGUAGE = 'en';

    /** @param bool $enabled whether Internationalisation is active: its setting outlives it */
    public function __construct(
        private readonly SiteScope $scope,
        private readonly Settings $settings,
        private readonly SiteSettings $siteSettings,
        private readonly PageSeoStore $pageSeo,
        private readonly ProjectResolver $projects,
        private readonly PageTranslations $pages,
        private readonly bool $enabled,
    ) {
    }

    /**
     * The ids of the sites grouped with $site, itself included, whether or not
     * they can be indexed; $site alone when it is in no group.
     *
     * @return non-empty-list<int>
     */
    public function groupIds(SiteRepresentation $site): array
    {
        $own = (int) $site->id();
        $ids = [$own];
        foreach ($this->group($site) as $member) {
            if ((int) $member->id() !== $own) {
                $ids[] = (int) $member->id();
            }
        }
        return $ids;
    }

    /**
     * The indexable language versions of $site, itself included and the
     * default site first. Empty when there is no other, or when $site is not
     * to be indexed itself: alternates must name each other.
     *
     * @return list<SiteVersion>
     */
    public function versions(SiteRepresentation $site): array
    {
        $tags = [];
        $sites = [];
        foreach ($this->group($site) as $member) {
            $tag = $this->hreflang((int) $member->id());
            // One version per language: a second site in the same one is no translation.
            if ($tag !== null && $this->scope->isIndexable($member) && !in_array($tag, $tags, true)) {
                $tags[(int) $member->id()] = $tag;
                $sites[] = $member;
            }
        }
        if (count($sites) < 2 || !isset($tags[(int) $site->id()])) {
            return [];
        }
        $versions = [];
        $hasDefault = false;
        foreach ($sites as $member) {
            $version = new SiteVersion($member, $tags[(int) $member->id()]);
            if (!$hasDefault && $version->language() === self::DEFAULT_LANGUAGE) {
                $version = new SiteVersion($member, $version->hreflang, true);
                $hasDefault = true;
            }
            $versions[] = $version;
        }
        return $versions;
    }

    /**
     * The versions of $site that show $resource at a page of its own. An item
     * set that redirects to its research project in a site has none there.
     *
     * @return list<SiteVersion>
     */
    public function versionsOfResource(AbstractResourceEntityRepresentation $resource, SiteRepresentation $site): array
    {
        return array_values(array_filter(
            $this->versions($site),
            fn (SiteVersion $version): bool => $this->scope->isResourceInSite($resource, $version->site)
                && !($resource instanceof ItemSetRepresentation
                    && $this->projects->redirectTarget($resource, $version->site) !== null)
        ));
    }

    /**
     * The versions of $site that have $page, each with the page's slug there.
     * A private page, or one an editor set to noindex, is no version.
     *
     * @return list<array{version:SiteVersion,slug:string}>
     */
    public function versionsOfPage(SitePageRepresentation $page, SiteRepresentation $site): array
    {
        $versions = $this->versions($site);
        if ($versions === []) {
            return [];
        }
        $own = (int) $site->id();
        $others = array_values(array_filter(
            array_map(static fn (SiteVersion $version): int => $version->siteId(), $versions),
            static fn (int $id): bool => $id !== $own
        ));
        $counterparts = $this->pages->counterparts($own, $others)[(int) $page->id()] ?? [];
        $counterparts[$own] = ['id' => (int) $page->id(), 'slug' => (string) $page->slug()];

        $found = [];
        foreach ($versions as $version) {
            $there = $counterparts[$version->siteId()] ?? null;
            if ($there !== null && !$this->pageSeo->isNoindex($version->siteId(), $there['id'])) {
                $found[] = ['version' => $version, 'slug' => $there['slug']];
            }
        }
        return $found;
    }

    /**
     * The version of $site in $language ("fr") that shows $resource, or null
     * when there is none.
     */
    public function siteIn(
        string $language,
        SiteRepresentation $site,
        AbstractResourceEntityRepresentation $resource
    ): ?SiteRepresentation {
        foreach ($this->versionsOfResource($resource, $site) as $version) {
            if ($version->language() === $language) {
                return $version->site;
            }
        }
        return null;
    }

    /**
     * The site to send a visitor to who asked for $resource under $site, which
     * does not hold it: the one public site that does, or, when every public
     * site that does is a version of the same one, its default version. Null
     * when $site holds it, no public site does, or unrelated sites do.
     */
    public function redirectSiteFor(AbstractResourceEntityRepresentation $resource, SiteRepresentation $site): ?SiteRepresentation
    {
        if ($this->scope->isResourceInSite($resource, $site)) {
            return null;
        }
        $holders = $this->scope->publicSitesHolding($resource);
        if (count($holders) < 2) {
            return $holders[0] ?? null;
        }
        $group = $this->groupIds($holders[0]);
        foreach ($holders as $holder) {
            if (!in_array((int) $holder->id(), $group, true)) {
                return null;
            }
        }
        // A permanent redirect to a page closed to search engines would lose
        // the record there, so an open version goes first.
        $open = array_values(array_filter($holders, $this->scope->isIndexable(...)));
        $candidates = $open !== [] ? $open : $holders;
        foreach ($this->versions($candidates[0]) as $version) {
            if ($version->isDefault) {
                foreach ($candidates as $candidate) {
                    if ((int) $candidate->id() === $version->siteId()) {
                        return $candidate;
                    }
                }
            }
        }
        return $candidates[0];
    }

    /**
     * The slugs grouped with $slug. Internationalisation maps each slug to its
     * group, either a list of slugs or an array keyed by them.
     *
     * @return list<string>
     */
    public static function groupOf(string $slug, mixed $groups): array
    {
        $group = is_array($groups) ? (array) ($groups[$slug] ?? []) : [];
        $slugs = is_array(reset($group)) ? array_keys($group) : array_filter($group, 'is_scalar');
        return array_values(array_map('strval', $slugs));
    }

    /**
     * The sites of $site's group, the default site first; empty without one.
     *
     * @return list<SiteRepresentation>
     */
    private function group(SiteRepresentation $site): array
    {
        if (!$this->enabled) {
            return [];
        }
        $slugs = self::groupOf((string) $site->slug(), $this->settings->get(self::GROUPS_SETTING, []));
        if (count($slugs) < 2) {
            return [];
        }
        return array_values(array_filter(
            $this->scope->allSites(),
            static fn (SiteRepresentation $member): bool => in_array((string) $member->slug(), $slugs, true)
        ));
    }

    /**
     * A site's locale as an `hreflang`. A site without one of its own is
     * rendered in the installation's. Null for a locale search engines would
     * reject ("sr_RS@latin").
     */
    private function hreflang(int $siteId): ?string
    {
        $locale = $this->siteSettings->get('locale', null, $siteId) ?: $this->settings->get('locale');
        $tag = is_string($locale) ? str_replace('_', '-', trim($locale)) : '';
        return preg_match('/^[a-z]{2,3}(-[a-z]{4})?(-([a-z]{2}|\d{3}))?$/i', $tag) ? $tag : null;
    }
}
