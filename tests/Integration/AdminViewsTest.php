<?php
declare(strict_types=1);

namespace DRESeo\Test\Integration;

use DRESeo\Form\PageSeoForm;
use DRESeo\Service\TemplateCoverage;
use DRESeo\Test\Integration\Double\CallbackHelper;
use DRESeo\Test\Integration\Double\FixedPage;
use DRESeo\Test\Integration\Double\FixedSite;
use Laminas\Form\ConfigProvider as FormConfigProvider;
use Laminas\Form\Element\Csrf;
use Laminas\Form\FormElementManager;
use Laminas\View\Renderer\PhpRenderer;
use Laminas\View\Resolver\TemplateMapResolver;
use Omeka\Api\Manager;
use Omeka\Api\Representation\AssetRepresentation;
use Omeka\Api\Response;
use Omeka\Form\ConfirmForm;
use Omeka\Form\View\Helper\FormAsset;

/**
 * Admin → SEO's two screens, rendered through Laminas' real PhpRenderer and
 * form helpers: a typo in either template is a 500 for an administrator, and
 * nothing else renders them. Omeka's own helpers (assetUrl, pageTitle, url,
 * translate) are stood in for.
 */
final class AdminViewsTest extends OmekaTestCase
{
    private function renderer(): PhpRenderer
    {
        $view = new PhpRenderer();
        $view->setResolver(new TemplateMapResolver([
            'dashboard' => dirname(__DIR__, 2) . '/view/dre-seo/admin/seo/dashboard.phtml',
            'pages' => dirname(__DIR__, 2) . '/view/dre-seo/admin/seo/pages.phtml',
            // Omeka's own asset picker, which the share image uses.
            'common/asset-form' => OMEKA_PATH . '/application/view/common/asset-form.phtml',
        ]));
        $helpers = $view->getHelperPluginManager();
        $helpers->configure((new FormConfigProvider())->getViewHelperConfig());
        $helpers->setService('translate', new CallbackHelper(static fn (string $text): string => $text));
        $helpers->setService('assetUrl', new CallbackHelper(static fn (string $file, string $module): string => "/modules/{$module}/asset/{$file}"));
        $helpers->setService('url', new CallbackHelper(static fn (?string $route = null): string => '/' . str_replace('/', '-', (string) $route)));
        $helpers->setService('pageTitle', new CallbackHelper(
            static fn (string $title): string => '<h1>' . htmlspecialchars($title) . '</h1>'
        ));
        $helpers->setInvokableClass('formAsset', FormAsset::class);
        $helpers->setService('api', new CallbackHelper(fn (): Manager => $this->assets()));
        return $view;
    }

    /** An API that answers every read with one asset. */
    private function assets(): Manager
    {
        $asset = $this->createStub(AssetRepresentation::class);
        $asset->method('assetUrl')->willReturn('/files/asset/share.png');
        $asset->method('altText')->willReturn('A map');
        $asset->method('name')->willReturn('share.png');
        $api = $this->createStub(Manager::class);
        $api->method('read')->willReturn(new Response($asset));
        return $api;
    }

    private static function xpath(string $html): \DOMXPath
    {
        $document = new \DOMDocument();
        // HTML5 elements are unknown to libxml, which is all it would report.
        @$document->loadHTML('<?xml encoding="UTF-8">' . $html);
        return new \DOMXPath($document);
    }

    /** @return array<string,mixed> a site's row on the dashboard */
    private static function siteRow(bool $omekaJsonLd = false): array
    {
        return [
            'site' => new FixedSite(),
            'isDefault' => true,
            'isPublic' => true,
            'noindex' => false,
            'sitemapIncluded' => true,
            'siteUrl' => 'https://example.test/amira',
            'sitemapUrl' => 'https://example.test/sitemap.xml',
            'omekaJsonLdEnabled' => $omekaJsonLd,
            'counts' => ['items' => 1200, 'itemSets' => 30, 'pages' => 12],
        ];
    }

