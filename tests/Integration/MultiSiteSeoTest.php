<?php
declare(strict_types=1);

namespace DRESeo\Test\Integration;

use DRESeo\Controller\SitemapController;
use DRESeo\Listener\ContentChanges;
use DRESeo\Listener\ForeignResourceRedirect;
use DRESeo\Service\Controller\SitemapControllerFactory;
use DRESeo\Service\DefaultSite;
use DRESeo\Service\PingQueue;
use DRESeo\Service\SettingsGate;
use DRESeo\Service\SiteScope;
use DRESeo\Test\Double\InMemoryPingOutbox;
use DRESeo\Test\Integration\Double\FixedItem;
use DRESeo\Test\Integration\Double\FixedSite;
use Laminas\EventManager\Event;
use Laminas\Http\Request;
use Laminas\Http\Response;
use Laminas\Mvc\Application;
use Laminas\Mvc\Controller\Plugin\Url as UrlPlugin;
use Laminas\Mvc\Controller\PluginManager;
use Laminas\Mvc\MvcEvent;
use Laminas\Router\Http\TreeRouteStack;
use Laminas\Router\RouteMatch;
use Laminas\Uri\Http as HttpUri;
use Omeka\Api\Adapter\ItemSetAdapter;
use Omeka\Api\Manager;
use Omeka\Api\Representation\ItemSetRepresentation;
use Omeka\Api\Request as ApiRequest;
use Omeka\Api\Response as ApiResponse;
use Omeka\Entity\ItemSet;
use Omeka\Job\Dispatcher;

/**
 * End-to-end multi-site SEO contracts: foreign-resource 301 redirects,
 * per-site sitemaps & robots.txt, and item-set site scoping in IndexNow.
 */
final class MultiSiteSeoTest extends OmekaTestCase
{
    public function testForeignResourceRedirectsToSolePublicSite(): void
    {
        $amira = new FixedSite(1, 'amira', 'AMIRA', true);
        $icdl = new FixedSite(3, 'icdl', 'ICDL', true);
        $icdlItem = new FixedItem(70, 'ICDL Article', true, null, [3 => $icdl]);

        $api = $this->createStub(Manager::class);
        $api->method('read')->willReturnCallback(static function (string $resource, $id) use ($amira, $icdl, $icdlItem): ApiResponse {
            if ($resource === 'sites') {
                return new ApiResponse(($id['slug'] ?? $id) === 'icdl' ? $icdl : $amira);
            }
            return new ApiResponse($icdlItem);
        });
        $api->method('search')->willReturn(new ApiResponse([$amira, $icdl]));

        $this->services->setAllowOverride(true);
        $this->services->setService('Omeka\ApiManager', $api);
        $this->services->setService(DefaultSite::class, new DefaultSite($api, $this->settings));
        $this->services->setService(SiteScope::class, new SiteScope(
            $this->services->get(SettingsGate::class),
            $this->services->get(DefaultSite::class),
            $this->siteSettings,
            $api
        ));

        $app = $this->createStub(Application::class);
        $app->method('getServiceManager')->willReturn($this->services);

        $request = new Request();
        $request->setMethod('GET');
        $event = new MvcEvent();
        $event->setApplication($app);
        $event->setRequest($request);
        $event->setResponse(new Response());
        $event->getViewModel()->setVariable('site', $amira);
        $event->setRouteMatch(new RouteMatch([
            '__SITE__' => true,
            'site-slug' => 'amira',
            'controller' => 'Omeka\Controller\Site\Item',
            'action' => 'show',
            'id' => '70',
        ]));
        $event->getRouteMatch()->setMatchedRouteName('site/resource-id');

        $response = (new ForeignResourceRedirect())($event);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame(301, $response->getStatusCode());
        $this->assertSame('https://example.test/s/icdl/item/70', $response->getHeaders()->get('Location')->getFieldValue());
    }

