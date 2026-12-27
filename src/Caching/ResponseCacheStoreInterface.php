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
 * Storage contract for tag-indexed public HTTP responses.
 */
interface ResponseCacheStoreInterface
{
    /**
     * Retrieves a cached response by canonical request key, or `null` when absent.
     */
    public function get(string $key): ?CachedResponse;

    /**
     * Stores `$entry` under `$key` and indexes all of its declared tags.
     */
    public function put(string $key, CachedResponse $entry): void;

    /**
     * Evicts every cached response carrying any of `$tags` and returns how many entries were removed.
     */
    public function invalidateTags(string ...$tags): int;

    /**
     * Removes every cached response and tag index entry.
     */
    public function clear(): void;
}
