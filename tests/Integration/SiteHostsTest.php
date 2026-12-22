<?php
declare(strict_types=1);

namespace DRESeo\Test\Integration;

use DRESeo\Controller\SitemapController;
use DRESeo\Listener\ContentChanges;
use DRESeo\Service\Controller\SitemapControllerFactory;
use DRESeo\Service\DefaultSite;
use DRESeo\Service\PingQueue;
use DRESeo\Service\SettingsGate;
use DRESeo\Service\SiteHosts;
use DRESeo\Service\SiteScope;
use DRESeo\Service\SiteScopeFactory;
use DRESeo\Test\Double\FakeSiteUrls;
use DRESeo\Test\Double\InMemoryPingOutbox;
use DRESeo\Test\Integration\Double\FixedSite;
use Laminas\EventManager\Event;
use Laminas\Http\Request;
use Laminas\Http\Response;
use Laminas\Mvc\Controller\PluginManager;
use Laminas\Mvc\MvcEvent;
use Laminas\Router\RouteMatch;
use Omeka\Api\Adapter\ItemSetAdapter;
use Omeka\Api\Manager;
use Omeka\Api\Representation\ItemSetRepresentation;
use Omeka\Api\Representation\SiteRepresentation;
use Omeka\Api\Request as ApiRequest;
use Omeka\Api\Response as ApiResponse;
use Omeka\Entity\ItemSet;
use Omeka\Job\Dispatcher;

/**
 * DRE SEO under DRE Site URLs, whose contract (`DRESiteUrls\SiteUrls`) is
 * stood in for by tests/Double/FakeSiteUrls and taken from the service
 * manager as the module's factories take it. AMIRA (1, the default site)
 * lives on the primary host `data.example.test`, ICDL (3) at `/s/icdl`, and
 * WM2W (4) at the root of `wm2w.example.test`. All three have a sitemap.
 */
final class SiteHostsTest extends OmekaTestCase
{
    private const PRIMARY = 'data.example.test';
    private const WM2W = 'wm2w.example.test';
    private const KEY = 'a1b2c3d4e5f60718';

    protected function setUp(): void
    {
        parent::setUp();

        $amira = new FixedSite(1, 'amira', 'AMIRA', true);
        $sites = [$amira, new FixedSite(3, 'icdl', 'ICDL', true), new FixedSite(4, 'wm2w', 'WM2W', true)];
        $api = $this->createStub(Manager::class);
        $api->method('read')->willReturn(new ApiResponse($amira));
        $api->method('search')->willReturn(new ApiResponse($sites));

        $this->services->setAllowOverride(true);
        $this->services->setService('Omeka\ApiManager', $api);
        $this->services->setService(DefaultSite::class, new DefaultSite($api, $this->settings));
        $this->settings->set('default_site', 1);
        $this->settings->set('dre_seo_sitemap_enabled', '1');
        $this->settings->set('dre_seo_sitemap_ttl', '0');
        $this->settings->set('dre_seo_indexnow_key', self::KEY);
        foreach ([3, 4] as $id) {
            $this->siteSettings->set(SiteScope::SETTING_SITEMAP_INCLUDE, '1', $id);
        }
    }

    /**
     * The request comes in on $host; DRE Site URLs is installed unless $siteUrls is false.
     *
     * @param list<string> $bare sites served without `/s/` on the primary host
     */
    private function onHost(string $host, bool $siteUrls = true, array $bare = []): void
    {
        $this->services->setService(
            SiteHosts::SERVICE,
            new FakeSiteUrls($siteUrls ? ['wm2w' => self::WM2W] : [], $bare, self::PRIMARY, $host)
        );
        // Built by its factory, so the service is found as in production.
        $this->services->setService(SiteScope::class, (new SiteScopeFactory())($this->services, SiteScope::class));
    }

    /** @param array<string,string> $params route parameters beyond the controller and action */
    private function dispatch(string $host, string $action, array $params = []): Response
    {
        $this->requestOn($host);
        $event = new MvcEvent();
        $event->setRouteMatch(new RouteMatch(['controller' => SitemapController::class, 'action' => $action] + $params));

        $controller = (new SitemapControllerFactory())($this->services, SitemapController::class);
        $controller->setPluginManager(new PluginManager($this->services));
        $controller->setEvent($event);
        $response = $controller->dispatch(new Request(), new Response());
        $this->assertInstanceOf(Response::class, $response);
        return $response;
    }

