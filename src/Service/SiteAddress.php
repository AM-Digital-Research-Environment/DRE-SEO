<?php
declare(strict_types=1);

namespace DRESeo\Service;

use Laminas\Router\RouteInterface;
use Laminas\View\Helper\ServerUrl;
use Omeka\Api\Representation\SiteRepresentation;

/**
 * A site's absolute base URL, for the documents and screens that build URLs
 * outside a page: robots.txt, the sitemaps, llms.txt and Admin → SEO.
 *
 * In order of precedence: the site's home host when DRE Site URLs knows it
 * ({@see SiteHosts}), then Omeka's Server URL setting (4.3.0), then the host
 * of the request. The last two come from the serverUrl() view helper, the one
 * place Omeka applies the setting. The controllers' url() plugin asks the
 * router for a canonical URL instead, which copies the request's host and
 * would put a proxy's internal name into the sitemap.
 */
final class SiteAddress
{
    public function __construct(
        private readonly SiteHosts $hosts,
        private readonly RouteInterface $router,
        private readonly ServerUrl $serverUrl,
    ) {
    }

    /** The site's base URL, without a trailing slash. */
    public function url(SiteRepresentation $site): string
    {
        $slug = (string) $site->slug();
        $known = $this->hosts->siteUrl($slug);
        if ($known !== null) {
            return $known;
        }
        $path = (string) $this->router->assemble(['site-slug' => $slug], ['name' => 'site']);
        return rtrim(($this->serverUrl)($path), '/');
    }

    /** `scheme://host[:port]` of the site's base URL. */
    public function origin(SiteRepresentation $site): string
    {
        return SiteHosts::origin($this->url($site));
    }
}
