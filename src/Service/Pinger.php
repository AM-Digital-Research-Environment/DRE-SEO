<?php
declare(strict_types=1);

namespace DRESeo\Service;

use Laminas\Http\Client as HttpClient;

/**
 * Submits changed URLs to IndexNow (Bing, Yandex and other participating
 * engines) so they are crawled sooner. One POST carries up to 10,000 URLs.
 *
 * Google is deliberately NOT pinged: its sitemap-ping endpoint was retired in
 * 2023, and Google discovers content through the robots.txt `Sitemap:` line and
 * Search Console instead.
 */
class Pinger
{
    private const ENDPOINT = 'https://api.indexnow.org/indexnow';
    private const MAX_URLS = 10000;

    /**
     * @param \Closure():HttpClient $newClient a client of its own for each
     *        submission. Laminas' client has no deep clone: a copy of Omeka's
     *        shared one shares its request and adapter, and this request's
     *        method, body, headers and timeout would leak into the next user.
     */
    public function __construct(private readonly \Closure $newClient)
    {
    }

    /** The submission could not be sent (no response, or nothing to send). */
    public const NOT_SENT = 0;

    /**
     * @param string[] $urls
     * @return int the HTTP status IndexNow answered (200/202 accepted), or
     *             {@see NOT_SENT} when there was nothing to send
     * @throws \Throwable when it could not be sent (DNS, TLS, a timeout), for
     *         the job to log with its reason
     */
    public function submitIndexNow(string $host, string $key, string $keyLocation, array $urls): int
    {
        $urls = array_values(array_unique(array_filter($urls)));
        if (!IndexNowKey::isValid($key) || $urls === []) {
            return self::NOT_SENT;
        }
        $urls = array_slice($urls, 0, self::MAX_URLS);

        $payload = json_encode([
            'host'        => $host,
            'key'         => $key,
            'keyLocation' => $keyLocation,
            'urlList'     => $urls,
        ]);
        if ($payload === false) {
            return self::NOT_SENT;
        }

        $client = ($this->newClient)();
        $client->setUri(self::ENDPOINT);
        $client->setMethod('POST');
        // A redirect is no acceptance: IndexNow answers the POST itself.
        $client->setOptions(['timeout' => 10, 'maxredirects' => 0]);
        $client->setHeaders(['Content-Type' => 'application/json; charset=utf-8']);
        $client->setRawBody($payload);
        return (int) $client->send()->getStatusCode();
    }

    public static function accepted(int $status): bool
    {
        return $status >= 200 && $status < 300;
    }

    /**
     * Whether a failed submission is worth retrying: no answer, a server
     * error, a timeout or rate limiting. Any other 4xx (400 bad request, 403
     * key not valid, 422 URLs not of this host) will fail the same way again.
     */
    public static function retryable(int $status): bool
    {
        return $status === self::NOT_SENT || $status === 408 || $status === 429 || $status >= 500;
    }
}
