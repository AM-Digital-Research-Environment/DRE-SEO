<?php
declare(strict_types=1);

namespace DRESeo\Test\Service;

use DRESeo\Service\CitationData;
use DRESeo\Service\CitationKindMap;
use DRESeo\Service\CitationMeta;
use DRESeo\Service\DefaultSite;
use DRESeo\Service\HeadMetadata;
use DRESeo\Service\HeadWriter;
use DRESeo\Service\ImageDimensions;
use DRESeo\Service\LinkedDataIdentity;
use DRESeo\Service\PageSeoStore;
use DRESeo\Service\PageTranslations;
use DRESeo\Service\ProjectResolver;
use DRESeo\Service\ResourceSummary;
use DRESeo\Service\SettingsGate;
use DRESeo\Service\Signposting;
use DRESeo\Service\SiteHosts;
use DRESeo\Service\SiteLanguages;
use DRESeo\Service\SiteScope;
use DRESeo\Service\SiteVersion;
use DRESeo\Service\StructuredData;
use DRESeo\Test\Double\FakeConnection;
use DRESeo\Test\Double\FakeSiteUrls;
use Laminas\View\Renderer\PhpRenderer;
use Omeka\Api\Manager;
use Omeka\Api\Representation\ItemRepresentation;
use Omeka\Api\Representation\ItemSetRepresentation;
use Omeka\Api\Representation\SitePageRepresentation;
use Omeka\Api\Representation\SiteRepresentation;
use Omeka\Settings\Settings;
use Omeka\Settings\SiteSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The language versions of a site, and what a page's head says of them: an
 * installation with an English site, its French version, and a third site
 * that belongs to neither. The French slug is deliberately not `amira-fr`:
 * a site is a version because it is in the group, never because of its name.
 */
final class SiteLanguagesTest extends TestCase
{
    private const HOST = 'https://example.test';

    private Settings $settings;
    private SiteSettings $siteSettings;
    private FakeConnection $connection;
    private SiteRepresentation $english;
    private SiteRepresentation $french;
    private SiteRepresentation $other;
    private bool $enabled = true;
    private SiteHosts $hosts;

    protected function setUp(): void
    {
        $this->english = new SiteRepresentation('amira', 'AMIRA', idValue: 1);
        $this->french = new SiteRepresentation('atlas', 'AMIRA en français', idValue: 2);
        $this->other = new SiteRepresentation('icdl', 'ICDL', idValue: 3);
        foreach ([$this->english, $this->french, $this->other] as $site) {
            $site->siteItemSetIds = [50];
        }
        $this->hosts = new SiteHosts();

        $this->settings = new Settings();
        $this->settings->set('default_site', 1);
        $this->settings->set('locale', 'en_US');
        $this->settings->set(SiteLanguages::GROUPS_SETTING, [
            'amira' => ['amira', 'atlas'],
            'atlas' => ['amira', 'atlas'],
        ]);
        $this->siteSettings = new SiteSettings();
        $this->siteSettings->set('locale', 'en', 1);
        $this->siteSettings->set('locale', 'fr', 2);
        $this->siteSettings->set('locale', 'fr', 3);

        $this->connection = new FakeConnection();
        $this->connection->sitePages = [
            ['id' => 10, 'site_id' => 1, 'slug' => 'about', 'is_public' => 1],
            ['id' => 11, 'site_id' => 1, 'slug' => 'team', 'is_public' => 1],
            ['id' => 12, 'site_id' => 1, 'slug' => 'news', 'is_public' => 1],
            ['id' => 20, 'site_id' => 2, 'slug' => 'a-propos', 'is_public' => 1],
            ['id' => 21, 'site_id' => 2, 'slug' => 'team', 'is_public' => 1],
            ['id' => 30, 'site_id' => 3, 'slug' => 'news', 'is_public' => 1],
        ];
        $this->connection->pageRelations = [['page_id' => 10, 'related_page_id' => 20]];
    }

