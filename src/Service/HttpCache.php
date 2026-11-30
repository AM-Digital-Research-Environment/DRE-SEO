<?php
declare(strict_types=1);

namespace DRESeo\Service;

/**
 * Cache validators for a generated download: a strong ETag over the body, and
 * whether a conditional request already holds the current copy.
 *
 * The body is the only validator. A citation draws on linked records (an
 * author's name, a series), so correcting one changes the download while the
 * cited item's modification time stays put: a Last-Modified would have a
 * reference manager keep the old text after revalidating.
 */
final class HttpCache
{
    /** How long a shared cache or a browser may reuse a /cite download without asking. */
    public const MAX_AGE = 300;

    public static function etag(string $body): string
    {
        return '"' . substr(hash('sha256', $body), 0, 32) . '"';
    }

    /**
     * Whether the client's copy is current, so a 304 answers the request.
     *
     * @param string|null $ifNoneMatch the request's If-None-Match header value
     */
    public static function notModified(string $etag, ?string $ifNoneMatch): bool
    {
        if ($ifNoneMatch === null || trim($ifNoneMatch) === '') {
            return false;
        }
        foreach (explode(',', $ifNoneMatch) as $candidate) {
            $candidate = trim($candidate);
            if ($candidate === '*' || preg_replace('/^W\//', '', $candidate) === $etag) {
                return true;
            }
        }
        return false;
    }
}