    public function testPerSiteSitemapAndRobotsListing(): void
    {
        $amira = new FixedSite(1, 'amira', 'AMIRA', true);
        $icdl = new FixedSite(3, 'icdl', 'ICDL', true);

        $api = $this->createStub(Manager::class);
        $api->method('read')->willReturn(new ApiResponse($amira));
        $api->method('search')->willReturn(new ApiResponse([$amira, $icdl]));

        $this->services->setAllowOverride(true);
        $this->services->setService('Omeka\ApiManager', $api);
        $this->services->setService(DefaultSite::class, new DefaultSite($api, $this->settings));
        $this->siteSettings->set(SiteScope::SETTING_SITEMAP_INCLUDE, '1', 3);
        $this->services->setService(SiteScope::class, new SiteScope(
            $this->services->get(SettingsGate::class),
            $this->services->get(DefaultSite::class),
            $this->siteSettings,
            $api
        ));
        $this->settings->set('default_site', 1);
        $this->settings->set('dre_seo_sitemap_enabled', '1');
        $this->settings->set('dre_seo_sitemap_ttl', '0');

        $router = TreeRouteStack::factory(['routes' => [
            'site' => [
                'type' => \Laminas\Router\Http\Segment::class,
                'options' => ['route' => '/s/:site-slug'],
            ],
        ]]);
        $this->assertInstanceOf(TreeRouteStack::class, $router);
        $router->setRequestUri(new HttpUri('https://example.test/'));

        $dispatch = function (string $action, array $params = []) use ($router): Response {
            $event = new MvcEvent();
            $event->setRouter($router);
            $event->setRouteMatch(new RouteMatch(['controller' => SitemapController::class, 'action' => $action] + $params));
            $controller = (new SitemapControllerFactory())($this->services, SitemapController::class);
            $plugins = new PluginManager($this->services);
            $plugins->setService('url', new UrlPlugin());
            $controller->setPluginManager($plugins);
            $controller->setEvent($event);
            $res = $controller->dispatch(new Request(), new Response());
            $this->assertInstanceOf(Response::class, $res);
            return $res;
        };

        $robots = $dispatch('robots');
        $this->assertSame(200, $robots->getStatusCode());
        $this->assertStringContainsString('Sitemap: https://example.test/sitemap.xml', $robots->getContent());
        $this->assertStringContainsString('Sitemap: https://example.test/s/icdl/sitemap.xml', $robots->getContent());

        $icdlIndex = $dispatch('index', ['site-slug' => 'icdl']);
        $this->assertSame(200, $icdlIndex->getStatusCode());
        $this->assertStringContainsString('https://example.test/s/icdl/sitemap-pages.xml', $icdlIndex->getContent());

        // Switching ICDL to noindex turns its per-site sitemap into 404.
        $this->siteSettings->set(SiteScope::SETTING_NOINDEX, '1', 3);
        $this->assertSame(404, $dispatch('index', ['site-slug' => 'icdl'])->getStatusCode());
    }

    public function testItemSetOutsideAmiraDoesNotPingAmira(): void
    {
        $amiraSet = $this->createStub(ItemSetRepresentation::class);
        $amiraSet->method('id')->willReturn(10);
        $icdlSet = $this->createStub(ItemSetRepresentation::class);
        $icdlSet->method('id')->willReturn(51693);
        $icdlSet->method('siteUrl')->willReturnCallback(
            static fn (string $slug): string => 'https://example.test/s/' . $slug . '/item-set/51693'
        );

        $amira = $this->siteWithSets(1, 'amira', [$amiraSet]);
        $icdl = $this->siteWithSets(3, 'icdl', [$icdlSet]);

        $api = $this->createStub(Manager::class);
        $api->method('read')->willReturn(new ApiResponse($amira));
        $api->method('search')->willReturn(new ApiResponse([$amira, $icdl]));

        $outbox = new InMemoryPingOutbox();
        $this->settings->set('default_site', 1);
        $this->settings->set('dre_seo_ping_enabled', '1');
        $this->settings->set('dre_seo_indexnow_key', 'a1b2c3d4e5f60718');
        $this->settings->set('dre_seo_sitemap_enabled', '0');

        $this->services->setAllowOverride(true);
        $this->services->setService('Omeka\ApiManager', $api);
        $this->services->setService(DefaultSite::class, new DefaultSite($api, $this->settings));
        $this->services->setService(SiteScope::class, new SiteScope(
            $this->services->get(SettingsGate::class),
            $this->services->get(DefaultSite::class),
            $this->siteSettings,
            $api
        ));
        $this->services->setService(PingQueue::class, new PingQueue(
            $this->services->get(SettingsGate::class),
            $this->createStub(Dispatcher::class),
            $outbox,
            $this->services->get('Omeka\Logger')
        ));

        $adapter = $this->createStub(ItemSetAdapter::class);
        $adapter->method('getRepresentation')->willReturn($icdlSet);
        $entity = new ItemSet();
        $entity->setIsPublic(true);

        $changes = new ContentChanges($this->services);
        $changes->handleContentChange(new Event('api.create.post', $adapter, [
            'request' => new ApiRequest(ApiRequest::CREATE, 'item_sets'),
            'response' => new ApiResponse($entity),
        ]));

        // ICDL is not opted into sitemaps yet -> nothing pinged on AMIRA.
        $this->assertSame([], $outbox->pushed, 'an ICDL-only item set must never ping AMIRA');

        // Opting ICDL in pings only /s/icdl/item-set/51693.
        $this->siteSettings->set(SiteScope::SETTING_SITEMAP_INCLUDE, '1', 3);
        $changes->handleContentChange(new Event('api.create.post', $adapter, [
            'request' => new ApiRequest(ApiRequest::CREATE, 'item_sets'),
            'response' => new ApiResponse($entity),
        ]));
        $this->assertSame(['https://example.test/s/icdl/item-set/51693'], $outbox->pushed);
    }

    /** @param list<ItemSetRepresentation> $sets */
    private function siteWithSets(int $id, string $slug, array $sets): \Omeka\Api\Representation\SiteRepresentation
    {
        $wrappers = array_map(
            static fn (ItemSetRepresentation $set): object => new class ($set) {
                public function __construct(private readonly ItemSetRepresentation $set)
                {
                }

                public function itemSet(): ItemSetRepresentation
                {
                    return $this->set;
                }
            },
            $sets
        );
        $site = $this->createStub(\Omeka\Api\Representation\SiteRepresentation::class);
        $site->method('id')->willReturn($id);
        $site->method('slug')->willReturn($slug);
        $site->method('title')->willReturn(strtoupper($slug));
        $site->method('isPublic')->willReturn(true);
        $site->method('siteItemSets')->willReturn($wrappers);
        return $site;
    }
}