    private function scope(): SiteScope
    {
        $api = new class ([$this->english, $this->french, $this->other]) extends Manager {
            /** @param list<SiteRepresentation> $sites */
            public function __construct(private readonly array $sites)
            {
            }

            public function read(string $resource, mixed $id, array $data = []): object
            {
                return self::response($this->sites[0]);
            }

            public function search(string $resource, array $data = []): object
            {
                return self::response($this->sites);
            }

            private static function response(mixed $content): object
            {
                return new class ($content) {
                    public function __construct(private readonly mixed $content)
                    {
                    }

                    public function getContent(): mixed
                    {
                        return $this->content;
                    }
                };
            }
        };
        return new SiteScope(
            new SettingsGate($this->settings),
            new DefaultSite($api, $this->settings),
            $this->siteSettings,
            $api,
            [],
            $this->hosts
        );
    }

    private function languages(?SiteScope $scope = null, ?ProjectResolver $projects = null): SiteLanguages
    {
        return new SiteLanguages(
            $scope ?? $this->scope(),
            $this->settings,
            $this->siteSettings,
            new PageSeoStore($this->siteSettings),
            $projects ?? new ProjectResolver(),
            new PageTranslations($this->connection),
            $this->enabled,
        );
    }

    private function head(?LinkedDataIdentity $identity = null, ?ProjectResolver $projects = null): HeadMetadata
    {
        $config = require __DIR__ . '/../../config/module.config.php';
        $citation = $config['dre_seo']['citation'];
        $kinds = new CitationKindMap($citation['template_kinds'], $citation['default_kind']);
        $identity ??= new LinkedDataIdentity();
        $structuredData = new StructuredData(
            $config['dre_seo']['structured_data']['template_types'],
            'CreativeWork',
            $kinds,
            $identity
        );
        $scope = $this->scope();
        return new HeadMetadata(
            new SettingsGate($this->settings),
            new HeadWriter(),
            $structuredData,
            new CitationMeta($kinds, new CitationData($kinds)),
            $kinds,
            new ResourceSummary($kinds),
            new Signposting($structuredData, $identity),
            $identity,
            new ImageDimensions(null),
            $scope,
            $this->languages($scope, $projects),
        );
    }

    /** @param list<SiteRepresentation> $sites */
    private static function item(array $sites, int $id = 42): ItemRepresentation
    {
        $item = new ItemRepresentation('A record', 4, 'Person', idValue: $id);
        $item->siteList = [];
        foreach ($sites as $site) {
            $item->siteList[$site->id()] = $site;
        }
        return $item;
    }

    /** @return array<string,string> hreflang => href */
    private static function hreflang(PhpRenderer $view): array
    {
        $links = array_values(array_filter($view->links('alternate'), static fn (array $l): bool => isset($l['hreflang'])));
        self::assertSameSize($links, array_unique(array_column($links, 'hreflang')), 'one link per language');
        return array_column($links, 'href', 'hreflang');
    }

    /** @return list<string> */
    private static function tags(SiteLanguages $languages, SiteRepresentation $site): array
    {
        return array_map(static fn (SiteVersion $v): string => $v->hreflang, $languages->versions($site));
    }

    public function testTheVersionsAreTheSitesOfTheGroupWithEnglishAsTheDefault(): void
    {
        $versions = $this->languages()->versions($this->french);

        $this->assertSame(['amira', 'atlas'], array_map(static fn (SiteVersion $v): string => $v->slug(), $versions));
        $this->assertSame([true, false], array_map(static fn (SiteVersion $v): bool => $v->isDefault, $versions));
        $this->assertSame([], $this->languages()->versions($this->other), 'a French site outside the group is no version');
        $this->assertSame([2, 1], $this->languages()->groupIds($this->french));
        $this->assertSame([3], $this->languages()->groupIds($this->other));
    }

