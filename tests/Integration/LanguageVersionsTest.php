<?php
declare(strict_types=1);

namespace DRESeo\Test\Integration;

use DRESeo\Controller\CitationController;
use DRESeo\Controller\SitemapController;
use DRESeo\Listener\ForeignResourceRedirect;
use DRESeo\Service\CitationExport;
use DRESeo\Service\Controller\CitationControllerFactory;
use DRESeo\Service\Controller\SitemapControllerFactory;
use DRESeo\Service\DefaultSite;
use DRESeo\Service\ResourceSummary;
use DRESeo\Service\SiteLanguages;
use DRESeo\Service\SiteScope;
use DRESeo\Service\ViewHelper\CitationFactory;
use DRESeo\Test\Integration\Double\CallbackHelper;
use DRESeo\Test\Integration\Double\CurrentSiteHelper;
use DRESeo\Test\Integration\Double\FixedItem;
use DRESeo\Test\Integration\Double\FixedSite;
use DRESeo\View\Helper\Citation;
use Laminas\EventManager\Event;
use Laminas\EventManager\EventManager;
use Laminas\Http\Request;
use Laminas\Http\Response;
use Laminas\I18n\Translator\Translator;
use Laminas\Mvc\Application;
use Laminas\Mvc\Controller\PluginManager;
use Laminas\Mvc\MvcEvent;
use Laminas\Router\Http\TreeRouteStack;
use Laminas\Router\RouteMatch;
use Laminas\Stdlib\Parameters;
use Laminas\Uri\Http as HttpUri;
use Laminas\View\Helper\Doctype;
use Laminas\View\Helper\Url;
use Laminas\View\HelperPluginManager;
use Laminas\View\Renderer\PhpRenderer;
use Omeka\Api\Adapter\SitePageAdapter;
use Omeka\Api\Manager;
use Omeka\Api\Representation\SitePageRepresentation;
use Omeka\Api\Representation\ValueRepresentation;
use Omeka\Api\Request as ApiRequest;
use Omeka\Api\Response as ApiResponse;
use Omeka\Entity\SitePage;

/**
 * AMIRA in two languages, through the real framework: an English site and its
 * French version, grouped as the Internationalisation module groups them, over
 * the fixture database, which also holds that module's page relations.
 */
final class LanguageVersionsTest extends OmekaTestCase
{
    /** @var array<string,mixed> */
    private array $server;
    private FixedSite $english;
    private FixedSite $french;
    private FixedItem $item;

    protected function setUp(): void
    {
        parent::setUp();
        $this->server = $_SERVER;
        $_SERVER['HTTPS'] = 'on';
        $_SERVER['HTTP_HOST'] = 'example.test';
        $_SERVER['SERVER_PORT'] = '443';
        $_SERVER['REQUEST_URI'] = '/s/amira/item/1';
        $_SERVER['QUERY_STRING'] = '';

        $this->english = new FixedSite(1, 'amira', 'AMIRA');
        $this->french = new FixedSite(2, 'atlas', 'AMIRA en français');
        $this->item = new FixedItem(1, 'A shared record', true, null, [1 => $this->english, 2 => $this->french]);
        foreach (
            [
                'INSERT INTO item_site VALUES (1, 2)',
                "INSERT INTO site_page VALUES (12, 1, 'about', 1, NULL), (20, 2, 'accueil', 1, NULL), (21, 2, 'about', 0, NULL)",
                'CREATE TABLE site_page_relation (page_id INTEGER, related_page_id INTEGER)',
                'INSERT INTO site_page_relation VALUES (10, 20)',
            ] as $sql
        ) {
            $this->connection->executeStatement($sql);
        }
        $this->settings->set('default_site', 1);
        $this->settings->set('dre_seo_sitemap_ttl', '0');
        $this->settings->set(SiteLanguages::GROUPS_SETTING, ['amira' => ['amira', 'atlas'], 'atlas' => ['amira', 'atlas']]);
        $this->siteSettings->set('locale', 'en', 1);
        $this->siteSettings->set('locale', 'fr', 2);
        $this->siteSettings->set(SiteScope::SETTING_SITEMAP_INCLUDE, '1', 2);

        $api = $this->createStub(Manager::class);
        $api->method('read')->willReturnCallback(
            fn (string $resource): ApiResponse => new ApiResponse($resource === 'sites' ? $this->english : $this->item)
        );
        $api->method('search')->willReturn(new ApiResponse([$this->english, $this->french]));
        $this->services->setAllowOverride(true);
        $this->services->setService('Omeka\ApiManager', $api);
        $this->services->setService(DefaultSite::class, new DefaultSite($api, $this->settings));
        $this->activateInternationalisation();
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        parent::tearDown();
    }

