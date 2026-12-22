<?php
declare(strict_types=1);

namespace DRESeo\Service;

use Omeka\Settings\SiteSettings;

/**
 * Per-site-page SEO overrides — the manual values an editor sets for static
 * pages. Stored as one JSON map under the site setting `dre_seo_pages`
 * ({pageId: {title, description, image, robots, jsonld}}), so there is no
 * custom database table and uninstall is a single delete. `jsonld` is stored
 * only as `false`, for a page whose JSON-LD the editor switched off.
 *
 * Reads in the public page listener rely on Omeka having already pointed the
 * SiteSettings service at the current site; the admin controller calls
 * setSite() explicitly before reading or writing.
 */
class PageSeoStore
{
    private const KEY = 'dre_seo_pages';
    private const NOINDEX = 'noindex, follow';
    private const ROBOTS_VALUES = ['index, follow', self::NOINDEX];

    public function __construct(private readonly SiteSettings $siteSettings)
    {
    }

    public function setSite(int $siteId): void
    {
        $this->siteSettings->setTargetId($siteId);
    }

    /** @return array<int,array<string,mixed>> */
    public function all(): array
    {
        $value = $this->siteSettings->get(self::KEY, []);
        return is_array($value) ? $value : [];
    }

    /** @return array<string,mixed> */
    public function get(int $pageId): array
    {
        $all = $this->all();
        return isset($all[$pageId]) && is_array($all[$pageId]) ? $all[$pageId] : [];
    }

    /**
     * Whether a page of $siteId is set to noindex, read for that site without
     * moving the shared site-settings target (an API save reads it too).
     */
    public function isNoindex(int $siteId, int $pageId): bool
    {
        $all = $this->siteSettings->get(self::KEY, [], $siteId);
        $overrides = is_array($all) ? ($all[$pageId] ?? null) : null;
        return is_array($overrides) && ($overrides['robots'] ?? null) === self::NOINDEX;
    }

    /**
     * The pages whose indexing override is noindex: those of $siteId, read
     * without moving the shared target, or else those of the current target.
     *
     * @return list<int>
     */
    public function noindexPageIds(?int $siteId = null): array
    {
        $all = $siteId === null ? $this->all() : $this->siteSettings->get(self::KEY, [], $siteId);
        $ids = [];
        foreach (is_array($all) ? $all : [] as $pageId => $overrides) {
            if (is_array($overrides) && ($overrides['robots'] ?? null) === self::NOINDEX) {
                $ids[] = (int) $pageId;
            }
        }
        return $ids;
    }

    /**
     * Save the posted rows for the pages in $pageIds, those the editor may
     * manage now: a row submitted empty removes that page's overrides. A page
     * with no posted row keeps its overrides, whether the table did not list
     * it (one the editor cannot see) or the form predates it (a page created
     * or made visible after the form was opened); replacing the whole map, or
     * reading a missing row as an empty one, would erase them unseen. A row
     * for a page outside $pageIds is ignored.
     *
     * @param array<int|string,mixed> $map     the posted rows, by page id
     * @param int[]                   $pageIds the pages the editor may manage
     */
    public function replacePages(array $map, array $pageIds): void
    {
        $all = $this->all();
        foreach ($pageIds as $pageId) {
            $pageId = (int) $pageId;
            if ($pageId < 1 || !array_key_exists($pageId, $map)) {
                continue;
            }
            $row = $map[$pageId];
            $clean = is_array($row) ? $this->normalize($row) : [];
            if ($clean === []) {
                unset($all[$pageId]);
            } else {
                $all[$pageId] = $clean;
            }
        }
        $this->siteSettings->set(self::KEY, $all);
    }

    /**
     * @param array<string,mixed> $overrides
     * @return array{title?:string,description?:string,image?:int,robots?:string,jsonld?:false}
     */
    private function normalize(array $overrides): array
    {
        $clean = [];
        foreach (['title', 'description'] as $field) {
            $value = $overrides[$field] ?? null;
            if (is_scalar($value)) {
                $value = trim((string) $value);
                if ($value !== '') {
                    $clean[$field] = $value;
                }
            }
        }

        $image = filter_var(
            $overrides['image'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );
        if ($image !== false) {
            $clean['image'] = $image;
        }

        $robots = $overrides['robots'] ?? null;
        if (is_string($robots) && in_array($robots, self::ROBOTS_VALUES, true)) {
            $clean['robots'] = $robots;
        }

        // JSON-LD is on unless switched off; only the exception is stored.
        $jsonLd = $overrides['jsonld'] ?? null;
        if ($jsonLd === false || $jsonLd === 0 || $jsonLd === '0' || $jsonLd === 'off') {
            $clean['jsonld'] = false;
        }

        return $clean;
    }
}