    public function testBothShapesOfTheGroupSettingAreRead(): void
    {
        $this->assertSame(['a', 'b'], SiteLanguages::groupOf('a', ['a' => ['a', 'b']]));
        $this->assertSame(['a', 'b'], SiteLanguages::groupOf('a', ['a' => ['a' => ['x' => 1], 'b' => ['x' => 2]]]));
        $this->assertSame([], SiteLanguages::groupOf('c', ['a' => ['a', 'b']]));
        $this->assertSame([], SiteLanguages::groupOf('a', null));
    }

    /** @return array<string,array{\Closure(self):void}> */
    public static function reasonsForNoVersion(): array
    {
        return [
            'the module is not active' => [static function (self $t): void {
                $t->enabled = false;
            }],
            'the French site is private' => [static function (self $t): void {
                $t->french->publicValue = false;
            }],
            'the French site is closed to search engines' => [static function (self $t): void {
                $t->siteSettings->set(SiteScope::SETTING_NOINDEX, '1', 2);
            }],
            'the whole installation is' => [static function (self $t): void {
                $t->settings->set('dre_seo_noindex_site', '1');
            }],
            'both sites are in one language' => [static function (self $t): void {
                $t->siteSettings->set('locale', 'en', 2);
            }],
            'its locale is no hreflang' => [static function (self $t): void {
                $t->siteSettings->set('locale', 'sr_RS@latin', 2);
            }],
        ];
    }

    /** @param \Closure(self):void $arrange */
    #[DataProvider('reasonsForNoVersion')]
    public function testThereIsNoOtherVersionWhen(\Closure $arrange): void
    {
        $arrange($this);

        $this->assertSame([], $this->languages()->versions($this->english));
        $this->assertSame([], $this->languages()->versions($this->french), 'nor the other way: alternates name each other');
    }

    public function testASiteWithoutALocaleHasTheInstallations(): void
    {
        $this->siteSettings->set('locale', '', 1);

        $this->assertSame(['en-US', 'fr'], self::tags($this->languages(), $this->french));
    }

    public function testARecordNamesItsVersionsAndEnglishAsTheDefault(): void
    {
        $item = self::item([$this->english, $this->french]);
        $links = [
            'en' => self::HOST . '/s/amira/item/1',
            'fr' => self::HOST . '/s/atlas/item/1',
            'x-default' => self::HOST . '/s/amira/item/1',
        ];
        $identity = new LinkedDataIdentity(static fn () => static fn ($resource): array => [
            'uri' => self::HOST . '/resource/' . $resource->id(),
        ]);
        foreach ([[$this->english, 'fr_FR'], [$this->french, 'en_US']] as [$site, $alternate]) {
            $view = new PhpRenderer(self::HOST . '/s/' . $site->slug() . '/item/1');
            $this->head($identity)->applyResource($view, $item, $site);

            $this->assertSame($links, self::hreflang($view), 'the same set on both, before the layout is rendered');
            $this->assertSame([$alternate], $view->meta('og:locale:alternate'));
            // Each language is canonical at itself; the record is one thing.
            $this->assertSame(self::HOST . '/s/' . $site->slug() . '/item/1', $view->links('canonical')[0]['href']);
            $this->assertSame(self::HOST . '/resource/42', $view->jsonLd()[0]['@id']);
        }
    }

    public function testARecordTheOtherSiteDoesNotHoldNamesOnlyItself(): void
    {
        $view = new PhpRenderer(self::HOST . '/s/amira/item/1');

        $this->head()->applyResource($view, self::item([$this->english]), $this->english);

        // Something, or Internationalisation would link the missing page.
        $this->assertSame(['en' => self::HOST . '/s/amira/item/1'], self::hreflang($view));
        $this->assertSame([], $view->meta('og:locale:alternate'));
    }

    public function testAPrivateFrenchSiteIsNamedNowhere(): void
    {
        $this->french->publicValue = false;
        $view = new PhpRenderer(self::HOST . '/s/amira/item/1');

        $this->head()->applyResource($view, self::item([$this->english, $this->french]), $this->english);

        $this->assertSame(['en' => self::HOST . '/s/amira/item/1'], self::hreflang($view));
    }

