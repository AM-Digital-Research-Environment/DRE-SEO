<?php
declare(strict_types=1);

namespace DRESeo\Service;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableNotFoundException;

/**
 * Which static pages of two sites are the same page in two languages, read
 * from the relations the Internationalisation module records.
 *
 * As in that module, a page with no recorded relation is paired with the page
 * of the same slug. Unlike there, that page must not be paired already: the
 * alternates of two pages have to name each other, or search engines drop
 * both. Plain SQL that MySQL/MariaDB and SQLite both run; two small queries,
 * since a site has some dozens of pages.
 */
final class PageTranslations
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * For each public page of $siteId, its public counterpart in each of
     * $otherSiteIds that has one.
     *
     * @param list<int> $otherSiteIds
     * @return array<int,array<int,array{id:int,slug:string}>> page id => site id => the page there
     */
    public function counterparts(int $siteId, array $otherSiteIds): array
    {
        if ($otherSiteIds === []) {
            return [];
        }
        $pages = [];
        $bySlug = [];
        $ids = implode(', ', array_map('intval', [$siteId, ...$otherSiteIds]));
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, site_id, slug, is_public FROM site_page WHERE site_id IN (' . $ids . ') ORDER BY id'
        );
        foreach ($rows as $row) {
            $page = [
                'id' => (int) $row['id'],
                'site' => (int) $row['site_id'],
                'slug' => (string) $row['slug'],
                'public' => (bool) $row['is_public'],
            ];
            $pages[$page['id']] = $page;
            $bySlug[$page['site']][$page['slug']] = $page['id'];
        }

        $related = [];
        foreach ($this->relations() as [$one, $other]) {
            if (isset($pages[$one], $pages[$other])) {
                $related[$one][$pages[$other]['site']] = $other;
                $related[$other][$pages[$one]['site']] = $one;
            }
        }

        $counterparts = [];
        foreach ($pages as $page) {
            if ($page['site'] !== $siteId || !$page['public']) {
                continue;
            }
            foreach ($otherSiteIds as $other) {
                $there = $related[$page['id']][$other] ?? null;
                if ($there === null) {
                    $there = $bySlug[$other][$page['slug']] ?? null;
                    if ($there !== null && isset($related[$there][$siteId])) {
                        $there = null;
                    }
                }
                if ($there !== null && $pages[$there]['public']) {
                    $counterparts[$page['id']][$other] = ['id' => $there, 'slug' => $pages[$there]['slug']];
                }
            }
        }
        return $counterparts;
    }

    /** @return list<array{int,int}> */
    private function relations(): array
    {
        try {
            $rows = $this->connection->fetchAllAssociative('SELECT page_id, related_page_id FROM site_page_relation');
        } catch (TableNotFoundException $e) {
            // A version of the module that keeps its relations elsewhere: slugs alone pair the pages.
            return [];
        }
        return array_values(array_map(
            static fn (array $row): array => [(int) $row['page_id'], (int) $row['related_page_id']],
            $rows
        ));
    }
}
