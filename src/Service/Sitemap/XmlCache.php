<?php
declare(strict_types=1);

namespace DRESeo\Service\Sitemap;

use Laminas\Log\LoggerInterface;

/**
 * The sitemap's TTL file cache (files/dre-seo-cache), with atomic
 * publication, generation invalidation and a per-document build lock.
 *
 * Caching a sitemap is an optimisation, never a correctness requirement, so
 * the failure modes are designed as carefully as the hits:
 *
 * - Generation stamp. clear() writes a fresh random token to `generation`,
 *   and each cached document records, in a `.generation` sidecar, the token
 *   it was built under; a document whose sidecar no longer matches is a miss.
 *   That makes every clear O(1) — repeated clears in one request rewrite one
 *   small file each time, and delete the cached documents only on the first —
 *   and it stops a stale writer: a build that started before a clear
 *   publishes nothing, because the generation it read is no longer current
 *   when it comes to store.
 * - Settling. A content save does not clear: markChanged() records when it
 *   happened, and a document built before that change goes stale only once
 *   the site has gone QUIET_PERIOD seconds without another. A MongoDB2OmekaS
 *   sync re-saves thousands of records, one API request each; clearing on
 *   every save would have the next crawl rebuild the sitemap after each of
 *   them. Settled, the sync is rebuilt once, after it ends — or by the TTL,
 *   if it runs longer than that. A document is as fresh as the moment its
 *   build began reading, kept in a `.fresh` sidecar: a save that lands while
 *   the rows are being read, in a document published a second later, is not
 *   in it, so its file's mtime would hide that change until the TTL.
 * - Build lock. One request at a time rebuilds a document; the others wait
 *   (at most five seconds, then the request fails and the controller answers
 *   503) and then read what it stored, so an expired sitemap under crawler
 *   load is rebuilt once, not by every request at once.
 * - Atomic publication. A document is written to a temporary file and renamed
 *   into place, so no reader sees half of one.
 * - Failure. A build that throws (the database is down) is not cached. A
 *   document of the current generation that expired less than five minutes
 *   ago is served instead, and logged; otherwise the error propagates. A
 *   document that no longer exists (an \OutOfRangeException) always
 *   propagates.
 *
 * A cache directory that cannot be created or written is logged and the
 * document built live: the sitemap still works, only slower.
 */
final class XmlCache
{
    /** Seconds a request waits for another to finish rebuilding a document. */
    private const LOCK_WAIT = 5;

    /** Seconds past its lifetime a document may still stand in for a failed rebuild. */
    private const STALE_GRACE = 300;

    /** Seconds without a recorded change before the change makes older documents stale. */
    public const QUIET_PERIOD = 300;

    /** Whether this request already deleted the documents since it last stored one. */
    private bool $cleared = false;