    public function testASiteInNoGroupAndAnInstallationWithoutTheModuleSayNothing(): void
    {
        $item = self::item([$this->english, $this->french, $this->other]);
        $page = new SitePageRepresentation('news', 'News', 30);
        $view = new PhpRenderer();
        $this->head()->applyResource($view, $item, $this->other);
        $this->assertSame([], self::hreflang($view));

        $view = new PhpRenderer();
        $this->head()->applyPage($view, $page, $this->other, [], false);
        $this->assertSame([], self::hreflang($view));

        $this->enabled = false;
        $view = new PhpRenderer();
        $this->head()->applyResource($view, $item, $this->english);
        $this->assertSame([], self::hreflang($view));
        $this->assertSame([], $view->meta('og:locale:alternate'));
    }

    public function testALanguageOnAHostOfItsOwnIsLinkedThere(): void
    {
        $this->hosts = new SiteHosts(new FakeSiteUrls(['atlas' => 'atlas.example.test'], [], 'data.example.test', 'data.example.test'));
        $page = new PhpRenderer('https://data.example.test/s/amira/page/about', 'https://data.example.test');

        $this->head()->applyPage($page, new SitePageRepresentation('about', 'About', 10), $this->english, [], false);

        $this->assertStringStartsWith('https://atlas.example.test/', self::hreflang($page)['fr']);
        $this->assertStringEndsWith('/page/a-propos', self::hreflang($page)['fr']);
    }

    public function testPagesArePairedByTheirRelationThenByTheirSlug(): void
    {
        $about = new PhpRenderer(self::HOST . '/s/amira/page/about');
        $this->head()->applyPage($about, new SitePageRepresentation('about', 'About', 10), $this->english, [], false);
        $this->assertSame([
            'en' => self::HOST . '/s/amira/page/about',
            'fr' => self::HOST . '/s/atlas/page/a-propos',
            'x-default' => self::HOST . '/s/amira/page/about',
        ], self::hreflang($about));
        $this->assertSame(['fr_FR'], $about->meta('og:locale:alternate'));

        $team = new PhpRenderer(self::HOST . '/s/amira/page/team');
        $this->head()->applyPage($team, new SitePageRepresentation('team', 'Team', 11), $this->english, [], false);
        $this->assertSame(self::HOST . '/s/atlas/page/team', self::hreflang($team)['fr'], 'no relation, the same slug');

        $news = new PhpRenderer(self::HOST . '/s/amira/page/news');
        $this->head()->applyPage($news, new SitePageRepresentation('news', 'News', 12), $this->english, [], false);
        $this->assertSame(['en' => self::HOST . '/s/amira/page/news'], self::hreflang($news), 'only another group has that slug');
    }

    public function testAPrivateOrNoindexCounterpartIsNoVersionOfAPage(): void
    {
        $about = new SitePageRepresentation('about', 'About', 10);
        $this->assertCount(2, $this->languages()->versionsOfPage($about, $this->english));

        $this->siteSettings->set('dre_seo_pages', [20 => ['robots' => 'noindex, follow']], 2);
        $this->assertCount(1, $this->languages()->versionsOfPage($about, $this->english), 'noindex');

        $this->siteSettings->set('dre_seo_pages', [], 2);
        $this->connection->sitePages[3]['is_public'] = 0;
        $this->assertCount(1, $this->languages()->versionsOfPage($about, $this->english), 'private');
    }

    public function testAPagePairedElsewhereIsNotPairedAgainByItsSlug(): void
    {
        // The French "team" translates "news", so the English "team" has no
        // counterpart: each pair must name each other.
        $this->connection->pageRelations[] = ['page_id' => 12, 'related_page_id' => 21];
        $pages = new PageTranslations($this->connection);

        $this->assertSame([
            10 => [2 => ['id' => 20, 'slug' => 'a-propos']],
            12 => [2 => ['id' => 21, 'slug' => 'team']],
        ], $pages->counterparts(1, [2]));
        $this->assertSame([
            20 => [1 => ['id' => 10, 'slug' => 'about']],
            21 => [1 => ['id' => 12, 'slug' => 'news']],
        ], $pages->counterparts(2, [1]));
    }

