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
 * Frozen URL history entry `{ locale, path, contentId, since }` pointing strictly to a stable
 * content identifier (never to another URL) so redirects stay single-hop and cycle-free.
 */
final readonly class UrlHistoryRecord
{
    public string $path;
    public string $contentId;
    public ?string $translationGroup;

    /**
     * @param ContentLocale $locale           content locale owning this historical path
     * @param string        $path             historical path (normalized with leading `/` and no query/fragment)
     * @param string        $contentId        immutable target content identifier
     * @param int           $since            Unix timestamp when this path became historical (`>= 0`)
     * @param string|null   $translationGroup optional translation group identifier shared across locale siblings
     *
     * @throws \InvalidArgumentException when any field fails structural validation
     */
    public function __construct(
        public ContentLocale $locale,
        string $path,
        string $contentId,
        public int $since,
        ?string $translationGroup = null,
    ) {
        $this->path = self::normalizePath($path);

        if (preg_match('/[\x00-\x1f\x7f]/', $contentId) === 1 || trim($contentId) === '') {
            throw new \InvalidArgumentException('URL history contentId must be a non-empty printable string.');
        }
        $this->contentId = trim($contentId);

        if ($since < 0) {
            throw new \InvalidArgumentException('URL history timestamp since cannot be negative.');
        }

        if ($translationGroup !== null) {
            if (preg_match('/[\x00-\x1f\x7f]/', $translationGroup) === 1 || trim($translationGroup) === '') {
                throw new \InvalidArgumentException('URL history translationGroup must be null or a non-empty printable string.');
            }
            $this->translationGroup = trim($translationGroup);
        } else {
            $this->translationGroup = null;
        }
    }

    /**
     * Normalizes a URL path to a canonical leading-slash form without trailing slash (except `/`).
     *
     * @throws \InvalidArgumentException when `$path` is empty, missing leading `/`, or contains control/query/fragment characters
     */
    public static function normalizePath(string $path): string
    {
        if (preg_match('/[\x00-\x1f\x7f?#]/', $path) === 1 || !str_starts_with($path, '/')) {
            throw new \InvalidArgumentException('URL path must start with "/" and exclude control, query, or fragment characters: ' . $path);
        }

        $trimmed = rtrim($path, '/');

        return $trimmed === '' ? '/' : $trimmed;
    }
}