    public function __construct(
        private readonly ?string $directory,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** @param callable():string $build */
    public function remember(string $key, int $ttl, callable $build, ?int $siteId = null): SitemapDocument
    {
        if ($this->directory === null || $ttl <= 0) {
            return new SitemapDocument($build(), time());
        }
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0775, true) && !is_dir($this->directory)) {
            $this->logger->warn('DRESeo: failed to create the sitemap cache directory.', [
                'cache_dir' => $this->directory,
            ]);
            return new SitemapDocument($build(), time());
        }
        $file = $this->path($key);
        $lock = @fopen($file . '.lock', 'c');
        if ($lock === false) {
            $this->logger->warn('DRESeo: failed to open a sitemap cache lock; generating live output.', [
                'file' => $file . '.lock',
            ]);
            return new SitemapDocument($build(), time());
        }
        try {
            $deadline = microtime(true) + self::LOCK_WAIT;
            while (!flock($lock, LOCK_EX | LOCK_NB)) {
                if (microtime(true) >= $deadline) {
                    throw new \RuntimeException('Sitemap rebuild is already running.');
                }
                usleep(50000);
            }
            $generation = $this->generation($siteId);
            clearstatcache(true, $file);
            $mtime = is_file($file) ? filemtime($file) : false;
            $cached = $mtime !== false ? @file_get_contents($file) : false;
            if ($generation !== $this->generation($siteId) || @file_get_contents($file . '.generation') !== $generation) {
                $cached = false;
            }
            if (
                $cached !== false && $cached !== '' && time() - $mtime < $ttl
                && !$this->settledChangeSince($this->freshAt($file, $mtime), $siteId)
            ) {
                return new SitemapDocument($cached, $mtime);
            }
            // Before the build reads anything: a change from here on may be
            // missing from what it publishes.
            $startedAt = time();
            try {
                $xml = $build();
            } catch (\Throwable $error) {
                // A document that no longer exists (\OutOfRangeException: an
                // items chunk past the last) is not served from an old copy.
                if (
                    !$error instanceof \OutOfRangeException
                    && $cached !== false && $cached !== '' && $mtime !== false
                    && time() - $mtime < $ttl + self::STALE_GRACE && $generation === $this->generation($siteId)
                ) {
                    $this->logger->warn('DRESeo: serving the expired sitemap after a generation failure.', [
                        'file' => $file,
                        'exception' => $error,
                    ]);
                    return new SitemapDocument($cached, $mtime);
                }
                throw $error;
            }
            $this->publish($file, $xml, $generation, $startedAt, $siteId);
            return new SitemapDocument($xml, time());
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Record that a site (or the whole installation when `$siteId` is null)
     * changed, for documents built before now to go stale once it has settled.
     * One small write, so a save of every record in a sync costs nothing more.
     * Failures are logged, not thrown — the save that recorded it must not fail.
     */
    public function markChanged(?int $siteId = null): void
    {
        if ($this->directory === null) {
            return;
        }
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0775, true) && !is_dir($this->directory)) {
            return;
        }
        $target = ($siteId !== null && $siteId > 0)
            ? $this->directory . '/changed-' . $siteId
            : $this->directory . '/changed';
        if (@file_put_contents($target, (string) time(), LOCK_EX) === false) {
            $this->logger->warn('DRESeo: failed to record a sitemap change.', [
                'cache_dir' => $this->directory,
            ]);
        }
    }

    /**
     * Invalidate every cached document (or only one site's documents when
     * `$siteId` is given): a new generation, and on the first clear since this
     * request last stored a document, the documents deleted. Failures are
     * logged, not thrown — a save that triggered the clear must not fail.
     */
    public function clear(?int $siteId = null): void
    {
        if ($this->directory === null || !is_dir($this->directory)) {
            return;
        }
        $guard = $this->lockGeneration();
        if ($guard === null) {
            return;
        }
        try {
            $genFile = ($siteId !== null && $siteId > 0)
                ? $this->directory . '/generation-' . $siteId
                : $this->directory . '/generation';
            if (@file_put_contents($genFile, bin2hex(random_bytes(16))) === false) {
                $this->logger->warn('DRESeo: failed to invalidate the sitemap cache generation.', [
                    'cache_dir' => $this->directory,
                ]);
            }
            if ($siteId !== null && $siteId > 0) {
                $pattern = $this->directory . '/site-' . $siteId . '-*.xml';
                foreach (glob($pattern) ?: [] as $file) {
                    @unlink($file);
                    @unlink($file . '.generation');
                    @unlink($file . '.fresh');
                }
            } elseif (!$this->cleared) {
                $files = glob($this->directory . '/*.xml');
                if ($files === false) {
                    $this->logger->warn('DRESeo: failed to list sitemap cache files.', [
                        'cache_dir' => $this->directory,
                    ]);
                }
                foreach ($files ?: [] as $file) {
                    if (!@unlink($file)) {
                        $this->logger->warn('DRESeo: failed to remove a sitemap cache file.', [
                            'file' => $file,
                        ]);
                    }
                    @unlink($file . '.generation');
                    @unlink($file . '.fresh');
                }
                $this->cleared = true;
            }
        } finally {
            flock($guard, LOCK_UN);
            fclose($guard);
        }
    }

    /**
     * Clear the cache and remove its directory, whatever else is in it
     * (uninstall). A directory left behind is logged: the module is going, but
     * a stale files/dre-seo-cache would be read again by a reinstall.
     */
    public function destroy(): void
    {
        $this->cleared = false;
        $this->clear();
        if ($this->directory === null || !is_dir($this->directory)) {
            return;
        }
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        if (!@rmdir($this->directory)) {
            $this->logger->warn('DRESeo: failed to remove the sitemap cache directory.', [
                'cache_dir' => $this->directory,
            ]);
        }
    }

    /**
     * Store a document built under $generation from data read at $startedAt
     * — unless a clear made another generation current while it was being
     * built, in which case it is already out of date and nothing is stored.
     */
    private function publish(
        string $file,
        string $xml,
        string $generation,
        int $startedAt,
        ?int $siteId = null
    ): void {
        $guard = $this->lockGeneration();
        if ($guard === null) {
            return;
        }
        try {
            if ($generation !== $this->generation($siteId)) {
                return;
            }
            $temporary = @tempnam((string) $this->directory, 'sitemap-');
            if ($temporary === false) {
                $this->logger->warn('DRESeo: failed to write a sitemap cache file.', ['file' => $file]);
                return;
            }
            try {
                if (@file_put_contents($temporary, $xml) === strlen($xml) && @rename($temporary, $file)) {
                    @file_put_contents($file . '.generation', $generation);
                    @file_put_contents($file . '.fresh', (string) $startedAt);
                    $this->cleared = false;
                } else {
                    $this->logger->warn('DRESeo: failed to write a sitemap cache file.', ['file' => $file]);
                }
            } finally {
                if (is_file($temporary)) {
                    @unlink($temporary);
                }
            }
        } finally {
            flock($guard, LOCK_UN);
            fclose($guard);
        }
    }

    /**
     * The lock that orders clears against publications, or null (logged) when
     * it cannot be had.
     *
     * @return resource|null
     */
    private function lockGeneration()
    {
        $guard = @fopen($this->directory . '/generation.lock', 'c');
        if ($guard === false || !flock($guard, LOCK_EX)) {
            if ($guard !== false) {
                fclose($guard);
            }
            $this->logger->warn('DRESeo: failed to lock the sitemap cache generation.', [
                'cache_dir' => $this->directory,
            ]);
            return null;
        }
        return $guard;
    }

    /**
     * Whether a change recorded at or after $builtAt has settled: the site has
     * gone QUIET_PERIOD seconds since the last one. A change in the second the
     * document was built counts, at the cost of at most one extra rebuild.
     */
    private function settledChangeSince(int $builtAt, ?int $siteId = null): bool
    {
        $changed = (int) @file_get_contents($this->directory . '/changed');
        if ($siteId !== null && $siteId > 0) {
            $siteChanged = (int) @file_get_contents($this->directory . '/changed-' . $siteId);
            $changed = max($changed, $siteChanged);
        }
        return $changed > 0 && $changed >= $builtAt && time() - $changed >= self::QUIET_PERIOD;
    }

    /**
     * When the data in a cached document was read: its build's start, or the
     * file's mtime when that is earlier (a document cached before the sidecar
     * existed, or one whose sidecar could not be written).
     */
    private function freshAt(string $file, int $mtime): int
    {
        $startedAt = (int) @file_get_contents($file . '.fresh');
        return $startedAt > 0 ? min($startedAt, $mtime) : $mtime;
    }

    private function generation(?int $siteId = null): string
    {
        $global = (string) @file_get_contents($this->directory . '/generation');
        if ($siteId !== null && $siteId > 0) {
            $siteGen = (string) @file_get_contents($this->directory . '/generation-' . $siteId);
            return $global . ':' . $siteGen;
        }
        return $global;
    }

    private function path(string $key): string
    {
        return $this->directory . '/' . preg_replace('/[^A-Za-z0-9._-]+/', '-', $key) . '.xml';
    }
}
