<?php
declare(strict_types=1);

namespace DRESeo\Test\Service;

use DRESeo\Service\CitationFormatter;
use DRESeo\Service\CitationKind;
use DRESeo\Service\CitationKindMap;
use DRESeo\Service\CitationMeta;
use DRESeo\Service\CitationData;
use DRESeo\Service\Citation\CitationRecord;
use DRESeo\Service\Citation\IssuedDate;
use DRESeo\Service\DefaultSite;
use DRESeo\Service\HeadMetadata;
use DRESeo\Service\HeadWriter;
use DRESeo\Service\ImageDimensions;
use DRESeo\Service\LinkedDataIdentity;
use DRESeo\Service\ProjectResolver;
use DRESeo\Service\ResourceSummary;
use DRESeo\Service\RobotsTxt;
use DRESeo\Service\SettingsGate;
use DRESeo\Service\Signposting;
use DRESeo\Service\SiteScope;
use DRESeo\Service\Sitemap\UrlsetWriter;
use DRESeo\Service\Sitemap\XmlCache;
use DRESeo\Service\SitemapGenerator;
use DRESeo\Service\StructuredData;
use DRESeo\Test\Double\InMemorySitemapRepository;
use DRESeo\Test\Double\MemoryLogger;
use Laminas\View\Renderer\PhpRenderer;
use Omeka\Api\Manager;
use Omeka\Api\Representation\ItemRepresentation;
use Omeka\Api\Representation\ItemSetRepresentation;
use Omeka\Api\Representation\SitePageRepresentation;
use Omeka\Api\Representation\SiteRepresentation;
use Omeka\Api\Representation\ValueRepresentation as Value;
use Omeka\Settings\Settings;
use Omeka\Settings\SiteSettings;
use PHPUnit\Framework\TestCase;

final class SiteScopeTest extends TestCase
{
    public function testPerSiteIndexingSitemapInclusionAndIdentity(): void
    {
        $settings = new Settings();
        $settings->set('dre_seo_default_description', 'Global AMIRA description.');
        $settings->set('dre_seo_twitter_site', '@AfricaMultiple');
        $settings->set('dre_seo_default_share_image', 10);

        $siteSettings = new SiteSettings();
        $amira = new SiteRepresentation('amira', 'AMIRA', null, [], 1);
        $icdl = new SiteRepresentation('icdl', 'ICDL', null, [], 3);
        $icdl->summaryValue = 'ICDL bibliographic summary.';
        $draft = new SiteRepresentation('draft', 'Draft', null, [], 4);
        $draft->publicValue = false;

        $defaultSite = $this->defaultSiteDouble($amira);
        $scope = new SiteScope(new SettingsGate($settings), $defaultSite, $siteSettings, $this->unreadableApi());

        // Without per-site opt-in or config list, only the default site has a sitemap.
        $this->assertTrue($scope->sitemapIncluded($amira));
        $this->assertFalse($scope->sitemapIncluded($icdl));
        $this->assertFalse($scope->sitemapIncluded($draft));

        // Explicit per-site opt-in includes ICDL; per-site noindex overrides it.
        $siteSettings->set(SiteScope::SETTING_SITEMAP_INCLUDE, '1', 3);
        $this->assertTrue($scope->sitemapIncluded($icdl));
        $this->assertSame('https://example.test/sitemap.xml', $scope->sitemapUrl($amira, 'https://example.test', 'https://example.test/s/amira'));
        $this->assertSame('https://example.test/s/icdl/sitemap.xml', $scope->sitemapUrl($icdl, 'https://example.test', 'https://example.test/s/icdl'));

        $siteSettings->set(SiteScope::SETTING_NOINDEX, '1', 3);
        $this->assertTrue($scope->isSiteClosed(3));
        $this->assertFalse($scope->sitemapIncluded($icdl));

        // Identity fallbacks: site setting -> site summary -> global.
        $this->assertSame('ICDL bibliographic summary.', $scope->defaultDescription($icdl));
        $siteSettings->set(SiteScope::SETTING_DESCRIPTION, 'Custom ICDL description.', 3);
        $this->assertSame('Custom ICDL description.', $scope->defaultDescription($icdl));
        $this->assertSame('Global AMIRA description.', $scope->defaultDescription($amira));

        // Twitter handle suppression with `none`.
        $this->assertSame('@AfricaMultiple', $scope->twitterSite($amira));
        $siteSettings->set(SiteScope::SETTING_TWITTER, 'none', 3);
        $this->assertSame('', $scope->twitterSite($icdl));

        // Per-site share image & publisher.
        $siteSettings->set(SiteScope::SETTING_SHARE_IMAGE, 99, 3);
        $this->assertSame(99, $scope->defaultShareImageId($icdl));
        $this->assertSame(10, $scope->defaultShareImageId($amira));

        $siteSettings->set(SiteScope::SETTING_PUBLISHER_NAME, 'ICDL Consortium', 3);
        $siteSettings->set(SiteScope::SETTING_PUBLISHER_URL, 'https://icdl.example.org', 3);
        $this->assertSame('ICDL Consortium', $scope->publisherName($icdl));
        $this->assertSame('https://icdl.example.org', $scope->publisherUrl($icdl));
    }

