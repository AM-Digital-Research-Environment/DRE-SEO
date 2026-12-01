<?php
declare(strict_types=1);

namespace DRESeo\Service;

use DRESeo\Job\PingSearchEngines;
use Laminas\Log\LoggerInterface;
use Omeka\Job\Dispatcher;

/**
 * IndexNow dispatch policy over the durable outbox: whether pinging is
 * configured, how often a save may start a drain job, the batch size a job
 * leases, and when a drain takes its URLs for a bulk change that is left to
 * the sitemap. The outbox itself (dedupe, leases, retries) is
 * {@see PingRepository}; the five-minute cron drains it independently of
 * saves (scripts/drain-indexnow.php), and the save-triggered job is the
 * fallback for an installation without the cron.
 */
final class PingQueue
{
    /** URLs leased per job. */
    public const CAP = 200;

    /**
     * More URLs waiting for their first submission than this, and a drain
     * takes them for a bulk change rather than editing, and sends none.
     *
     * Drains come five minutes apart (the cron) or, without it, with a save
     * at least a quarter hour after the last dispatch. Editors working by hand do not change more
     * public records than one drain sends in that time; a MongoDB2OmekaS
     * sync re-saves thousands through the API, most of them unchanged.
     * IndexNow is for URLs whose content changed, and every record a sync
     * touches is in the sitemap, rebuilt once the sync has settled. The
     * figure is one drain's batch, which is also the flood cap at which 0.15
     * and earlier skipped a ping.
     */
    public const BULK_THRESHOLD = self::CAP;

    /** How often (seconds) a save may dispatch a drain job. */
    private const DISPATCH_INTERVAL = 900;

    private const LAST_DISPATCH = 'dre_seo_ping_last';

    public function __construct(
        private readonly SettingsGate $settings,
        private readonly Dispatcher $dispatcher,
        private readonly PingOutboxInterface $outbox,
        private readonly LoggerInterface $logger,
        private readonly ?\Closure $clock = null,
    ) {
    }

    /**
     * Pinging is configured: switched on *and* carrying a well-formed
     * ownership key, on a site that is not kept out of the index as a whole.
     * A malformed key can never be verified (its /{key}.txt is not served), so
     * queueing under one would only fill the outbox with work that fails; the
     * dashboard flags such a key instead. Under the staging switch nothing is
     * queued or sent: a copy of production settings would otherwise submit
     * the staging host's URLs while its robots.txt says `Disallow: /`.
     */
    public function isEnabled(): bool
    {
        return $this->settings->isOn('dre_seo_ping_enabled')
            && !$this->isStaging()
            && IndexNowKey::isValid($this->key());
    }

    /** Whether the whole site is kept out of the index (the staging switch). */
    public function isStaging(): bool
    {
        return $this->settings->isOn('dre_seo_noindex_site');
    }

    /** The IndexNow ownership key, or '' when unset. */
    public function key(): string
    {
        return $this->settings->text('dre_seo_indexnow_key');
    }

    /** Queue a URL for submission. */
    public function push(string $url): void
    {
        $this->outbox->push($url);
    }

    /**
     * Dispatch a drain job if the throttle window has elapsed, so a burst of
     * saves starts one job rather than one each. The window is stamped only
     * after a successful dispatch, so a failed one does not burn it; the
     * failure is logged, not thrown, because SEO bookkeeping must never break
     * the save that triggered it — and the URL is in the outbox either way.
     */
    public function dispatchIfDue(): void
    {
        $now = $this->now();
        if ($now - $this->settings->int(self::LAST_DISPATCH) < self::DISPATCH_INTERVAL) {
            return;
        }
        try {
            $this->dispatcher->dispatch(PingSearchEngines::class);
            $this->settings->set(self::LAST_DISPATCH, $now);
        } catch (\Throwable $e) {
            $this->logger->err('DRESeo: failed to dispatch the IndexNow job.', [
                'exception' => $e,
            ]);
        }
    }

    /**
     * Record that the cron drain ran, which closes the save-triggered
     * dispatch window: while the cron runs every five minutes, a save never
     * starts a job of its own. Otherwise the first save of a sync, finding the
     * window open, would drain its first few URLs before enough had arrived
     * for the bulk-change guard to recognise a sync.
     */
    public function recordDrain(): void
    {
        $this->settings->set(self::LAST_DISPATCH, $this->now());
    }

    /**
     * Settle a bulk change without sending it: when more URLs wait for their
     * first submission than {@see BULK_THRESHOLD}, acknowledge them all as
     * handled. URLs being retried, or re-queued after failing, were each
     * submitted before as part of an incremental batch, so they are neither
     * counted nor removed, and go out as usual.
     *
     * @return int how many URLs were discarded; 0 when the change is not bulk
     */
    public function discardBulk(): int
    {
        if ($this->outbox->countUnsent() <= self::BULK_THRESHOLD) {
            return 0;
        }
        return $this->outbox->discardUnsent();
    }

    /**
     * Lease the next batch.
     *
     * @return array<int,array<string,mixed>>
     */
    public function claim(): array
    {
        return $this->outbox->claim(self::CAP);
    }

    /** @param array<int,array<string,mixed>> $rows */
    public function finish(array $rows, PingOutcome $outcome): void
    {
        $this->outbox->finish($rows, $outcome);
    }

    private function now(): int
    {
        return $this->clock ? (int) ($this->clock)() : time();
    }
}
