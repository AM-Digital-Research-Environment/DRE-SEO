<?php
declare(strict_types=1);

namespace DRESeo\Test\Integration;

use DRESeo\Controller\Admin\SeoController;
use DRESeo\Controller\CitationController;
use DRESeo\Controller\SitemapController;
use DRESeo\Service\Controller\CitationControllerFactory;
use DRESeo\Service\Controller\SeoControllerFactory;
use DRESeo\Service\Controller\SitemapControllerFactory;
use DRESeo\Service\IndexNowKey;
use DRESeo\View\Helper\Breadcrumb;
use DRESeo\View\Helper\Citation;
use Laminas\Http\Request;
use Laminas\Router\Http\TreeRouteStack;
use Laminas\View\HelperPluginManager;
use Omeka\Module as OmekaModule;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The module's wiring against the real framework: every factory it registers
 * builds through a Laminas service manager, the theme's view helpers resolve
 * through the module's own config, and the listeners attach where Omeka
 * triggers the events.
 */
final class WiringTest extends OmekaTestCase
{
    /** The Omeka S releases the module supports; CI's matrix runs each. */
    private const OMEKA_VERSIONS = ['4.2.1', '4.3.0'];

    public function testTheSuiteRunsAgainstASupportedOmekaRelease(): void
    {
        $this->assertContains(OmekaModule::VERSION, self::OMEKA_VERSIONS);

        // CI names the release it downloaded, so a matrix job cannot test
        // another one than its title says.
        $expected = (string) getenv('OMEKA_VERSION');
        if ($expected !== '') {
            $this->assertSame($expected, OmekaModule::VERSION);
        }
    }

    public function testEveryRegisteredServiceBuilds(): void
    {
        $registered = $this->config['service_manager'];
        $services = array_keys($registered['factories'] + $registered['invokables']);
        $this->assertNotEmpty($services);
        foreach ($services as $type) {
            $this->assertInstanceOf($type, $this->services->get($type), sprintf('Factory failed for %s.', $type));
        }
    }

    public function testEveryControllerFactoryBuildsItsController(): void
    {
        $this->assertInstanceOf(
            SitemapController::class,
            (new SitemapControllerFactory())($this->services, SitemapController::class),
            'Sitemap controller factory failed.'
        );
        $this->assertInstanceOf(
            SeoController::class,
            (new SeoControllerFactory())($this->services, SeoController::class),
            'Admin controller factory failed.'
        );
        $this->assertInstanceOf(
            CitationController::class,
            (new CitationControllerFactory())($this->services, CitationController::class),
            'Citation controller factory failed.'
        );
    }

    public function testTheThemeViewHelpersResolveThroughTheModuleConfig(): void
    {
        // The theme calls both; without the registration the rail silently
        // falls back to its baseline.
        $viewHelpers = new HelperPluginManager($this->services, $this->config['view_helpers']);

        $this->assertInstanceOf(
            Citation::class,
            $viewHelpers->get('dreCitation'),
            'The dreCitation view helper did not resolve through the module config.'
        );
        $this->assertInstanceOf(
            Breadcrumb::class,
            $viewHelpers->get('dreBreadcrumb'),
            'The dreBreadcrumb view helper did not resolve through the module config.'
        );
    }

    public function testTheListenersAttachWhereOmekaTriggersTheEvents(): void
    {
        foreach (['Omeka\\Controller\\Site\\Item', 'Omeka\\Controller\\Site\\Media'] as $controller) {
            $this->assertCount(
                1,
                $this->sharedEvents->getListeners([$controller], 'view.show.after'),
                'Resource show listener was not attached to ' . $controller . '.'
            );
        }
        // Omeka renders neither an item-set show page nor a site index
        // page, so nothing listens there.
        $this->assertCount(0, $this->sharedEvents->getListeners(['Omeka\\Controller\\Site\\ItemSet'], 'view.show.after'));
        $this->assertCount(0, $this->sharedEvents->getListeners(['Omeka\\Controller\\Site\\Index'], 'view.show.after'));
        $this->assertCount(
            1,
            $this->sharedEvents->getListeners(['Omeka\\Api\\Adapter\\ItemAdapter'], 'api.create.post'),
            'API content-change listener was not attached.'
        );
        foreach (['Omeka\\Api\\Adapter\\ItemSetAdapter', 'Omeka\\Api\\Adapter\\SitePageAdapter'] as $adapterClass) {
            // The URL is noted before the delete and queued once it succeeded.
            foreach (['api.delete.pre', 'api.delete.post'] as $eventName) {
                $this->assertCount(
                    1,
                    $this->sharedEvents->getListeners([$adapterClass], $eventName),
                    sprintf('IndexNow %s listener was not attached to %s.', $eventName, $adapterClass)
                );
            }
        }
    }

    /** @return iterable<string, array{string, ?string, array<string, string>}> */
    public static function fileAddresses(): iterable
    {
        yield 'an IndexNow key file' => ['/0123456789abcdef.txt', 'dre-seo-indexnow', ['key' => '0123456789abcdef']];
        yield 'another text file' => ['/readme.txt', null, []];
        yield 'an address nothing answers' => ['/no-such-page', null, []];
        yield 'robots.txt' => ['/robots.txt', 'dre-seo-robots', []];
        yield 'the second sitemap of items' => ['/sitemap-items-2.xml', 'dre-seo-sitemap-items', ['chunk' => '2']];
        yield 'a sitemap without its number' => ['/sitemap-items-x.xml', null, []];
        yield 'a site\'s second sitemap of items' => ['/s/amira-fr/sitemap-items-2.xml', 'site/dre-seo-sitemap-items', ['chunk' => '2']];
    }

    /**
     * The routes with a file extension, matched by the real router: a
     * parameter's name runs to the next delimiter, and a full stop is none.
     *
     * @param array<string, string> $params
     */
    #[DataProvider('fileAddresses')]
    public function testAFileRouteMatchesItsOwnFilesOnly(string $path, ?string $route, array $params): void
    {
        $core = require OMEKA_PATH . '/application/config/routes.config.php';
        $router = TreeRouteStack::factory([
            'routes' => array_replace_recursive($core['router']['routes'], $this->config['router']['routes']),
        ]);
        $this->assertInstanceOf(TreeRouteStack::class, $router);
        $router->setBaseUrl('');
        $request = new Request();
        $request->setUri('https://data.example.org' . $path);
        $match = $router->match($request);

        $this->assertSame($route, $match?->getMatchedRouteName());
        foreach ($params as $name => $value) {
            $this->assertSame($value, $match?->getParam($name));
        }
    }

    /** The route serves exactly the keys the form, the queue and the job accept. */
    public function testTheIndexNowRouteConstraintIsTheKeyDefinition(): void
    {
        $this->assertSame(
            IndexNowKey::PATTERN,
            $this->config['router']['routes']['dre-seo-indexnow']['options']['constraints']['key']
        );
    }
}