    public function testForeignResourceMembershipAndSolePublicSiteResolution(): void
    {
        $amira = new SiteRepresentation('amira', 'AMIRA', null, [], 1);
        $icdl = new SiteRepresentation('icdl', 'ICDL', null, [], 3);
        $draft = new SiteRepresentation('draft', 'Draft', null, [], 4);
        $draft->publicValue = false;

        $scope = new SiteScope(new SettingsGate(new Settings()), $this->defaultSiteDouble($amira), new SiteSettings(), $this->unreadableApi());

        $icdlOnly = new ItemRepresentation('ICDL work', 35, null, [], null, 70);
        $icdlOnly->siteList = [3 => $icdl];
        $this->assertFalse($scope->isResourceInSite($icdlOnly, $amira));
        $this->assertTrue($scope->isResourceInSite($icdlOnly, $icdl));
        $this->assertSame($icdl, $scope->solePublicSiteFor($icdlOnly, $amira));
        $this->assertNull($scope->solePublicSiteFor($icdlOnly, $icdl));

        $multiPublic = new ItemRepresentation('Shared', 35, null, [], null, 71);
        $multiPublic->siteList = [3 => $icdl, 5 => new SiteRepresentation('liberia', 'Liberia', null, [], 5)];
        $this->assertNull($scope->solePublicSiteFor($multiPublic, $amira), 'multiple public owners are ambiguous');

        $privateOnly = new ItemRepresentation('Draft only', 35, null, [], null, 72);
        $privateOnly->siteList = [4 => $draft];
        $this->assertNull($scope->solePublicSiteFor($privateOnly, $amira), 'never redirect to a private site');
    }

    public function testHeadMetadataMarksForeignResourceNoindexWithoutCanonicalOrJsonLd(): void
    {
        $settings = new Settings();
        $siteSettings = new SiteSettings();
        $amira = new SiteRepresentation('amira', 'AMIRA', null, [], 1);
        $icdl = new SiteRepresentation('icdl', 'ICDL', null, [], 3);

        $scope = new SiteScope(new SettingsGate($settings), $this->defaultSiteDouble($amira), $siteSettings, $this->unreadableApi());
        $kinds = new CitationKindMap([11 => 'article']);
        $structured = new StructuredData([11 => 'ScholarlyArticle'], 'CreativeWork', $kinds, null, [], null, [], $scope);
        $citationData = new CitationData($kinds);
        $head = new HeadMetadata(
            new SettingsGate($settings),
            new HeadWriter(),
            $structured,
            new CitationMeta($kinds, $citationData),
            $kinds,
            new ResourceSummary($kinds),
            new Signposting($structured, new LinkedDataIdentity()),
            new LinkedDataIdentity(),
            new ImageDimensions(null),
            $scope
        );

        $foreign = new ItemRepresentation('Foreign work', 11, null, [], null, 99);
        $foreign->siteList = [3 => $icdl];

        $view = new PhpRenderer('https://example.test/s/amira/item/99');
        $head->applyResource($view, $foreign, $amira);
        $head->applyGlobals($view, $amira);

        $this->assertSame(['noindex, follow'], $view->meta('robots'));
        $this->assertSame([], $view->links('canonical'), 'foreign resource emits no canonical');
        $this->assertSame([], $view->jsonLd(), 'foreign resource emits no JSON-LD');
        $this->assertSame([], $view->meta('citation_title'), 'foreign resource emits no citation tags');
    }

