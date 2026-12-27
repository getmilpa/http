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
 * Process-local {@see ResponseCacheStoreInterface} maintaining an inverted tag index for O(tagged)
 * invalidation.
 */
final class InMemoryResponseCacheStore implements ResponseCacheStoreInterface
{
    /** @var array<string, CachedResponse> */
    private array $entries = [];

    /** @var array<string, array<string, true>> */
    private array $byTag = [];

    /**
     * Retrieves a cached response by canonical request key, or `null` when absent.
     */
    public function get(string $key): ?CachedResponse
    {
        return $this->entries[$key] ?? null;
    }

    /**
     * Stores `$entry` under `$key`, replacing any prior tag bindings for `$key`.
     */
    public function put(string $key, CachedResponse $entry): void
    {
        if (isset($this->entries[$key])) {
            $this->detachTags($key, $this->entries[$key]->tags);
        }

        $this->entries[$key] = $entry;
        foreach ($entry->tags as $tag) {
            $this->byTag[$tag][$key] = true;
        }
    }

    /**
     * Evicts every cached response carrying any of `$tags` and returns the eviction count.
     */
    public function invalidateTags(string ...$tags): int
    {
        $evictedKeys = [];
        foreach ($tags as $tag) {
            if (!isset($this->byTag[$tag])) {
                continue;
            }
            foreach (array_keys($this->byTag[$tag]) as $key) {
                $evictedKeys[$key] = true;
            }
        }

        $removed = 0;
        foreach (array_keys($evictedKeys) as $key) {
            $entry = $this->entries[$key];
            $this->detachTags($key, $entry->tags);
            unset($this->entries[$key]);
            $removed++;
        }

        return $removed;
    }

    /**
     * Removes every cached response and tag index entry.
     */
    public function clear(): void
    {
        $this->entries = [];
        $this->byTag = [];
    }

    /**
     * Removes `$key` from every listed tag bucket and prunes empty buckets.
     *
     * @param list<string> $tags
     */
    private function detachTags(string $key, array $tags): void
    {
        foreach ($tags as $tag) {
            unset($this->byTag[$tag][$key]);
            if (isset($this->byTag[$tag]) && $this->byTag[$tag] === []) {
                unset($this->byTag[$tag]);
            }
        }
    }
}
