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
 * Frozen BCP 47 content locale identifier with legacy `'und'` support and URL-prefix helpers.
 *
 * Accepts canonical language tags of the form `language[-Script][-REGION]` (e.g. `es`, `es-MX`,
 * `en-US`, `zh-Hant-TW`, `es-419`) plus `'und'` for legacy undetermined content.
 */
final readonly class ContentLocale
{
    public string $tag;

    /**
     * @throws \InvalidArgumentException when `$tag` is not a valid BCP 47 language tag or `'und'`
     */
    public function __construct(string $tag)
    {
        if (preg_match('/[\x00-\x1f\x7f]/', $tag) === 1) {
            throw new \InvalidArgumentException('Locale tag cannot contain control characters.');
        }

        $trimmed = trim($tag);
        if (strtolower($trimmed) === 'und') {
            $this->tag = 'und';

            return;
        }

        if (preg_match('/^([a-zA-Z]{2,3})(?:-([a-zA-Z]{4}))?(?:-([a-zA-Z]{2}|[0-9]{3}))?$/', $trimmed, $m) !== 1) {
            throw new \InvalidArgumentException('Invalid BCP 47 content locale tag: ' . $tag);
        }

        $canonical = strtolower($m[1]);
        if (($m[2] ?? '') !== '') {
            $canonical .= '-' . ucfirst(strtolower($m[2]));
        }
        if (($m[3] ?? '') !== '') {
            $canonical .= '-' . strtoupper($m[3]);
        }

        $this->tag = $canonical;
    }

    /**
     * Returns the legacy undetermined locale (`'und'`).
     */
    public static function undetermined(): self
    {
        return new self('und');
    }

    /**
     * True when this locale is the legacy undetermined tag (`'und'`).
     */
    public function isUndetermined(): bool
    {
        return $this->tag === 'und';
    }

    /**
     * Returns the lowercase URL path prefix for this locale (e.g. `'/es-mx'`), or `''` for `'und'`.
     */
    public function urlPrefix(): string
    {
        return $this->isUndetermined() ? '' : '/' . strtolower($this->tag);
    }

    /**
     * Embeds this locale's URL prefix before `$path` idempotently (never double-prefixing).
     */
    public function prefixPath(string $path): string
    {
        $normalized = '/' . ltrim($path, '/');
        $prefix = $this->urlPrefix();
        if ($prefix === '') {
            return $normalized;
        }

        $lowerPath = strtolower($normalized);
        if ($lowerPath === $prefix || str_starts_with($lowerPath, $prefix . '/')) {
            return $normalized;
        }

        return $normalized === '/' ? $prefix : $prefix . $normalized;
    }

    /**
     * Extracts a leading locale segment from `$path` when it matches one of `$supported` non-`und` locales.
     *
     * @param list<self> $supported
     *
     * @return array{locale: ?self, path: string}
     */
    public static function extractFromPath(string $path, array $supported): array
    {
        $normalized = '/' . ltrim($path, '/');
        $trimmed = trim($normalized, '/');
        if ($trimmed === '') {
            return ['locale' => null, 'path' => '/'];
        }

        $segments = explode('/', $trimmed);
        $first = strtolower($segments[0]);
        foreach ($supported as $locale) {
            if (!$locale->isUndetermined() && strtolower($locale->tag) === $first) {
                $rest = \array_slice($segments, 1);

                return [
                    'locale' => $locale,
                    'path' => $rest === [] ? '/' : '/' . implode('/', $rest),
                ];
            }
        }

        return ['locale' => null, 'path' => $normalized];
    }
}