    public function testDatasetJsonLdDoesNotLeakOntoNonDefaultSiteHomepage(): void
    {
        $settings = new Settings();
        $amira = new SiteRepresentation('amira', 'AMIRA', null, [], 1);
        $icdl = new SiteRepresentation('icdl', 'ICDL', null, [], 3);
        $scope = new SiteScope(new SettingsGate($settings), $this->defaultSiteDouble($amira), new SiteSettings(), $this->unreadableApi());
        $kinds = new CitationKindMap([]);
        $identity = new LinkedDataIdentity(
            static fn (): object => new class {
                /** @return array<string,mixed> */
                public function __invoke(?object $resource = null): array|object
                {
                    return $resource === null ? $this : [];
                }

                /** @return array<string,mixed> */
                public function dataset(): array
                {
                    return ['name' => 'AMIRA Linked Open Data', 'description' => 'Catalogue dataset'];
                }
            }
        );
        $structured = new StructuredData([], 'CreativeWork', $kinds, $identity, [], null, [], $scope);
        $head = new HeadMetadata(
            new SettingsGate($settings),
            new HeadWriter(),
            $structured,
            new CitationMeta($kinds, new CitationData($kinds)),
            $kinds,
            new ResourceSummary($kinds),
            new Signposting($structured, $identity),
            $identity,
            new ImageDimensions(null),
            $scope
        );

        $view = new PhpRenderer('https://example.test/s/icdl/page/home');
        $head->applyPage($view, new SitePageRepresentation('home', 'Home', 20), $icdl, [], true);

        $types = array_column($view->jsonLd(), '@type');
        $this->assertSame(['WebSite'], $types, 'sub-site homepage emits WebSite only, not AMIRA Dataset');
    }

    public function testStructuredDataDecoratesEventsValidatesVideosAndAddsSitePublisher(): void
    {
        $siteSettings = new SiteSettings();
        $siteSettings->set(SiteScope::SETTING_PUBLISHER_NAME, 'ICDL Editorial Board', 3);
        $siteSettings->set(SiteScope::SETTING_PUBLISHER_URL, 'https://icdl.example.org', 3);
        $siteSettings->set(SiteScope::SETTING_ACCESS_STATEMENT, 'Contact ICDL for access.', 3);

        $amira = new SiteRepresentation('amira', 'AMIRA', null, [], 1);
        $icdl = new SiteRepresentation('icdl', 'ICDL', null, [], 3);
        $scope = new SiteScope(new SettingsGate(new Settings()), $this->defaultSiteDouble($amira), $siteSettings, $this->unreadableApi());

        $builder = new StructuredData(
            [],
            'CreativeWork',
            null,
            null,
            ['access_statement' => 'Global AMIRA access statement.'],
            null,
            [
                'templates' => [35],
                'types' => ['bibo:Event' => 'Event', 'bibo:AudioVisualDocument' => 'VideoObject'],
            ],
            $scope
        );

        $event = new ItemRepresentation('Global Day of Observation', 35, 'Event', [
            'dcterms:date' => [new Value('2025-11-12', rawValue: '2025-11-12')],
            'dcterms:spatial' => [new Value('Bayreuth')],
            'dcterms:publisher' => [new Value('ICDL Network')],
        ], null, 100, 'bibo:Event');
        $eventNode = $builder->forResource($event, $icdl, 'https://example.test/s/icdl/item/100', null);
        $this->assertSame('Event', $eventNode['@type']);
        $this->assertSame('2025-11-12', $eventNode['startDate']);
        $this->assertSame(['@type' => 'Place', 'name' => 'Bayreuth'], $eventNode['location']);
        $this->assertSame(['@type' => 'Organization', 'name' => 'ICDL Network'], $eventNode['organizer']);
        $this->assertArrayNotHasKey('author', $eventNode);
        $this->assertArrayNotHasKey('datePublished', $eventNode);

        $citationOnlyVideo = new ItemRepresentation('Archival Film Reference', 35, 'Audio-visual Document', [], null, 101, 'bibo:AudioVisualDocument');
        $videoNode = $builder->forResource($citationOnlyVideo, $icdl, 'https://example.test/s/icdl/item/101', null);
        $this->assertSame('CreativeWork', $videoNode['@type'], 'VideoObject without thumbnail, embed or video file degrades to CreativeWork');

        $websiteNode = $builder->webSite(new PhpRenderer(), $icdl);
        $this->assertSame(
            ['@type' => 'Organization', 'name' => 'ICDL Editorial Board', 'url' => 'https://icdl.example.org'],
            $websiteNode['publisher'] ?? null
        );
    }

