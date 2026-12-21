<?php
declare(strict_types=1);

namespace DRESeo\Test\Double;

/**
 * A stand-in for DRE Site URLs' contract, the service `DRESiteUrls\SiteUrls`,
 * which this module reads through {@see \DRESeo\Service\SiteHosts} without
 * depending on it. Same methods, same answers as that module's UrlMap for
 * the rules given here: a site with a host lives at its root, a bare site at
 * `/<slug>` on the primary host, every other site at `/s/<slug>`.
 */
final class FakeSiteUrls
{
    /**
     * @param array<string,string> $hosts   slug => host of its own
     * @param list<string>         $bare    slugs served without `/s/`
     * @param ?string              $current the host of the request; null outside HTTP
     */
    public function __construct(
        private readonly array $hosts = [],
        private readonly array $bare = [],
        private readonly ?string $primary = 'data.example.test',
        private readonly ?string $current = 'data.example.test',
    ) {
    }

    public function isActive(): bool
    {
        return $this->hosts !== [] || $this->bare !== [];
    }

    public function siteUrl(string $slug, bool $absolute = true): string
    {
        $prefix = $this->prefix($slug);
        $path = $prefix === '' ? '/' : $prefix;
        $host = $absolute ? ($this->homeHost($slug) ?? $this->current) : null;
        return $host === null ? $path : 'https://' . $host . $path;
    }

    public function prefix(string $slug): string
    {
        if (isset($this->hosts[$slug])) {
            return '';
        }
        return in_array($slug, $this->bare, true) ? '/' . $slug : '/s/' . $slug;
    }

    public function homeHost(string $slug): ?string
    {
        return $this->hosts[$slug] ?? $this->primary;
    }

    public function siteForHost(?string $host): ?string
    {
        $slug = array_search($host, $this->hosts, true);
        return is_string($slug) ? $slug : null;
    }

    public function currentHostSite(): ?string
    {
        return $this->siteForHost($this->current);
    }

    public function onDedicatedHost(): bool
    {
        return $this->currentHostSite() !== null && $this->current !== $this->primary;
    }

    public function primaryHost(): ?string
    {
        return $this->primary;
    }

    /** @return array<string,string> */
    public function hosts(): array
    {
        return $this->hosts;
    }

    /** @return list<string> */
    public function bareSlugs(): array
    {
        return $this->bare;
    }
}
