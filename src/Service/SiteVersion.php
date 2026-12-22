<?php
declare(strict_types=1);

namespace DRESeo\Service;

use Omeka\Api\Representation\SiteRepresentation;

/** One language version of a site: a member of its language group that search engines may index. */
final class SiteVersion
{
    public function __construct(
        public readonly SiteRepresentation $site,
        /** The site's locale as a BCP 47 tag, what `hreflang` takes: "en-US", "fr". */
        public readonly string $hreflang,
        /** Whether it is the `x-default`, for a reader whose language no version has. */
        public readonly bool $isDefault = false,
    ) {
    }

    public function siteId(): int
    {
        return (int) $this->site->id();
    }

    public function slug(): string
    {
        return (string) $this->site->slug();
    }

    /** The language without its region: "en" for "en-US". */
    public function language(): string
    {
        return strtolower(explode('-', $this->hreflang, 2)[0]);
    }
}
