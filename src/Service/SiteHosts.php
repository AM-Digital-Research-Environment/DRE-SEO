<?php
declare(strict_types=1);

namespace DRESeo\Service;

use Psr\Container\ContainerInterface;

/**
 * Which host each site lives on, read from DRE Site URLs when it is
 * installed: the one place this module asks that question.
 *
 * DRE Site URLs (`DRESiteUrls\SiteUrls`) can give a site a host of its own
 * (`wm2w.…/item/5`) or drop `/s/` on the primary host. Omeka's router then
 * builds every site URL right on a known host, but three things here cannot
 * come from the router alone: which site a host's `/robots.txt` and
 * `/sitemap.xml` speak for, which sites the primary host's robots.txt leaves
 * to their own hosts, and the host of an absolute URL built on a request that
 * came in on a name the rules do not know (an IP address, `http://web/`),
 * which the router copies from that request.
 *
 * The module is optional and is never type-hinted: it is held as a plain
 * object and called through the methods its contract documents. Without it,
 * or while its rules are switched off, {@see isActive()} is false and every
 * method answers as before it existed: no site has a host, every site is
 * listed here, URLs are returned untouched.
 */
final class SiteHosts
{
    /** The service name of DRE Site URLs' contract. */
    public const SERVICE = 'DRESiteUrls\SiteUrls';

    public function __construct(private readonly ?object $siteUrls = null)
    {
    }

    public static function fromContainer(ContainerInterface $services): self
    {
        try {
            $siteUrls = $services->has(self::SERVICE) ? $services->get(self::SERVICE) : null;
        } catch (\Throwable $e) {
            $siteUrls = null;
        }
        return new self(is_object($siteUrls) ? $siteUrls : null);
    }

    /** Whether any site has an address other than core's `/s/<slug>`. */
    public function isActive(): bool
    {
        $siteUrls = $this->siteUrls;
        if ($siteUrls === null || !method_exists($siteUrls, 'isActive')) {
            return false;
        }
        try {
            return (bool) $siteUrls->isActive();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** The site served at the root of the host of this request, if any. */
    public function currentHostSite(): ?string
    {
        return $this->isActive() ? self::slugOrNull($this->call('currentHostSite')) : null;
    }

    /**
     * Whether this request came in on a site's own host other than the
     * primary one, which then speaks for that site alone.
     */
    public function onDedicatedHost(): bool
    {
        return $this->isActive() && $this->call('onDedicatedHost') === true;
    }

    /**
     * Whether a site lives on a host other than the primary one, so that
     * host, not the primary, carries its sitemap.
     */
    public function onOtherHost(string $slug): bool
    {
        if (!$this->isActive()) {
            return false;
        }
        $hosts = $this->call('hosts');
        $host = is_array($hosts) ? ($hosts[$slug] ?? null) : null;
        return is_string($host) && $host !== '' && $host !== $this->call('primaryHost');
    }

    /**
     * Whether a site is served at the root of a host (its own, or the
     * primary): its sitemap is then that host's `/sitemap.xml`.
     */
    public function atHostRoot(string $slug): bool
    {
        if (!$this->isActive()) {
            return false;
        }
        $hosts = $this->call('hosts');
        return is_array($hosts) && is_string($hosts[$slug] ?? null);
    }

    /** Whether some site is served at the root of the primary host. */
    public function primaryHostHasRootSite(): bool
    {
        if (!$this->isActive()) {
            return false;
        }
        $primary = $this->call('primaryHost');
        return is_string($primary) && self::slugOrNull($this->call('siteForHost', $primary)) !== null;
    }

    /**
     * Whether a site's sitemap belongs in the robots.txt of this request's
     * host: on a site's own host only that site's, on the primary host (or a
     * name the rules do not know) every site that lives there.
     */
    public function listedHere(string $slug): bool
    {
        if (!$this->isActive()) {
            return true;
        }
        if ($this->onDedicatedHost()) {
            return $this->currentHostSite() === $slug;
        }
        return !$this->onOtherHost($slug);
    }

    /**
     * What the paths of the sites on this request's host start with, where
     * that is not core's `/s/<slug>`: `/<slug>` for a site served without
     * `/s/` on the primary host, `''` for a site at the root of this host.
     * robots.txt states its site rules for these addresses too.
     *
     * @return list<string>
     */
    public function prefixesHere(): array
    {
        if (!$this->isActive()) {
            return [];
        }
        if ($this->onDedicatedHost()) {
            return [''];
        }
        $prefixes = $this->primaryHostHasRootSite() ? [''] : [];
        $bare = $this->call('bareSlugs');
        foreach (is_array($bare) ? $bare : [] as $slug) {
            $slug = self::slugOrNull($slug);
            // A site with a host of its own is at that host's root, bare or not.
            if ($slug !== null && !$this->atHostRoot($slug)) {
                $prefixes[] = '/' . $slug;
            }
        }
        return $prefixes;
    }

    /**
     * A site's base URL on its home host, without a trailing slash (a site
     * at the root of its host is `https://host`); null while inactive, when
     * the router's URL stands.
     */
    public function siteUrl(string $slug): ?string
    {
        if (!$this->isActive()) {
            return null;
        }
        $url = $this->call('siteUrl', $slug, true);
        return is_string($url) && preg_match('#^https?://#i', $url) ? rtrim($url, '/') : null;
    }

    /**
     * An absolute URL moved onto the home host of the site it belongs to
     * (the site of this request's host when no slug is given, else the
     * primary host): path and query kept, only the origin replaced. A URL the
     * router built on an unknown host name then names the real one. Returned
     * untouched while inactive, or when it is not absolute.
     */
    public function onHomeHost(string $url, ?string $slug = null): string
    {
        if (!$this->isActive() || !preg_match('#^(https?://[^/?\#]+)(.*)\z#is', $url, $parts)) {
            return $url;
        }
        $slug ??= $this->currentHostSite();
        if ($slug !== null) {
            $origin = $this->siteUrl($slug);
            $origin = $origin !== null ? self::origin($origin) : null;
        } else {
            $primary = $this->call('primaryHost');
            $origin = is_string($primary) && $primary !== ''
                ? (string) parse_url($parts[1], PHP_URL_SCHEME) . '://' . $primary
                : null;
        }
        return $origin !== null ? $origin . $parts[2] : $url;
    }

    /** `scheme://host[:port]` of an absolute URL. */
    public static function origin(string $url): string
    {
        $parts = parse_url($url);
        $origin = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '');
        if (!empty($parts['port'])) {
            $origin .= ':' . $parts['port'];
        }
        return $origin;
    }

    private function call(string $method, mixed ...$arguments): mixed
    {
        $siteUrls = $this->siteUrls;
        if ($siteUrls === null || !method_exists($siteUrls, $method)) {
            return null;
        }
        try {
            return $siteUrls->{$method}(...$arguments);
        } catch (\Throwable $e) {
            return null;
        }
    }

    private static function slugOrNull(mixed $slug): ?string
    {
        return is_string($slug) && $slug !== '' ? $slug : null;
    }
}
