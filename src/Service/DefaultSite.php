<?php
declare(strict_types=1);

namespace DRESeo\Service;

use Omeka\Api\Exception\NotFoundException;
use Omeka\Api\Manager as ApiManager;
use Omeka\Api\Representation\SiteRepresentation;
use Omeka\Settings\Settings;

/**
 * The site whose URLs are canonical outside a site request — the sitemap and
 * robots.txt at the host root, the /cite downloads, the IndexNow pings and the
 * admin dashboard all speak for one site: Omeka's configured default site, else
 * the first site. Resolved once per request, once it has been resolved: a
 * failed lookup is tried again on the next call.
 */
final class DefaultSite
{
    private ?SiteRepresentation $site = null;
    private bool $resolved = false;

    public function __construct(
        private readonly ApiManager $api,
        private readonly Settings $settings,
    ) {
    }

    /** The site, or null when there is none or the database cannot say. */
    public function get(): ?SiteRepresentation
    {
        try {
            return $this->resolve();
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * The site, or null when there is none; a database that cannot be read
     * throws, so the sitemap can answer 503 rather than 404 (a crawler reads
     * 404 as the sitemap gone). A configured default site that no longer
     * exists falls through to the first site.
     */
    public function resolve(): ?SiteRepresentation
    {
        if ($this->resolved) {
            return $this->site;
        }

        $defaultSiteId = (int) $this->settings->get('default_site');
        if ($defaultSiteId) {
            try {
                $site = $this->api->read('sites', $defaultSiteId)->getContent();
                if ($site instanceof SiteRepresentation) {
                    return $this->remember($site);
                }
            } catch (NotFoundException $e) {
                // deleted since it was configured: fall through to the first site
            }
        }
        $sites = $this->api->search('sites', ['limit' => 1])->getContent();
        $site = $sites[0] ?? null;

        return $this->remember($site instanceof SiteRepresentation ? $site : null);
    }

    private function remember(?SiteRepresentation $site): ?SiteRepresentation
    {
        $this->resolved = true;
        return $this->site = $site;
    }
}