    /** The helper by which the module is recognised. */
    private function activateInternationalisation(): void
    {
        $helpers = $this->services->get('ViewHelperManager');
        $this->assertInstanceOf(HelperPluginManager::class, $helpers);
        $helpers->setService('languageList', new CallbackHelper(static fn (): array => []));
    }

    /** The record page's head as it is before the layout is rendered. */
    private function recordPage(FixedSite $site): PhpRenderer
    {
        $_SERVER['REQUEST_URI'] = '/s/' . $site->slug() . '/item/1';
        $view = new PhpRenderer();
        $view->doctype(Doctype::HTML5);
        $helpers = $view->getHelperPluginManager();
        $helpers->setService('currentSite', new CurrentSiteHelper($site));
        $helpers->setService('lang', new CallbackHelper(static fn (): string => $site->id() === 2 ? 'fr' : 'en'));
        $router = TreeRouteStack::factory(['routes' => [
            'site' => ['type' => 'segment', 'options' => ['route' => '/s/:site-slug']],
            CitationExport::ROUTE => $this->config['router']['routes'][CitationExport::ROUTE],
        ]]);
        $this->assertInstanceOf(TreeRouteStack::class, $router);
        $router->setRequestUri(new HttpUri('https://example.test/'));
        $url = $helpers->get('url');
        $this->assertInstanceOf(Url::class, $url);
        $url->setRouter($router);
        $view->vars()->offsetSet('item', $this->item);
        $view->vars()->offsetSet('resource', $this->item);

        (new EventManager($this->sharedEvents, ['Omeka\\Controller\\Site\\Item']))
            ->triggerEvent(new Event('view.show.after', $view, ['view' => $view]));
        return $view;
    }

    /** @return array<string,string> hreflang => href */
    private static function hreflang(PhpRenderer $view): array
    {
        $found = [];
        foreach ($view->headLink()->getContainer() as $link) {
            if (($link->rel ?? null) === 'alternate' && isset($link->hreflang)) {
                $found[$link->hreflang] = $link->href;
            }
        }
        return $found;
    }

