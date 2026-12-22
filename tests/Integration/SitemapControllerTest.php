<?php
declare(strict_types=1);

namespace DRESeo\Test\Integration;

use DRESeo\Controller\SitemapController;
use DRESeo\Service\Controller\SitemapControllerFactory;
use DRESeo\Service\DefaultSite;
use DRESeo\Test\Integration\Double\FixedSite;
use Laminas\Http\Request;
use Laminas\Http\Response;
use Laminas\Mvc\Controller\PluginManager;
use Laminas\Mvc\MvcEvent;
use Laminas\Router\RouteMatch;
use Laminas\View\Helper\ServerUrl;
use Omeka\Api\Manager;
use Omeka\Api\Response as ApiResponse;

/**
 * The sitemap endpoints dispatched through Laminas' real controller stack,
 * over the fixture database: the headers a crawler gets, and what it gets
 * when the sitemap cannot be built.
 */
final class SitemapControllerTest extends OmekaTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The default site is site 1, slug `amira`.
        $api = $this->createStub(Manager::class);
        $api->method('read')->willReturn(new ApiResponse(new FixedSite()));
        $this->services->setAllowOverride(true);
        $this->services->setService(DefaultSite::class, new DefaultSite($api, $this->settings));
        $this->settings->set('default_site', 1);
        $this->settings->set('dre_seo_sitemap_ttl', '3600');
    }

    /** @param array<string,string> $params route parameters beyond the controller and action */
    private function dispatch(string $action, array $params = []): Response
    {
        $event = new MvcEvent();
        $event->setRouteMatch(new RouteMatch(['controller' => SitemapController::class, 'action' => $action] + $params));

        $controller = (new SitemapControllerFactory())($this->services, SitemapController::class);
        $controller->setPluginManager(new PluginManager($this->services));
        $controller->setEvent($event);
        $response = $controller->dispatch(new Request(), new Response());
        $this->assertInstanceOf(Response::class, $response);
        return $response;
    }

    public function testASitemapCarriesTheTimeItWasGeneratedEvenFromTheCache(): void
    {
        $built = $this->dispatch('index');
        $this->assertSame(200, $built->getStatusCode());
        $this->assertStringContainsString('<sitemapindex', $built->getContent());
        $this->assertSame('application/xml; charset=utf-8', $built->getHeaders()->get('Content-Type')->getFieldValue());
        $this->assertSame('noindex', $built->getHeaders()->get('X-Robots-Tag')->getFieldValue());

        // Served from the cache an hour's half later, it is still the
        // document generated then, not one generated now.
        $files = glob($this->config['file_store']['local']['base_path'] . '/dre-seo-cache/*.xml') ?: [];
        $this->assertCount(1, $files);
        $generated = time() - 1800;
        touch($files[0], $generated);

        $served = $this->dispatch('index');
        $this->assertSame($built->getContent(), $served->getContent());
        $this->assertSame(
            gmdate('D, d M Y H:i:s', $generated) . ' GMT',
            $served->getHeaders()->get('Last-Modified')->getFieldValue()
        );
    }

    /**
     * The database fails and nothing usable is cached: a 503 asking the
     * crawler to come back, never a sitemap that lists nothing.
     */
    public function testASitemapThatCannotBeBuiltIsAnsweredWithA503(): void
    {
        $this->connection->executeStatement('DROP TABLE site_page');

        $response = $this->dispatch('pages');

        $this->assertSame(503, $response->getStatusCode());
        // Laminas reads the header back as a number of seconds.
        $this->assertSame('300', (string) $response->getHeaders()->get('Retry-After')->getFieldValue());
        $this->assertStringNotContainsString('<urlset', $response->getContent());
        $this->assertSame([], glob($this->config['file_store']['local']['base_path'] . '/dre-seo-cache/*.xml') ?: []);
        $messages = array_column($this->logWriter->events, 'message');
        $this->assertContains('DRESeo: failed to fetch public site pages for sitemap generation.', $messages);
        $this->assertContains('DRESeo: the sitemap is unavailable; answered 503.', $messages);
    }

    /**
     * A database that cannot say which site the sitemap is for: a 503 too,
     * never a 404, which a crawler reads as the sitemap gone. robots.txt is
     * still served (a 5xx there stops crawling), without its Sitemap line.
     */
    public function testASiteThatCannotBeLookedUpIsA503AndRobotsTxtStillAnswers(): void
    {
        $api = $this->createStub(Manager::class);
        $api->method('read')->willThrowException(new \RuntimeException('database down'));
        $api->method('search')->willThrowException(new \RuntimeException('database down'));
        $this->services->setService(DefaultSite::class, new DefaultSite($api, $this->settings));

        $response = $this->dispatch('index');
        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame('300', (string) $response->getHeaders()->get('Retry-After')->getFieldValue());

        $robots = $this->dispatch('robots');
        $this->assertSame(200, $robots->getStatusCode());
        $this->assertStringNotContainsString('Sitemap:', $robots->getContent());
    }

    /**
     * The same for a site's own sitemap, `/s/{slug}/sitemap.xml`: only a slug
     * the database says no site has is a 404.
     */
    public function testASiteNamedByItsSlugThatCannotBeLookedUpIsA503(): void
    {
        $api = $this->createMock(Manager::class);
        $api->expects($this->exactly(2))->method('search')->willReturnOnConsecutiveCalls(
            $this->throwException(new \RuntimeException('database down')),
            new ApiResponse([new FixedSite()]),
        );
        $this->services->setService('Omeka\ApiManager', $api);

        $this->assertSame(503, $this->dispatch('index', ['site-slug' => 'icdl'])->getStatusCode());
        // The failure is not remembered: the next lookup asks again.
        $this->assertSame(404, $this->dispatch('index', ['site-slug' => 'icdl'])->getStatusCode());
    }

    public function testAnItemsChunkPastTheLastIsNotFound(): void
    {
        $this->assertSame(200, $this->dispatch('items', ['chunk' => '1'])->getStatusCode());
        $this->assertSame(404, $this->dispatch('items', ['chunk' => '9'])->getStatusCode());
    }

    /** The fixed exclusions, AMIRA's crawl rules for query variants, the sitemap. */
    public function testRobotsTxtCarriesTheCrawlRulesAndTheSitemap(): void
    {
        $response = $this->dispatch('robots');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(
            "User-agent: *\n"
            . "Allow: /s/*/item?page=\nAllow: /s/*/item-set?page=\nAllow: /s/*/item-set/*?page=\n"
            . "Disallow: /admin/\nDisallow: /login\nDisallow: /logout\nDisallow: /maintenance\n"
            . "Disallow: /s/*/dre-search?\nDisallow: /s/*/item?\nDisallow: /s/*/item-set?\nDisallow: /s/*/item-set/*?\n"
            . "\nSitemap: https://example.test/sitemap.xml\n",
            $response->getContent()
        );
        $this->assertSame('text/plain; charset=utf-8', $response->getHeaders()->get('Content-Type')->getFieldValue());
        $this->assertFalse($response->getHeaders()->has('X-Robots-Tag'), 'a directive file, not a document');
    }

    /**
     * Omeka 4.3.0's Server URL setting names the public host behind a proxy:
     * robots.txt, the sitemap and llms.txt follow it, like every page does,
     * and not the host the request came in on.
     */
    public function testTheServerUrlSettingWinsOverTheRequestsHost(): void
    {
        $this->settings->set('server_url', 'https://public.example.test');
        $factory = 'Omeka\\Service\\ViewHelper\\ServerUrlFactory';
        if (!class_exists($factory)) {
            $this->markTestSkipped('Omeka S has the Server URL setting from 4.3.0 on.');
        }
        $server = $_SERVER;
        $_SERVER['HTTP_HOST'] = '10.0.0.5';
        try {
            $helper = (new $factory())($this->services, ServerUrl::class);
            $this->assertInstanceOf(ServerUrl::class, $helper);
            $this->useServerUrl($helper);

            foreach (['robots', 'index', 'pages', 'llms'] as $action) {
                $body = $this->dispatch($action)->getContent();
                $this->assertStringContainsString('https://public.example.test/', $body, $action);
                $this->assertStringNotContainsString('10.0.0.5', $body, $action);
            }
        } finally {
            $_SERVER = $server;
        }
    }

    /** The staging switch closes the whole site, as before, and names no sitemap. */
    public function testAStagingSiteIsDisallowedWhole(): void
    {
        $this->settings->set('dre_seo_noindex_site', '1');

        $this->assertSame("User-agent: *\nDisallow: /\n", $this->dispatch('robots')->getContent());
    }

    /** AMIRA's llms.txt, resolved against the host and the default site, cacheable and kept out of the index. */
    public function testLlmsTxtPointsAgentsAtTheMachineEntryPoints(): void
    {
        $response = $this->dispatch('llms');

        $this->assertSame(200, $response->getStatusCode());
        $body = $response->getContent();
        $this->assertStringStartsWith("# AMIRA", $body);
        $this->assertStringContainsString('- [AMIRA MCP server](https://example.test/mcp): ', $body);
        $this->assertStringContainsString('(https://example.test/s/amira/page/people)', $body);
        $headers = $response->getHeaders();
        $this->assertSame('text/plain; charset=utf-8', $headers->get('Content-Type')->getFieldValue());
        $this->assertSame('noindex', $headers->get('X-Robots-Tag')->getFieldValue());
        $this->assertTrue($headers->has('ETag'));
    }

    /** A staging site sends no agent anywhere. */
    public function testLlmsTxtIsNotServedOnAStagingSite(): void
    {
        $this->settings->set('dre_seo_noindex_site', '1');

        $this->assertSame(404, $this->dispatch('llms')->getStatusCode());
    }

    /** A staging site proves no IndexNow ownership: its key file is not served. */
    public function testTheIndexNowKeyIsServedOnlyOutsideStaging(): void
    {
        $this->settings->set('dre_seo_indexnow_key', 'a1b2c3d4e5f60718');

        $served = $this->dispatch('indexNowKey', ['key' => 'a1b2c3d4e5f60718']);
        $this->assertSame(200, $served->getStatusCode());
        $this->assertSame("a1b2c3d4e5f60718\n", $served->getContent());

        $this->settings->set('dre_seo_noindex_site', '1');
        $this->assertSame(404, $this->dispatch('indexNowKey', ['key' => 'a1b2c3d4e5f60718'])->getStatusCode());
    }
}
