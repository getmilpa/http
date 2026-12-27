<?php

/**
 * This file is part of Milpa HTTP — the web tier of the Milpa PHP framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/http
 */

declare(strict_types=1);

namespace Milpa\Http\Caching;

/**
 * Immutable cached HTTP response carrying its body-derived SHA-256 ETag and invalidation tags.
 */
final readonly class CachedResponse
{
    /**
     * @param int                         $status  HTTP status code
     * @param array<string, list<string>> $headers cached response headers
     * @param string                      $body    raw response body bytes
     * @param string                      $etag    quoted SHA-256 ETag computed from `$body`
     * @param list<string>                $tags    invalidation tags bound to this response
     */
    public function __construct(
        public int $status,
        public array $headers,
        public string $body,
        public string $etag,
        public array $tags = [],
    ) {
    }

    /**
     * Verifies that `$this->etag` still matches the SHA-256 digest of `$this->body`.
     */
    public function matchesBodyHash(): bool
    {
        return hash_equals(self::hashBody($this->body), $this->etag);
    }

    /**
     * Computes the canonical quoted SHA-256 ETag for a response body.
     */
    public static function hashBody(string $body): string
    {
        return '"' . hash('sha256', $body) . '"';
    }
}
