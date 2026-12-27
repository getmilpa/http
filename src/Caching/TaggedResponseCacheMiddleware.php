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
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Fail-closed PSR-15 public response cache indexed by invalidation tags and verified against
 * body SHA-256 hashes.
 *
 * Authenticated requests (`Authorization` or `Cookie`), non-public responses, responses carrying
 * `Set-Cookie`, and HTML bodies containing interactive live boot envelopes (`milpa-live-boot` or
 * embedded authorization fields) are never stored or served from cache.
 */
final readonly class TaggedResponseCacheMiddleware implements MiddlewareInterface
{
    public function __construct(
        private ResponseCacheStoreInterface $store,
        private ResponseFactoryInterface $responses,
        private StreamFactoryInterface $streams,
        private string $tagsHeader = 'X-Milpa-Cache-Tags',
    ) {
    }

    /**
     * Serves verified cached public responses (including conditional `304`), or stores cacheable
     * `GET` `200` origin responses indexed by their declared tags.
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $method = strtoupper($request->getMethod());
        if (
            ($method !== 'GET' && $method !== 'HEAD')
            || $request->hasHeader('Authorization')
            || $request->hasHeader('Cookie')
        ) {
            return $handler->handle($request)
                ->withoutHeader($this->tagsHeader)
                ->withHeader('X-Milpa-Cache', 'BYPASS');
        }

        $key = self::cacheKey($request);
        $cached = $this->store->get($key);
        if ($cached !== null && $cached->matchesBodyHash()) {
            return $this->serveHit($request, $method, $cached);
        }

        $response = $handler->handle($request);
        $tags = self::parseTags($response->getHeaderLine($this->tagsHeader));
        $response = $response->withoutHeader($this->tagsHeader);

        if ($method !== 'GET' || !$this->isCacheable($response, $body = (string) $response->getBody())) {
            return $response->withHeader('X-Milpa-Cache', 'BYPASS');
        }

        $etag = CachedResponse::hashBody($body);
        $response = $response->withHeader('ETag', $etag);
        $this->store->put($key, new CachedResponse(
            status: $response->getStatusCode(),
            headers: array_map(array_values(...), $response->getHeaders()),
            body: $body,
            etag: $etag,
            tags: $tags,
        ));

        return $response->withHeader('X-Milpa-Cache', 'MISS');
    }

    /**
     * Builds a `200` or conditional `304` response from a hash-verified {@see CachedResponse}.
     */
    private function serveHit(ServerRequestInterface $request, string $method, CachedResponse $cached): ResponseInterface
    {
        if (EtagMiddleware::matchesIfNoneMatch($request->getHeaderLine('If-None-Match'), $cached->etag)) {
            $notModified = $this->responses->createResponse(304)
                ->withHeader('ETag', $cached->etag)
                ->withHeader('X-Milpa-Cache', 'HIT');
            foreach (['Cache-Control', 'Vary', 'Expires', 'Content-Location'] as $header) {
                foreach ($cached->headers as $name => $values) {
                    if (strcasecmp($name, $header) === 0) {
                        $notModified = $notModified->withHeader($name, $values);
                    }
                }
            }

            return $notModified;
        }

        $response = $this->responses->createResponse($cached->status);
        foreach ($cached->headers as $name => $values) {
            $response = $response->withHeader($name, $values);
        }

        if ($method === 'GET') {
            $response = $response->withBody($this->streams->createStream($cached->body));
        }

        return $response
            ->withHeader('ETag', $cached->etag)
            ->withHeader('X-Milpa-Cache', 'HIT');
    }

    /**
     * Fail-closed public cacheability check: requires `200`, `Cache-Control: public`, zero
     * `Set-Cookie`, and zero live-boot or embedded authorization payloads in body.
     */
    private function isCacheable(ResponseInterface $response, string $body): bool
    {
        if ($response->getStatusCode() !== 200 || $response->hasHeader('Set-Cookie')) {
            return false;
        }

        $cacheControl = $response->getHeaderLine('Cache-Control');
        if (
            preg_match('/(?:^|[,\s])public(?:$|[,\s])/i', $cacheControl) !== 1
            || EtagMiddleware::isPrivateOrNoStore($cacheControl)
        ) {
            return false;
        }

        if (str_contains($body, 'id="milpa-live-boot"') || stripos($body, '"authorization":') !== false) {
            return false;
        }

        return true;
    }

    /**
     * Produces a canonical cache key from the request path and sorted query string.
     */
    private static function cacheKey(ServerRequestInterface $request): string
    {
        $uri = $request->getUri();
        $path = $uri->getPath();
        $query = $uri->getQuery();
        if ($query === '') {
            return $path;
        }

        $pairs = explode('&', $query);
        sort($pairs, \SORT_STRING);

        return $path . '?' . implode('&', $pairs);
    }

    /**
     * Parses, deduplicates, and sorts comma-separated cache tag names.
     *
     * @return list<string>
     */
    private static function parseTags(string $header): array
    {
        $tags = [];
        foreach (explode(',', $header) as $raw) {
            $tag = trim($raw);
            if ($tag !== '') {
                $tags[] = $tag;
            }
        }

        $unique = array_values(array_unique($tags));
        sort($unique, \SORT_STRING);

        return $unique;
    }
}