    /**
     * Internationalisation adds its own links on `view.layout` unless the head
     * has some, so the record's have to be there when its listener has run.
     */
    public function testARecordsAlternatesAreWrittenBeforeTheLayout(): void
    {
        $links = [
            'en' => 'https://example.test/s/amira/item/1',
            'fr' => 'https://example.test/s/atlas/item/1',
            'x-default' => 'https://example.test/s/amira/item/1',
        ];
        $english = $this->recordPage($this->english);

        $this->assertSame($links, self::hreflang($english));
        $this->assertStringContainsString('hreflang="fr"', html_entity_decode((string) $english->headLink()));
        $meta = html_entity_decode((string) $english->headMeta(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $this->assertStringContainsString('property="og:locale:alternate" content="fr_FR"', $meta);
    }

    public function testAFrenchRecordPageLinksItsDownloadsInFrench(): void
    {
        $links = static fn (PhpRenderer $view): string => html_entity_decode((string) $view->headLink(), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        $this->assertStringContainsString('https://example.test/cite/1/bibtex?lang=fr', $links($this->recordPage($this->french)));
    }

    public function testAnEnglishRecordPageLinksItsDownloadsAsBefore(): void
    {
        $links = html_entity_decode((string) $this->recordPage($this->english)->headLink(), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        $this->assertStringContainsString('https://example.test/cite/1/bibtex', $links);
        $this->assertStringNotContainsString('?lang=', $links);
    }

    public function testWithoutInternationalisationNothingIsAdded(): void
    {
        // Its groups stay in the settings when it is deactivated.
        $this->requestOn('example.test');

        $this->assertSame([], self::hreflang($this->recordPage($this->english)));
        $this->assertStringNotContainsString('xhtml', $this->sitemap('items', $this->english));
    }

    private function sitemap(string $action, FixedSite $site): string
    {
        $event = new MvcEvent();
        $event->setRouteMatch(new RouteMatch([
            'controller' => SitemapController::class,
            'action' => $action,
            'chunk' => '1',
            'site-slug' => $site->slug(),
        ]));
        $controller = (new SitemapControllerFactory())($this->services, SitemapController::class);
        $controller->setPluginManager(new PluginManager($this->services));
        $controller->setEvent($event);
        $response = $controller->dispatch(new Request(), new Response());
        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame(200, $response->getStatusCode());
        return $response->getContent();
    }

    public function testTheSitemapsOfBothSitesNameTheSamePairs(): void
    {
        $record = '<xhtml:link rel="alternate" hreflang="en" href="https://example.test/s/amira/item/1"/>'
            . '<xhtml:link rel="alternate" hreflang="fr" href="https://example.test/s/atlas/item/1"/>'
            . '<xhtml:link rel="alternate" hreflang="x-default" href="https://example.test/s/amira/item/1"/>';
        $page = '<xhtml:link rel="alternate" hreflang="en" href="https://example.test/s/amira/page/home"/>'
            . '<xhtml:link rel="alternate" hreflang="fr" href="https://example.test/s/atlas/page/accueil"/>'
            . '<xhtml:link rel="alternate" hreflang="x-default" href="https://example.test/s/amira/page/home"/>';
        foreach ([$this->english, $this->french] as $site) {
            $items = $this->sitemap('items', $site);
            $this->assertStringContainsString($record, $items);
            $this->assertSame(3, substr_count($items, '<xhtml:link'), 'item 2 is on the English site only');
            $pages = $this->sitemap('pages', $site);
            $this->assertStringContainsString($page, $pages);
            $this->assertSame(3, substr_count($pages, '<xhtml:link'), 'the French "about" is private');
        }
    }

    public function testPagesPairByTheirSlugWhenTheRelationsCannotBeRead(): void
    {
        $this->connection->executeStatement('DROP TABLE site_page_relation');
        $this->connection->executeStatement('UPDATE site_page SET is_public = 1 WHERE id = 21');

        $pages = $this->sitemap('pages', $this->english);

        $this->assertStringContainsString('hreflang="fr" href="https://example.test/s/atlas/page/about"', $pages);
        $this->assertStringNotContainsString('accueil', $pages);
    }

    /** @param array<string,string> $query */
    private function download(string $format, array $query = []): string
    {
        $event = new MvcEvent();
        $event->setRouteMatch(new RouteMatch(['controller' => CitationController::class, 'action' => 'index', 'id' => '1', 'format' => $format]));
        $request = new Request();
        $request->setQuery(new Parameters($query));
        $controller = (new CitationControllerFactory())($this->services, CitationController::class);
        $controller->setPluginManager(new PluginManager($this->services));
        $controller->setEvent($event);
        $response = $controller->dispatch($request, new Response());
        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame(200, $response->getStatusCode());
        return $response->getContent();
    }

    public function testADownloadIsInTheLanguageOfThePageItCameFrom(): void
    {
        $english = json_decode($this->download('csljson'), true)[0];
        $french = json_decode($this->download('csljson', ['lang' => 'fr']), true)[0];

        $this->assertSame('https://example.test/s/amira/item/1', $english['URL']);
        $this->assertSame('https://example.test/s/atlas/item/1', $french['URL'], 'without a Linked Data URI, the French page');
        $this->assertSame($english['title'], $french['title'], 'the record is not translated');
        $this->assertNotSame($this->download('txt'), $this->download('txt', ['lang' => 'fr']));
        $this->assertSame($this->download('txt'), $this->download('txt', ['lang' => 'de']), 'an unknown language is English');
    }

    public function testAPageChangeMarksTheSitemapOfEveryLanguage(): void
    {
        $page = $this->createStub(SitePageRepresentation::class);
        $page->method('id')->willReturn(10);
        $page->method('site')->willReturn($this->english);
        $adapter = $this->createStub(SitePageAdapter::class);
        $adapter->method('getRepresentation')->willReturn($page);

        (new EventManager($this->sharedEvents, ['Omeka\\Api\\Adapter\\SitePageAdapter']))->triggerEvent(new Event(
            'api.update.post',
            $adapter,
            ['request' => new ApiRequest(ApiRequest::UPDATE, 'site_pages'), 'response' => new ApiResponse(new SitePage())]
        ));

        $cache = $this->config['file_store']['local']['base_path'] . '/dre-seo-cache';
        $this->assertFileExists($cache . '/changed-1');
        $this->assertFileExists($cache . '/changed-2', 'the French sitemap names the page as a translation');
    }

    /**
     * Omeka merges every catalogue into one text domain, and Laminas throws
     * when two of them count plural forms differently.
     */
    public function testTheFrenchCatalogueLoadsBesideOmekasOwn(): void
    {
        $translator = $this->translator();

        $this->assertSame('Notice de personne', $translator->translate('Person record', 'default', 'fr'));
        $this->assertSame('Enregistrer', $translator->translate('Save', 'default', 'fr'));
        $this->assertSame('Person record', $translator->translate('Person record', 'default', 'en_US'));
    }

    /** Core's catalogue and the module's, as Omeka loads them. */
    private function translator(): Translator
    {
        $core = OMEKA_PATH . '/application/language';
        $this->assertFileExists($core . '/fr.mo');
        $translator = new Translator();
        $translator->addTranslationFilePattern('gettext', $core, '%s.mo');
        foreach ($this->config['translator']['translation_file_patterns'] as $pattern) {
            $translator->addTranslationFilePattern($pattern['type'], $pattern['base_dir'], $pattern['pattern']);
        }
        return $translator;
    }

    public function testTheCitationLabelsAndTheGeneratedDescriptionAreInFrench(): void
    {
        $translator = $this->translator()->setLocale('fr');
        $this->services->setService('MvcTranslator', $translator);
        $value = $this->createStub(ValueRepresentation::class);
        $value->method('isPublic')->willReturn(true);
        $value->method('__toString')->willReturn('Madore, A curated citation.');
        $item = new FixedItem(1, 'A record', true, null, [2 => $this->french], ['dcterms:bibliographicCitation' => [$value]]);

        $view = $this->recordPage($this->french);
        $view->getHelperPluginManager()->setService('translate', new CallbackHelper(
            static fn (string $text): string => $translator->translate($text)
        ));
        $helper = (new CitationFactory())($this->services, Citation::class);
        $helper->setView($view);
        $citation = $helper($item);

        $this->assertIsArray($citation);
        $this->assertSame('Selon la notice', $citation['styles'][Citation::CURATED_STYLE]['label']);
        $this->assertSame('Texte brut', $citation['downloads']['txt']['label']);
        $this->assertStringEndsWith('?lang=fr', $citation['downloads']['txt']['url']);
        $this->assertSame(
            'A record — notice dans AMIRA.',
            $this->services->get(ResourceSummary::class)->describe($item, 'AMIRA')
        );
    }

    /** The record is on two public sites, which are one site in two languages. */
    public function testARecordAskedForUnderAnUnrelatedSiteRedirectsToItsEnglishPage(): void
    {
        $app = $this->createStub(Application::class);
        $app->method('getServiceManager')->willReturn($this->services);
        $event = new MvcEvent();
        $event->setApplication($app);
        $event->setRequest(new Request());
        $event->setResponse(new Response());
        $event->getViewModel()->setVariable('site', new FixedSite(3, 'icdl', 'ICDL'));
        $match = new RouteMatch(['controller' => 'Omeka\Controller\Site\Item', 'action' => 'show', 'id' => '1']);
        $match->setMatchedRouteName('site/resource-id');
        $event->setRouteMatch($match);

        $response = (new ForeignResourceRedirect())($event);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame(301, $response->getStatusCode());
        $this->assertSame('https://example.test/s/amira/item/1', $response->getHeaders()->get('Location')->getFieldValue());
    }
}
