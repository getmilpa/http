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

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * PSR-15 middleware that attaches deterministic body-hash strong ETags on public `GET`/`HEAD`
 * `200` responses and answers matching `If-None-Match` validators with `304 Not Modified`.
 */
final readonly class EtagMiddleware implements MiddlewareInterface
{
    /** @var list<string> */
    private const array PRESERVED_304_HEADERS = [
        'ETag',
        'Cache-Control',
        'Vary',
        'Expires',
        'Content-Location',
    ];

    public function __construct(
        private ResponseFactoryInterface $responses,
    ) {
    }

    /**
     * Computes or validates an ETag for eligible public responses and emits `304` on match.
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request);
        $method = strtoupper($request->getMethod());
        if (($method !== 'GET' && $method !== 'HEAD') || $response->getStatusCode() !== 200) {
            return $response;
        }

        if (
            $request->hasHeader('Authorization')
            || $response->hasHeader('Set-Cookie')
            || self::isPrivateOrNoStore($response->getHeaderLine('Cache-Control'))
        ) {
            return $response;
        }

        $etag = trim($response->getHeaderLine('ETag'));
        if ($etag === '') {
            $etag = CachedResponse::hashBody((string) $response->getBody());
            $response = $response->withHeader('ETag', $etag);
        }

        if (self::matchesIfNoneMatch($request->getHeaderLine('If-None-Match'), $etag)) {
            $notModified = $this->responses->createResponse(304);
            foreach (self::PRESERVED_304_HEADERS as $header) {
                if ($response->hasHeader($header)) {
                    $notModified = $notModified->withHeader($header, $response->getHeader($header));
                }
            }

            return $notModified;
        }

        return $response;
    }

    /**
     * Weak-compares an `If-None-Match` header list against `$etag` per RFC 9110 §8.8.3.2.
     */
    public static function matchesIfNoneMatch(string $header, string $etag): bool
    {
        $trimmed = trim($header);
        if ($trimmed === '') {
            return false;
        }

        $normalizedTarget = self::stripWeakPrefix($etag);
        foreach (explode(',', $trimmed) as $candidate) {
            $token = trim($candidate);
            if ($token === '*' || hash_equals($normalizedTarget, self::stripWeakPrefix($token))) {
                return true;
            }
        }

        return false;
    }

    /**
     * True when `Cache-Control` forbids shared caching via `no-store` or `private`.
     */
    public static function isPrivateOrNoStore(string $cacheControl): bool
    {
        return preg_match('/(?:^|[,\s])(no-store|private)(?:$|[,\s=])/i', $cacheControl) === 1;
    }

    /**
     * Removes a leading RFC 9110 weak ETag prefix (`W/`).
     */
    private static function stripWeakPrefix(string $etag): string
    {
        return str_starts_with($etag, 'W/') ? substr($etag, 2) : $etag;
    }
}
