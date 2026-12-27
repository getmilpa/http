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

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * PSR-15 middleware that resolves historical URLs into single-hop `301 Moved Permanently`
 * redirects strictly when the downstream response is `404` on `GET`/`HEAD` — incurring zero
 * history lookups on `200` and all non-404 responses.
 */
final readonly class UrlHistoryRedirectMiddleware implements MiddlewareInterface
{
    public function __construct(
        private UrlHistoryResolverInterface $resolver,
        private ResponseFactoryInterface $responses,
    ) {
    }

    /**
     * Invokes the URL history resolver strictly on `404` `GET`/`HEAD` responses and returns a
     * safe `301 Moved Permanently` redirect when a distinct canonical path exists.
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request);
        $method = strtoupper($request->getMethod());
        if ($response->getStatusCode() !== 404 || ($method !== 'GET' && $method !== 'HEAD')) {
            return $response;
        }

        $uri = $request->getUri();
        $rawPath = $uri->getPath();
        $target = $this->resolver->resolveCurrentPath($rawPath);
        if ($target === null || preg_match('/[\r\n\x00]/', $target) === 1) {
            return $response;
        }

        $normalizedRequest = UrlHistoryRecord::normalizePath($rawPath);
        $normalizedTarget = UrlHistoryRecord::normalizePath($target);
        if ($normalizedTarget === $normalizedRequest) {
            return $response;
        }

        $query = $uri->getQuery();
        $location = $query !== '' ? $normalizedTarget . '?' . $query : $normalizedTarget;

        return $this->responses->createResponse(301)->withHeader('Location', $location);
    }
}
