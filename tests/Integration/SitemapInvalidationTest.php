<?php
declare(strict_types=1);

namespace DRESeo\Test\Integration;

use DRESeo\Service\Sitemap\XmlCache;
use DRESeo\Service\SitemapGenerator;
use DRESeo\Test\Integration\Double\FixedItem;
use DRESeo\Test\Integration\Double\FixedSite;
use Laminas\EventManager\Event;
use Laminas\EventManager\EventManager;
use Omeka\Api\Adapter\ItemAdapter;
use Omeka\Api\Request;
use Omeka\Api\Response;
use Omeka\Entity\Item;
use Omeka\Entity\ItemSet;
use Omeka\Entity\Media;
use Omeka\Entity\Site;
use Omeka\Entity\SitePage;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A content change marks the cached sitemap changed, so it is rebuilt once
 * saves have settled rather than after the cache lifetime — and not after
 * every save of a sync. Items, item sets and pages are
 * sitemap URLs of their own and are also pinged; media and sites only reshape
 * a sitemap, and are not.
 */
final class SitemapInvalidationTest extends OmekaTestCase
{
    /** @return array<string,array{string,string,class-string}> */
    public static function changes(): array
    {
        $changes = [];
        foreach (['create', 'update', 'delete'] as $operation) {
            $changes['item ' . $operation] = ['Omeka\\Api\\Adapter\\ItemAdapter', $operation, Item::class];
            $changes['item set ' . $operation] = ['Omeka\\Api\\Adapter\\ItemSetAdapter', $operation, ItemSet::class];
            $changes['site page ' . $operation] = ['Omeka\\Api\\Adapter\\SitePageAdapter', $operation, SitePage::class];
            $changes['media ' . $operation] = ['Omeka\\Api\\Adapter\\MediaAdapter', $operation, Media::class];
            $changes['site ' . $operation] = ['Omeka\\Api\\Adapter\\SiteAdapter', $operation, Site::class];
        }
        return $changes;
    }

    /** @param class-string $entityClass */
    #[DataProvider('changes')]
    public function testAChangeRebuildsTheSitemapOnceSavesSettle(string $adapter, string $operation, string $entityClass): void
    {
        $this->cacheTheSitemap();
        $label = sprintf('%s %s', $adapter, $operation);

        $this->fire($adapter, $operation, new $entityClass());

        $this->assertCount(1, $this->cachedFiles(), $label . ' cleared the sitemap outright');
        $this->assertFileExists($this->cacheDir() . '/changed', $label . ' recorded no change');

        // Built before the change, which has now settled: the next crawl rebuilds.
        $built = time() - 1000;
        touch($this->cachedFiles()[0], $built);
        file_put_contents($this->cacheDir() . '/changed', (string) (time() - XmlCache::QUIET_PERIOD));
        $document = $this->services->get(SitemapGenerator::class)->buildIndex('https://example.test', 1, 3600);
        $this->assertGreaterThan($built, $document->lastModified, $label . ' left the sitemap stale');
    }

    /**
     * An item moved from site 1 to site 3 changes both sitemaps: the one it
     * joins and the one that still lists it.
     */
    public function testAnItemMovedBetweenSitesMarksBothSitemapsChanged(): void
    {
        $item = new Item();
        $item->setIsPublic(true);
        $sites = [1 => new FixedSite(1, 'amira')];
        $adapter = $this->createStub(ItemAdapter::class);
        $adapter->method('getRepresentation')->willReturnCallback(
            static function () use (&$sites): FixedItem {
                return new FixedItem(42, 'Moved', true, null, $sites);
            }
        );
        $request = new Request(Request::UPDATE, 'items');
        $trigger = fn (string $name, array $params) => (new EventManager($this->sharedEvents, ['Omeka\\Api\\Adapter\\ItemAdapter']))
            ->triggerEvent(new Event($name, $adapter, ['request' => $request] + $params));

        $trigger('api.hydrate.pre', ['entity' => $item]);
        $this->assertFileDoesNotExist($this->cacheDir() . '/changed-1', 'nothing changes before the save succeeds');
        $sites = [3 => new FixedSite(3, 'icdl')];
        $trigger('api.update.post', ['response' => new Response($item)]);

        $this->assertFileExists($this->cacheDir() . '/changed-3');
        $this->assertFileExists($this->cacheDir() . '/changed-1', 'the site the item left still lists it');
        $this->assertFileDoesNotExist($this->cacheDir() . '/changed', 'no other site is touched');
    }

    public function testNothingIsClearedWhileTheSitemapIsSwitchedOff(): void
    {
        $this->cacheTheSitemap();
        $this->settings->set('dre_seo_sitemap_enabled', '0');

        $this->fire('Omeka\\Api\\Adapter\\ItemAdapter', 'update', new Item());

        $this->assertCount(1, $this->cachedFiles());
        $this->assertFileDoesNotExist($this->cacheDir() . '/changed');
    }

    /** The listeners attach where Omeka's API triggers each type's events. */
    public function testEveryContentTypeWithASitemapInvalidatesIt(): void
    {
        $handlers = function (string $adapter, string $event): array {
            $out = [];
            foreach ($this->sharedEvents->getListeners(['Omeka\\Api\\Adapter\\' . $adapter], $event) as $byPriority) {
                foreach ($byPriority as $listener) {
                    $out[] = is_array($listener) ? $listener[1] : null;
                }
            }
            return $out;
        };
        foreach (['api.create.post', 'api.update.post', 'api.delete.post'] as $event) {
            // Sitemap URLs of their own: invalidate and ping.
            foreach (['ItemAdapter', 'ItemSetAdapter', 'SitePageAdapter'] as $adapter) {
                $this->assertSame(['handleContentChange'], $handlers($adapter, $event), $adapter . ' ' . $event);
            }
            // A site's navigation, homepage and pools reshape the sitemaps,
            // and so would a media's visibility: invalidate only.
            foreach (['MediaAdapter', 'SiteAdapter'] as $adapter) {
                $this->assertSame(['handleSitemapChange'], $handlers($adapter, $event), $adapter . ' ' . $event);
            }
        }
        // The pinged types note, before the change, what the post-event cannot read.
        foreach (['api.hydrate.pre' => 'noteVisibility', 'api.delete.pre' => 'noteDeletion'] as $event => $handler) {
            foreach (['ItemAdapter', 'ItemSetAdapter', 'SitePageAdapter'] as $adapter) {
                $this->assertSame([$handler], $handlers($adapter, $event), $adapter . ' ' . $event);
            }
            foreach (['MediaAdapter', 'SiteAdapter'] as $adapter) {
                $this->assertSame([], $handlers($adapter, $event), $adapter . ' ' . $event);
            }
        }
    }

    private function cacheTheSitemap(): void
    {
        $this->services->get(SitemapGenerator::class)->buildIndex('https://example.test', 1, 3600);
        $this->assertCount(1, $this->cachedFiles(), 'the index was not cached');
    }

    private function cacheDir(): string
    {
        return $this->config['file_store']['local']['base_path'] . '/dre-seo-cache';
    }

    /** @return string[] */
    private function cachedFiles(): array
    {
        return glob($this->cacheDir() . '/*.xml') ?: [];
    }

    /** Trigger the operation's post-event as Omeka's API manager does. */
    private function fire(string $adapter, string $operation, object $entity): void
    {
        $request = new Request($operation, 'items');
        (new EventManager($this->sharedEvents, [$adapter]))->triggerEvent(new Event(
            'api.' . $operation . '.post',
            null,
            ['request' => $request, 'response' => new Response($entity)]
        ));
    }
}