    public function testAnItemSetPageKeepsItsQueryInEveryLanguage(): void
    {
        $set = new ItemSetRepresentation('Publications', idValue: 50);
        $view = new PhpRenderer(self::HOST . '/s/amira/item/1?page=2');

        $this->head()->applyBrowse($view, $this->english, $set);

        $this->assertSame(self::HOST . '/s/atlas/item/1?page=2', self::hreflang($view)['fr']);
    }

    public function testAnItemSetThatRedirectsInOneLanguageIsNoVersionThere(): void
    {
        $project = new ItemRepresentation('A project', 5, 'Project', idValue: 60, classTerm: 'foaf:Project');
        $set = new ItemSetRepresentation('A project', values: [
            'dcterms:isPartOf' => [new \Omeka\Api\Representation\ValueRepresentation('', $project)],
        ], idValue: 50);
        $redirects = [1 => '0', 2 => '1'];
        $languages = $this->languages(null, new ProjectResolver(null, static fn (int $id): mixed => $redirects[$id] ?? null));

        $versions = $languages->versionsOfResource($set, $this->english);

        $this->assertSame(['en'], array_map(static fn (SiteVersion $v): string => $v->hreflang, $versions));
    }

    public function testTheSiteOfADownloadIsTheVersionThatHoldsTheRecord(): void
    {
        $languages = $this->languages();

        $this->assertSame($this->french, $languages->siteIn('fr', $this->english, self::item([$this->english, $this->french])));
        $this->assertNull($languages->siteIn('fr', $this->english, self::item([$this->english])));
        $this->assertNull($languages->siteIn('fr', $this->other, self::item([$this->english, $this->french])));
    }

    public function testARecordAskedForUnderAnotherSiteIsAtTheDefaultLanguageOfItsOwn(): void
    {
        // The French site first: the order the record lists its sites in decides nothing.
        $record = self::item([$this->french, $this->english]);
        $this->assertSame($this->english, $this->languages()->redirectSiteFor($record, $this->other));
        $this->assertSame(
            $this->english,
            $this->languages()->redirectSiteFor(new ItemSetRepresentation('Not at ICDL', idValue: 50), $this->withoutItemSets())
        );

        $this->assertNull($this->languages()->redirectSiteFor($record, $this->french), 'the site asked holds it');
        $this->assertSame($this->french, $this->languages()->redirectSiteFor(self::item([$this->french]), $this->english));
        $this->assertNull($this->languages()->redirectSiteFor(self::item([]), $this->other));
    }

    /** ICDL without the item set the other sites have. */
    private function withoutItemSets(): SiteRepresentation
    {
        $this->other->siteItemSetIds = [];
        return $this->other;
    }

    public function testOnlyTheVersionsOfOneSiteCountAsOne(): void
    {
        $elsewhere = new SiteRepresentation('elsewhere', 'Elsewhere', idValue: 9);
        $shared = self::item([$this->english, $this->french, $this->other]);
        $this->assertNull($this->languages()->redirectSiteFor($shared, $elsewhere), 'unrelated sites are ambiguous');

        $this->enabled = false;
        $this->assertNull(
            $this->languages()->redirectSiteFor(self::item([$this->english, $this->french]), $this->other),
            'without the module there are no versions'
        );
    }

    public function testAVersionClosedToSearchEnginesIsNoRedirectTargetWhileAnotherIsOpen(): void
    {
        $record = self::item([$this->english, $this->french]);
        $this->siteSettings->set(SiteScope::SETTING_NOINDEX, '1', 1);
        $this->assertSame($this->french, $this->languages()->redirectSiteFor($record, $this->other));

        $this->siteSettings->set(SiteScope::SETTING_NOINDEX, '1', 2);
        $this->assertSame($this->english, $this->languages()->redirectSiteFor($record, $this->other));
    }
}
