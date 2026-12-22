<?php
declare(strict_types=1);

namespace DRESeo\Test\Service;

use DRESeo\Service\DefaultSite;
use DRESeo\Service\SettingsGate;
use DRESeo\Service\SiteHosts;
use DRESeo\Service\SiteScope;
use DRESeo\Test\Double\FakeSiteUrls;
use Omeka\Api\Representation\SiteRepresentation;
use Omeka\Settings\Settings;
use Omeka\Settings\SiteSettings;
use PHPUnit\Framework\TestCase;

/**
 * Which host each site lives on, through DRE Site URLs' contract
 * (tests/Double/FakeSiteUrls), and the sitemap policy SiteScope draws from
 * it. AMIRA (1, the default site) stays on the primary host, ICDL (3) on
 * `/s/icdl`, and WM2W (4) has a host of its own.
 */
final class SiteHostsTest extends TestCase
{
    private const HOSTS = ['wm2w' => 'wm2w.example.test'];

    public function testWithoutTheModuleNothingChanges(): void
    {
        foreach ([new SiteHosts(), new SiteHosts(new FakeSiteUrls()), new SiteHosts(new \stdClass())] as $hosts) {
            $this->assertFalse($hosts->isActive());
            $this->assertNull($hosts->currentHostSite());
            $this->assertFalse($hosts->onDedicatedHost());
            $this->assertTrue($hosts->listedHere('wm2w'));
            $this->assertNull($hosts->siteUrl('amira'));
            $this->assertSame('http://10.0.0.5/s/amira/item/1', $hosts->onHomeHost('http://10.0.0.5/s/amira/item/1', 'amira'));
        }
    }

    public function testOnTheSitesOwnHostOnlyThatSiteIsListed(): void
    {
        $hosts = new SiteHosts(new FakeSiteUrls(self::HOSTS, [], 'data.example.test', 'wm2w.example.test'));

        $this->assertTrue($hosts->onDedicatedHost());
        $this->assertSame('wm2w', $hosts->currentHostSite());
        $this->assertTrue($hosts->listedHere('wm2w'));
        $this->assertFalse($hosts->listedHere('amira'));
        $this->assertFalse($hosts->listedHere('icdl'));
        $this->assertSame('https://wm2w.example.test', $hosts->siteUrl('wm2w'));
    }

    public function testThePrimaryHostLeavesASiteWithItsOwnHostOut(): void
    {
        foreach (['data.example.test', '10.0.0.5', null] as $current) {
            $hosts = new SiteHosts(new FakeSiteUrls(self::HOSTS, [], 'data.example.test', $current));

            $this->assertFalse($hosts->onDedicatedHost());
            $this->assertTrue($hosts->listedHere('amira'));
            $this->assertTrue($hosts->listedHere('icdl'));
            $this->assertFalse($hosts->listedHere('wm2w'), 'on ' . ($current ?? 'no host'));
            $this->assertSame('https://data.example.test/s/icdl', $hosts->siteUrl('icdl'));
        }
    }

    /**
     * A URL the router built on a name the rules do not know names the
     * site's home host instead; path and query are kept.
     */
    public function testAURLBuiltOnAnUnknownHostMovesToTheSitesHomeHost(): void
    {
        $hosts = new SiteHosts(new FakeSiteUrls(self::HOSTS, ['icdl'], 'data.example.test', '10.0.0.5'));

        $this->assertSame(
            'https://data.example.test/s/amira/item?fulltext_search=x',
            $hosts->onHomeHost('http://10.0.0.5/s/amira/item?fulltext_search=x', 'amira')
        );
        $this->assertSame('https://data.example.test/icdl/item/3', $hosts->onHomeHost('http://10.0.0.5/icdl/item/3', 'icdl'));
        $this->assertSame('https://wm2w.example.test/item/5', $hosts->onHomeHost('https://wm2w.example.test/item/5', 'wm2w'));
        // No site to go by: the primary host.
        $this->assertSame('http://data.example.test/login', $hosts->onHomeHost('http://10.0.0.5/login'));
        // Not absolute: nothing to replace.
        $this->assertSame('/s/amira/item/1', $hosts->onHomeHost('/s/amira/item/1', 'amira'));
    }