    /** @return list<string> */
    private static function sitemapLines(Response $robots): array
    {
        preg_match_all('/^Sitemap: (.+)$/m', $robots->getContent(), $lines);
        return $lines[1];
    }

    public function testOnASitesOwnHostRobotsTxtAndTheSitemapAreThatSitesAlone(): void
    {
        $this->onHost(self::WM2W);

        $robots = $this->dispatch(self::WM2W, 'robots');
        $this->assertSame(['https://wm2w.example.test/sitemap.xml'], self::sitemapLines($robots));

        $index = $this->dispatch(self::WM2W, 'index');
        $this->assertSame(200, $index->getStatusCode());
        $this->assertStringContainsString('<loc>https://wm2w.example.test/sitemap-pages.xml</loc>', $index->getContent());
        $this->assertStringContainsString('<loc>https://wm2w.example.test/sitemap-items-1.xml</loc>', $index->getContent());
        $this->assertStringNotContainsString(self::PRIMARY, $index->getContent());

        $items = $this->dispatch(self::WM2W, 'items', ['chunk' => '1']);
        $this->assertSame(200, $items->getStatusCode());
        $this->assertStringContainsString('<urlset', $items->getContent());

        // Kept out of the sitemaps, its host has none.
        $this->siteSettings->set(SiteScope::SETTING_SITEMAP_INCLUDE, '0', 4);
        $this->onHost(self::WM2W);
        $this->assertSame(404, $this->dispatch(self::WM2W, 'index')->getStatusCode());
        $this->assertSame([], self::sitemapLines($this->dispatch(self::WM2W, 'robots')));
    }

    public function testThePrimaryHostLeavesASiteWithItsOwnHostToThatHost(): void
    {
        $this->onHost(self::PRIMARY);

        $robots = $this->dispatch(self::PRIMARY, 'robots');
        $this->assertSame(
            ['https://data.example.test/sitemap.xml', 'https://data.example.test/s/icdl/sitemap.xml'],
            self::sitemapLines($robots)
        );

        $index = $this->dispatch(self::PRIMARY, 'index');
        $this->assertStringContainsString('<loc>https://data.example.test/sitemap-pages.xml</loc>', $index->getContent());
    }

    /**
     * AMIRA lives at `/amira/` and WM2W at the root of its own host: the
     * query-variant rules name those addresses on the host that serves them,
     * beside core's `/s/*`, and leave DRE Search's API alone.
     */
    public function testTheQueryVariantRulesFollowEachSitesAddress(): void
    {
        $this->onHost(self::PRIMARY, true, ['amira']);
        $primary = $this->dispatch(self::PRIMARY, 'robots')->getContent();
        foreach (['/s/*', '/amira'] as $prefix) {
            $this->assertStringContainsString("\nDisallow: $prefix/dre-search?\n", $primary);
            $this->assertStringContainsString("\nDisallow: $prefix/item-set/*?\n", $primary);
            $this->assertStringContainsString("\nAllow: $prefix/item?page=\n", $primary);
        }
        $this->assertStringNotContainsString("\nDisallow: /item?\n", $primary, 'WM2W is on another host');

        $this->onHost(self::WM2W, true, ['amira']);
        $own = $this->dispatch(self::WM2W, 'robots')->getContent();
        $this->assertStringContainsString("\nDisallow: /item?\n", $own);
        $this->assertStringContainsString("\nDisallow: /dre-search?\n", $own);
        $this->assertStringContainsString("\nAllow: /item?page=\n", $own);
        $this->assertStringNotContainsString('/amira/', $own);
    }

    /**
     * A request on a name the rules do not know (an IP address) is answered
     * as the primary host, and never puts that name into a sitemap.
     */
    public function testAnUnknownHostNameIsNeverAdvertised(): void
    {
        $this->onHost('10.0.0.5');

        $robots = $this->dispatch('10.0.0.5', 'robots');
        $this->assertSame(
            ['https://data.example.test/sitemap.xml', 'https://data.example.test/s/icdl/sitemap.xml'],
            self::sitemapLines($robots)
        );
        $index = $this->dispatch('10.0.0.5', 'index');
        $this->assertStringNotContainsString('10.0.0.5', $index->getContent());
    }

    /** Without DRE Site URLs' rules, the request's host is used, as it always was. */
    public function testWithoutRulesEverySiteIsListedOnTheRequestsHost(): void
    {
        $this->onHost(self::WM2W, false);

        $this->assertSame(
            [
                'https://wm2w.example.test/sitemap.xml',
                'https://wm2w.example.test/s/icdl/sitemap.xml',
                'https://wm2w.example.test/s/wm2w/sitemap.xml',
            ],
            self::sitemapLines($this->dispatch(self::WM2W, 'robots'))
        );
    }

