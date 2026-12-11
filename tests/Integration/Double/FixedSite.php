<?php
declare(strict_types=1);

namespace DRESeo\Test\Integration\Double;

use Omeka\Api\Representation\SiteRepresentation;

/** Site 1, slug `amira`, with no homepage: a real representation class, no database. */
final class FixedSite extends SiteRepresentation
{
    public function __construct(
        private readonly int $siteId = 1,
        private readonly string $siteSlug = 'amira',
        private readonly string $siteTitle = 'AMIRA Smoke',
        private readonly bool $public = true,
    ) {
    }

    public function id(): int
    {
        return $this->siteId;
    }

    public function slug(): string
    {
        return $this->siteSlug;
    }

    public function title(): string
    {
        return $this->siteTitle;
    }

    public function isPublic(): bool
    {
        return $this->public;
    }

    public function homepage(): ?object
    {
        return null;
    }
}