    /** The markup with Laminas' attribute escaping undone, to read attribute values. */
    private static function decoded(string $html): string
    {
        return html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** @param array<string,mixed> $overrides */
    private function dashboard(array $overrides = []): string
    {
        $confirmForm = new ConfirmForm();
        $confirmForm->init();
        $confirmForm->setButtonLabel('Regenerate');

        return $this->renderer()->render('dashboard', $overrides + [
            'site' => new FixedSite(),
            'gscConfigured' => false,
            'jsonLdEnabled' => true,
            'citationEnabled' => true,
            'sitemapEnabled' => true,
            'noindexSite' => false,
            'pingEnabled' => true,
            'indexNowKey' => '',
            'indexNowKeyValid' => true,
            'queueCounts' => ['pending' => 3, 'failed' => 1],
            'sitemapUrl' => 'https://example.test/sitemap.xml',
            'robotsUrl' => 'https://example.test/robots.txt',
            'counts' => ['items' => 1200, 'itemSets' => 30, 'pages' => 12],
            'unmappedTemplates' => [],
            'confirmForm' => $confirmForm,
        ]);
    }

    public function testTheDashboardRendersItsStatusSitemapAndRegenerateButton(): void
    {
        $html = $this->dashboard();

        $this->assertStringContainsString('<h1>SEO</h1>', $html);
        $this->assertStringContainsString('no key set', $html);
        $this->assertStringContainsString('3 pending; 1 failed', $html);
        $this->assertStringContainsString('<strong>1,200</strong> public items', $html);
        $this->assertStringContainsString('href="https://example.test/sitemap.xml"', self::decoded($html));
        $this->assertMatchesRegularExpression('~<input[^>]+type="submit"[^>]+value="Regenerate"~', $html);
        // Laminas escapes attribute values in full (`/` as `&#x2F;`).
        $this->assertStringContainsString('action="/admin-dre-seo-regenerate"', self::decoded($html));
        $this->assertStringContainsString('Every resource template in use has a schema.org type and a citation kind.', $html);
    }

    /** Omeka styles `ul.messages > li.warning`; in any other markup the warning is bare orange text. */
    public function testWarningsUseOmekasMessageMarkup(): void
    {
        $html = $this->dashboard([
            'noindexSite' => true,
            'unmappedTemplates' => [['id' => 98, 'label' => 'Patent', 'items' => 1, 'missing' => ['citation kind']]],
            'unmappedClasses' => [['term' => 'bibo:Patent', 'label' => 'Patent', 'items' => 1, 'missing' => ['citation kind']]],
        ]);

        $xpath = self::xpath($html);
        $this->assertCount(3, $xpath->query("//ul[contains(@class, 'messages')]/li[@class='warning']") ?: []);
        $this->assertCount(0, $xpath->query("//p[contains(@class, 'messages')]") ?: []);
    }

    /** Every sitemap answers 404 while indexing is discouraged, so none is linked. */
    public function testNoSitemapIsLinkedWhileIndexingIsDiscouraged(): void
    {
        $rows = ['siteRows' => [self::siteRow()]];
        $this->assertStringContainsString('sitemap.xml', self::decoded($this->dashboard($rows)));

        $html = self::decoded($this->dashboard($rows + ['noindexSite' => true]));
        $this->assertStringNotContainsString('sitemap.xml', $html);
        $this->assertStringContainsString('no sitemap is served while indexing is discouraged', $html);
    }

    /** A default site left out of the sitemaps has no sitemap to link; robots.txt is still there. */
    public function testADefaultSiteWithoutASitemapIsNotLinked(): void
    {
        $html = self::decoded($this->dashboard(['sitemapUrl' => '']));

        $this->assertStringNotContainsString('sitemap.xml', $html);
        $this->assertStringNotContainsString('public items', $html);
        $this->assertStringContainsString('href="https://example.test/robots.txt"', $html);
    }

    /** Omeka's own JSON-LD is reported as it is, and is a problem only beside this module's. */
    public function testASiteRowStatesItsAddressAndOmekasJsonLd(): void
    {
        $link = 'turn it off: this module’s replaces it';

        $off = self::decoded($this->dashboard(['siteRows' => [self::siteRow()]]));
        $this->assertStringContainsString('>https://example.test/amira</a>', $off);
        $this->assertStringNotContainsString('/s/amira', $off);
        $this->assertStringContainsString('>Disabled<', $off);

        $both = self::decoded($this->dashboard(['siteRows' => [self::siteRow(true)]]));
        $this->assertStringContainsString('>Enabled<', $both);
        $this->assertMatchesRegularExpression('~<a href="/admin-site-slug-action">' . $link . '</a>~', $both);

        $omekaOnly = self::decoded($this->dashboard(['siteRows' => [self::siteRow(true)], 'jsonLdEnabled' => false]));
        $this->assertStringContainsString('>Enabled<', $omekaOnly);
        $this->assertStringNotContainsString($link, $omekaOnly);
    }

    public function testTheDashboardListsTheTemplatesInUseThatTheMapsDoNotName(): void
    {
        $html = $this->dashboard(['unmappedTemplates' => [
            ['id' => 98, 'label' => 'Patent <b>', 'items' => 1500, 'missing' => ['schema.org type', 'citation kind']],
            ['id' => 99, 'label' => '', 'items' => 2, 'missing' => ['citation kind']],
        ]]);

        $this->assertStringContainsString('Template 98 (Patent &lt;b&gt;): 1,500 items; no schema.org type, citation kind', $html);
        $this->assertStringContainsString('Template 99 (no label): 2 items; no citation kind', $html);
        $this->assertStringNotContainsString('Every resource template in use', $html);
    }

    public function testTheDashboardLeavesTheTemplateSectionOutWhenItCannotCheck(): void
    {
        $this->assertStringNotContainsString('Resource templates', $this->dashboard(['unmappedTemplates' => null]));
    }

    /** @param array<int,array<string,mixed>> $overrides */
    private function pagesTable(array $overrides): string
    {
        // Built as Omeka builds it: through the element manager, whose CSRF
        // initializer adds the token the view prints.
        $formConfig = $this->config['form_elements'];
        $formConfig['initializers'][] = \Omeka\Form\Initializer\Csrf::class;
        $form = (new FormElementManager($this->services, $formConfig))->get(PageSeoForm::class);
        $this->assertInstanceOf(PageSeoForm::class, $form);
        $csrf = $form->get('csrf');
        $this->assertInstanceOf(Csrf::class, $csrf);
        $this->assertSame(43200, $csrf->getCsrfValidator()->getTimeout(), 'Omeka\'s 12-hour token');

        return $this->renderer()->render('pages', [
            'site' => new FixedSite(),
            'pages' => [new FixedPage(10, 'Home', 'home'), new FixedPage(11, 'About <us>', 'about')],
            'overrides' => $overrides,
            'form' => $form,
        ]);
    }

    /** The headings repeat for every page and label nothing: each control names its field and its page. */
    public function testEveryControlOfTheStaticPageTableHasANameOfItsOwn(): void
    {
        $controls = self::xpath($this->pagesTable([]))->query(
            "//table//input[@type='text'] | //table//textarea | //table//select | //table//*[@role='group']"
        );
        $this->assertNotFalse($controls);

        $names = [];
        foreach ($controls as $control) {
            $this->assertInstanceOf(\DOMElement::class, $control);
            $names[] = $control->getAttribute('aria-label');
        }
        $this->assertCount(10, $names, 'five controls for each of two pages');
        $this->assertSame($names, array_unique($names));
        $this->assertContains('Share image: Home', $names);
        $this->assertContains('Meta description: About <us>', $names);
        $this->assertNotContains('', $names);
    }

    /** The share image is chosen in Omeka's picker, which posts the asset id under the name the store reads. */
    public function testTheShareImageIsPickedFromTheAssets(): void
    {
        $xpath = self::xpath($this->pagesTable([11 => ['image' => 412]]));

        $input = $xpath->query("//input[@name='pages[11][image]']")?->item(0);
        $this->assertInstanceOf(\DOMElement::class, $input);
        $this->assertSame('hidden', $input->getAttribute('type'));
        $this->assertSame('412', $input->getAttribute('value'));
        $this->assertCount(1, $xpath->query("//img[@src='/files/asset/share.png']") ?: [], 'only the page with an image shows one');
        $this->assertCount(2, $xpath->query("//button[contains(@class, 'asset-form-select')]") ?: []);
    }

    public function testTheStaticPageTableRendersARowPerPageWithItsOverrides(): void
    {
        $html = $this->pagesTable([11 => ['title' => 'About AMIRA', 'robots' => 'noindex, follow', 'jsonld' => false]]);

        $this->assertStringContainsString('<h1>Static-page SEO</h1>', $html);
        $this->assertStringContainsString('name="csrf"', $html);
        $this->assertStringContainsString('About &lt;us&gt;', $html);
        $attributes = self::decoded($html);
        $this->assertStringContainsString('name="pages[11][title]"', $attributes);
        $this->assertStringContainsString('value="About AMIRA"', $attributes);
        $this->assertMatchesRegularExpression('~value="noindex, follow"\s+selected~', $attributes);
        $this->assertMatchesRegularExpression('~name="pages\[10\]\[jsonld\]"[^>]*>\s*<option value=""\s+selected~', $attributes);
        $this->assertMatchesRegularExpression('~<option value="off"\s+selected~', $attributes);
    }

    public function testTheTemplateCoverageReadsTheTemplatesItemsUse(): void
    {
        $this->connection->executeStatement('ALTER TABLE resource ADD COLUMN resource_template_id INTEGER');
        $this->connection->executeStatement('CREATE TABLE resource_template (id INTEGER PRIMARY KEY, label VARCHAR(255))');
        $this->connection->executeStatement("INSERT INTO resource_template VALUES (11, 'Article'), (98, 'Patent'), (99, 'Map')");
        // Items 1 and 2 use mapped 11 and unmapped 98; the private item 4
        // counts too (it is still described when made public); item set 3 on
        // template 99 is not an item.
        $this->connection->executeStatement('UPDATE resource SET resource_template_id = 11 WHERE id = 1');
        $this->connection->executeStatement('UPDATE resource SET resource_template_id = 98 WHERE id IN (2, 4)');
        $this->connection->executeStatement('UPDATE resource SET resource_template_id = 99 WHERE id = 3');

        $this->assertSame(
            [['id' => 98, 'label' => 'Patent', 'items' => 2, 'missing' => ['schema.org type', 'citation kind']]],
            $this->services->get(TemplateCoverage::class)->unmapped()
        );
        // A template dispatched by resource class (the ICDL bibliography's) is mapped.
        $this->assertSame([], (new TemplateCoverage($this->connection, [11 => 'ScholarlyArticle'], [11 => 'article'], null, [98]))->unmapped());
    }

    public function testTheTemplateCoverageSaysNothingWhenTheDatabaseCannotAnswer(): void
    {
        // The fixture has no resource_template table.
        $this->assertNull($this->services->get(TemplateCoverage::class)->unmapped());
    }
}