    /**
     * llms.txt describes the default site, AMIRA: a sub-site's own host does
     * not serve it, and would otherwise send agents to AMIRA.
     */
    public function testLlmsTxtIsNotServedOnASitesOwnHost(): void
    {
        $this->onHost(self::WM2W);
        $this->assertSame(404, $this->dispatch(self::WM2W, 'llms')->getStatusCode());

        $this->onHost(self::PRIMARY);
        $primary = $this->dispatch(self::PRIMARY, 'llms');
        $this->assertSame(200, $primary->getStatusCode());
        $this->assertStringContainsString('https://data.example.test/', $primary->getContent());
        $this->assertStringNotContainsString(self::WM2W, $primary->getContent());
    }

    /** IndexNow fetches the key from the host of the URLs it is sent, so every host serves it. */
    public function testTheIndexNowKeyIsServedOnEveryHost(): void
    {
        foreach ([self::PRIMARY, self::WM2W, '10.0.0.5'] as $host) {
            $this->onHost($host);
            $key = $this->dispatch($host, 'indexNowKey', ['key' => self::KEY]);
            $this->assertSame(200, $key->getStatusCode(), $host);
            $this->assertSame(self::KEY . "\n", $key->getContent());
        }
    }

    /**
     * Each URL is queued under its site's home host, whatever host the save
     * came in on: the job submits each host on its own, with that host's key
     * file ({@see PingSearchEnginesTest}).
     */
    public function testIndexNowURLsNameEachSitesOwnHost(): void
    {
        $this->onHost('10.0.0.5');
        $this->settings->set('dre_seo_ping_enabled', '1');
        $outbox = new InMemoryPingOutbox();
        $this->services->setService(PingQueue::class, new PingQueue(
            $this->services->get(SettingsGate::class),
            $this->createStub(Dispatcher::class),
            $outbox,
            $this->services->get('Omeka\Logger')
        ));

        // The router builds a URL on the request's host unless the site lives
        // on another one, which DRE Site URLs' route then names.
        $set = $this->createStub(ItemSetRepresentation::class);
        $set->method('id')->willReturn(7);
        $set->method('siteUrl')->willReturnCallback(static fn (string $slug): string => $slug === 'wm2w'
            ? 'https://wm2w.example.test/item-set/7'
            : 'http://10.0.0.5/s/' . $slug . '/item-set/7');
        $sites = [$this->siteWithSet(1, 'amira', $set), $this->siteWithSet(3, 'icdl', $set), $this->siteWithSet(4, 'wm2w', $set)];
        $api = $this->createStub(Manager::class);
        $api->method('read')->willReturn(new ApiResponse($sites[0]));
        $api->method('search')->willReturn(new ApiResponse($sites));
        $this->services->setService('Omeka\ApiManager', $api);
        $this->services->setService(DefaultSite::class, new DefaultSite($api, $this->settings));
        $this->services->setService(SiteScope::class, (new SiteScopeFactory())($this->services, SiteScope::class));

        $adapter = $this->createStub(ItemSetAdapter::class);
        $adapter->method('getRepresentation')->willReturn($set);
        $entity = new ItemSet();
        $entity->setIsPublic(true);
        (new ContentChanges($this->services))->handleContentChange(new Event('api.update.post', $adapter, [
            'request' => new ApiRequest(ApiRequest::UPDATE, 'item_sets'),
            'response' => new ApiResponse($entity),
        ]));

        $this->assertSame([
            'https://data.example.test/s/amira/item-set/7',
            'https://data.example.test/s/icdl/item-set/7',
            'https://wm2w.example.test/item-set/7',
        ], $outbox->pushed);
    }

    private function siteWithSet(int $id, string $slug, ItemSetRepresentation $set): SiteRepresentation
    {
        $wrapper = new class ($set) {
            public function __construct(private readonly ItemSetRepresentation $set)
            {
            }

            public function itemSet(): ItemSetRepresentation
            {
                return $this->set;
            }
        };
        $site = $this->createStub(SiteRepresentation::class);
        $site->method('id')->willReturn($id);
        $site->method('slug')->willReturn($slug);
        $site->method('title')->willReturn(strtoupper($slug));
        $site->method('isPublic')->willReturn(true);
        $site->method('siteItemSets')->willReturn([$wrapper]);
        return $site;
    }
}
