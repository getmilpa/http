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

namespace Milpa\Http\Url;

/**
 * In-memory single-hop {@see UrlHistoryResolverInterface} mapping historical paths through
 * `contentId` directly to each content item's current canonical path (zero redirect chains or cycles).
 */
final class InMemoryUrlHistoryResolver implements UrlHistoryResolverInterface
{
    /** @var array<string, UrlHistoryRecord> */
    private array $history = [];

    /** @var array<string, string> */
    private array $currentPaths = [];

    /**
     * Registers or updates the current canonical URL path for `($locale, $contentId)`.
     */
    public function setCurrentPath(ContentLocale $locale, string $contentId, string $currentPath): void
    {
        $normalized = UrlHistoryRecord::normalizePath($currentPath);
        $this->currentPaths[$this->contentKey($locale, $contentId)] = $normalized;
    }

    /**
     * Records a historical URL pointing to `$record->contentId`.
     */
    public function recordHistory(UrlHistoryRecord $record): void
    {
        $this->history[$record->path] = $record;
    }

    /**
     * Resolves `$requestPath` in one hop (`path -> contentId -> currentPath`), returning `null`
     * when unknown or when the current path already equals `$requestPath`.
     */
    public function resolveCurrentPath(string $requestPath): ?string
    {
        $normalized = UrlHistoryRecord::normalizePath($requestPath);
        $record = $this->history[$normalized] ?? null;
        if ($record === null) {
            return null;
        }

        $current = $this->currentPaths[$this->contentKey($record->locale, $record->contentId)] ?? null;
        if ($current === null || $current === $normalized) {
            return null;
        }

        return $current;
    }

    /**
     * Returns the composite lookup key for a locale + content identifier pair.
     */
    private function contentKey(ContentLocale $locale, string $contentId): string
    {
        return strtolower($locale->tag) . ':' . $contentId;
    }
}