    public function testWebpageCitationKindExportsAndFormatsCleanly(): void
    {
        $kind = CitationKind::Webpage;
        $this->assertSame('webpage', $kind->cslType());
        $this->assertSame('online', $kind->bibtexType());
        $this->assertSame('ELEC', $kind->risType());
        $this->assertSame('webpage', $kind->zoteroType());
        $this->assertTrue($kind->isPartOfWork());

        $record = new CitationRecord(
            id: 55,
            kind: $kind,
            title: 'ICDL Launch Note',
            issued: IssuedDate::parse('2025-05-01'),
            publisher: 'ICDL',
            url: 'https://example.test/s/icdl/item/55',
        );
        $formatted = (new CitationFormatter())->format($record, 'chicago', 'en');
        $this->assertStringContainsString('“ICDL Launch Note.”', $formatted);
        $this->assertStringContainsString('ICDL', $formatted);
    }

    public function testRobotsTxtListsMultipleSitemapsAndPerSiteCacheIsolatesSites(): void
    {
        $robots = (new RobotsTxt())->render([
            'https://example.test/sitemap.xml',
            'https://example.test/s/icdl/sitemap.xml',
        ]);
        $this->assertStringContainsString("Sitemap: https://example.test/sitemap.xml\n", $robots);
        $this->assertStringContainsString("Sitemap: https://example.test/s/icdl/sitemap.xml\n", $robots);

        $dir = sys_get_temp_dir() . '/dre-seo-persite-' . bin2hex(random_bytes(4));
        try {
            $cache = new XmlCache($dir, new MemoryLogger());
            $repo = new InMemorySitemapRepository();
            $generator = new SitemapGenerator($repo, new UrlsetWriter(), $cache, []);

            $amiraIndex = $generator->buildIndex('https://example.test', 1, 3600);
            $icdlIndex = $generator->buildIndex('https://example.test', 3, 3600, false, 'https://example.test/s/icdl');
            $this->assertStringContainsString('https://example.test/sitemap-pages.xml', $amiraIndex->xml);
            $this->assertStringContainsString('https://example.test/s/icdl/sitemap-pages.xml', $icdlIndex->xml);

            // Clearing site 3 leaves site 1's cached files on disk.
            $generator->clearCache(3);
            $remaining = glob($dir . '/site-1-*.xml') ?: [];
            $cleared = glob($dir . '/site-3-*.xml') ?: [];
            $this->assertNotEmpty($remaining);
            $this->assertSame([], $cleared);
        } finally {
            foreach (glob($dir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
    }

    public function testProjectResolverDoesNotRedirectToProjectOutsideSite(): void
    {
        $amira = new SiteRepresentation('amira', 'AMIRA', null, [], 1);
        $icdl = new SiteRepresentation('icdl', 'ICDL', null, [], 3);

        $project = new ItemRepresentation('Project A', null, 'Project', [], null, 10, 'foaf:Project');
        $project->siteList = [1 => $amira];
        $itemSet = new ItemSetRepresentation('Project A Set', null, null, [
            'dcterms:isPartOf' => [new Value(resource: $project)],
        ], null, 20);

        $resolver = new ProjectResolver();
        $this->assertSame($project, $resolver->redirectTarget($itemSet, $amira));
        $this->assertNull($resolver->redirectTarget($itemSet, $icdl), 'do not redirect ICDL visitors to an AMIRA-only project');
    }

    /** An API whose site search fails, which leaves the scope the default site alone. */
    private function unreadableApi(): Manager
    {
        $api = $this->createStub(Manager::class);
        $api->method('search')->willThrowException(new \RuntimeException('no database'));
        return $api;
    }

    private function defaultSiteDouble(SiteRepresentation $site): DefaultSite
    {
        $settings = new Settings();
        $settings->set('default_site', $site->id());
        $response = new class ($site) {
            public function __construct(private readonly SiteRepresentation $site)
            {
            }

            public function getContent(): SiteRepresentation
            {
                return $this->site;
            }
        };
        $api = $this->createStub(Manager::class);
        $api->method('read')->willReturn($response);
        return new DefaultSite($api, $settings);
    }
}
