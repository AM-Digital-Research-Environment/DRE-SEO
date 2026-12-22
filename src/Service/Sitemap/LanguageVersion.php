<?php
declare(strict_types=1);

namespace DRESeo\Service\Sitemap;

/** What a sitemap needs to know of one language version of its site ({@see \DRESeo\Service\SiteVersion}). */
final class LanguageVersion
{
    /**
     * @param string    $siteUrl            the version's site root, on its own host
     * @param bool      $isDefault          whether it is the `x-default`
     * @param bool      $excludeProjectSets whether its project item sets redirect
     * @param list<int> $noindexPageIds     its pages an editor set to noindex
     */
    public function __construct(
        public readonly int $siteId,
        public readonly string $hreflang,
        public readonly string $siteUrl,
        public readonly bool $isDefault = false,
        public readonly bool $excludeProjectSets = false,
        public readonly array $noindexPageIds = [],
    ) {
    }
}