    /** The path prefixes of the sites on the host asked, core's `/s/<slug>` aside. */
    public function testThePrefixesOfTheSitesOnThisHost(): void
    {
        $prefixes = static fn (?object $siteUrls): array => (new SiteHosts($siteUrls))->prefixesHere();
        $primary = 'data.example.test';

        $this->assertSame([], $prefixes(null));
        $this->assertSame([], $prefixes(new FakeSiteUrls()), 'the rules are off');
        $this->assertSame([], $prefixes(new FakeSiteUrls(self::HOSTS)), 'the only other address is on another host');
        $this->assertSame(['/amira'], $prefixes(new FakeSiteUrls(self::HOSTS, ['amira', 'wm2w'])), 'WM2W is at the root of its own host');
        $this->assertSame(['/amira'], $prefixes(new FakeSiteUrls(self::HOSTS, ['amira'], $primary, '10.0.0.5')), 'an unknown name is the primary host');
        $this->assertSame([''], $prefixes(new FakeSiteUrls(self::HOSTS, ['amira'], $primary, 'wm2w.example.test')));
        $this->assertSame(['', '/amira'], $prefixes(new FakeSiteUrls(['icdl' => $primary], ['amira'])));
    }

    public function testRobotsTxtListsTheSitemapsOfTheHostItIsServedOn(): void
    {
        $sites = $this->sites();

        $primary = $this->scope($sites, new FakeSiteUrls(self::HOSTS));
        $this->assertSame(['amira', 'icdl'], self::slugs($primary->sitemapSitesHere()));
        $this->assertTrue($primary->servesRootSitemap($sites[1]), 'AMIRA keeps /sitemap.xml on the primary host');
        $this->assertFalse($primary->servesRootSitemap($sites[3]));
        $this->assertTrue($primary->servesRootSitemap($sites[4]), "the root of WM2W's own host");
        $this->assertSame(
            'https://wm2w.example.test/sitemap.xml',
            $primary->sitemapUrl($sites[4], 'https://wm2w.example.test', 'https://wm2w.example.test')
        );

        $own = $this->scope($sites, new FakeSiteUrls(self::HOSTS, [], 'data.example.test', 'wm2w.example.test'));
        $this->assertSame(['wm2w'], self::slugs($own->sitemapSitesHere()));

        // Without the module, every site is listed on every host, as before.
        $none = $this->scope($sites, null);
        $this->assertSame(['amira', 'icdl', 'wm2w'], self::slugs($none->sitemapSitesHere()));
        $this->assertFalse($none->servesRootSitemap($sites[4]));
    }

    /** A site at the root of the primary host takes its `/sitemap.xml` from the default site. */
    public function testASiteAtTheRootOfThePrimaryHostTakesItsRootSitemap(): void
    {
        $sites = $this->sites();
        $scope = $this->scope($sites, new FakeSiteUrls(['icdl' => 'data.example.test']));

        $this->assertTrue($scope->servesRootSitemap($sites[3]));
        $this->assertFalse($scope->servesRootSitemap($sites[1]));
        $this->assertSame(['amira', 'icdl', 'wm2w'], self::slugs($scope->sitemapSitesHere()), 'all three live on the primary host');
    }

    /** @return array<int,SiteRepresentation> */
    private function sites(): array
    {
        return [
            1 => new SiteRepresentation('amira', 'AMIRA', null, [], 1),
            3 => new SiteRepresentation('icdl', 'ICDL', null, [], 3),
            4 => new SiteRepresentation('wm2w', 'WM2W', null, [], 4),
        ];
    }

    /** @param array<int,SiteRepresentation> $sites */
    private function scope(array $sites, ?FakeSiteUrls $siteUrls): SiteScope
    {
        $settings = new Settings();
        $settings->set('default_site', 1);
        $api = $this->createStub(\Omeka\Api\Manager::class);
        $api->method('read')->willReturn(self::response($sites[1]));
        $api->method('search')->willReturn(self::response(array_values($sites)));
        $siteSettings = new SiteSettings();
        foreach ($sites as $id => $site) {
            $siteSettings->set(SiteScope::SETTING_SITEMAP_INCLUDE, '1', $id);
        }
        return new SiteScope(
            new SettingsGate($settings),
            new DefaultSite($api, $settings),
            $siteSettings,
            $api,
            [],
            new SiteHosts($siteUrls),
        );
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

    /**
     * @param list<SiteRepresentation> $sites
     * @return list<string>
     */
    private static function slugs(array $sites): array
    {
        return array_map(static fn (SiteRepresentation $site): string => $site->slug(), $sites);
    }
}
