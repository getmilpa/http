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

namespace Milpa\Http\Server;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * An immutable PSR-15 continuation. Every delegation starts at the same next
 * layer, even when middleware retries or the application serves another request.
 *
 * @internal
 */
final readonly class MiddlewarePipeline implements RequestHandlerInterface
{
    /** @param \Closure(ServerRequestInterface): ResponseInterface $next */
    private function __construct(private \Closure $next)
    {
    }

    /**
     * Wrap a terminal handler in declaration order. Resolve middleware classes
     * from a supplied router only when their layer is reached.
     *
     * @param list<MiddlewareInterface|class-string<MiddlewareInterface>> $middleware
     * @param \Closure(ServerRequestInterface): ResponseInterface         $dispatch
     */
    public static function run(ServerRequestInterface $request, array $middleware, \Closure $dispatch): ResponseInterface
    {
        foreach (array_reverse($middleware) as $entry) {
            $next = new self($dispatch);
            $dispatch = static function (ServerRequestInterface $request) use ($entry, $next): ResponseInterface {
                $layer = \is_string($entry) ? new $entry() : $entry;

                return $layer->process($request, $next);
            };
        }

        return $dispatch($request);
    }

    /** Delegate the request supplied by the current middleware. */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return ($this->next)($request);
    }
}
