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

namespace Milpa\Http;

use Milpa\Http\Routing\HandlerReference;
use Milpa\Http\Routing\HostPattern;
use Milpa\Http\Routing\MatchStatus;
use Milpa\Http\Routing\Route;
use Milpa\Http\Routing\RouteResult;
use Milpa\Http\Routing\Router;
use Milpa\Http\Server\MiddlewarePipeline;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * A PSR-15 application for a route table and directly supplied handlers.
 * Global middleware runs before matching. Route middleware sees the match
 * under RouteResult::ATTRIBUTE, as does the final request handler.
 *
 * @phpstan-type Endpoint RequestHandlerInterface|(callable(ServerRequestInterface, RouteResult): ResponseInterface)
 * @phpstan-type Layers MiddlewareInterface|list<MiddlewareInterface|class-string<MiddlewareInterface>>
 */
final class MicroApp implements RequestHandlerInterface
{
    /** @var list<MiddlewareInterface> */
    private array $middleware = [];

    /** @var list<Route> */
    private array $routes;

    /** @var array<int, Endpoint> Live handlers keyed by the exact immutable route returned by the router. */
    private array $handlers = [];

    private ?Router $router;

    public function __construct(private readonly ResponseFactoryInterface $responses, ?Router $router = null)
    {
        $this->router = $router ?? new Router();
        $this->routes = $this->router->routes();
    }

    /** Return the current immutable route table, rebuilding it only after registration. */
    public function router(): Router
    {
        return $this->router ??= new Router(...$this->routes);
    }

    /** Wrap routing and dispatch in global PSR-15 middleware, first declared outermost. */
    public function use(MiddlewareInterface ...$middleware): self
    {
        array_push($this->middleware, ...array_values($middleware));

        return $this;
    }

    /**
     * Register a GET endpoint with optional route middleware.
     *
     * @param Endpoint $handler
     * @param Layers   $middleware
     */
    public function get(string $path, callable|RequestHandlerInterface $handler, MiddlewareInterface|array $middleware = []): self
    {
        return $this->route(HttpMethod::GET, $path, $handler, $middleware);
    }

    /**
     * Register a POST endpoint with optional route middleware.
     *
     * @param Endpoint $handler
     * @param Layers   $middleware
     */
    public function post(string $path, callable|RequestHandlerInterface $handler, MiddlewareInterface|array $middleware = []): self
    {
        return $this->route(HttpMethod::POST, $path, $handler, $middleware);
    }

    /**
     * Register a PUT endpoint with optional route middleware.
     *
     * @param Endpoint $handler
     * @param Layers   $middleware
     */
    public function put(string $path, callable|RequestHandlerInterface $handler, MiddlewareInterface|array $middleware = []): self
    {
        return $this->route(HttpMethod::PUT, $path, $handler, $middleware);
    }

    /**
     * Register a PATCH endpoint with optional route middleware.
     *
     * @param Endpoint $handler
     * @param Layers   $middleware
     */
    public function patch(string $path, callable|RequestHandlerInterface $handler, MiddlewareInterface|array $middleware = []): self
    {
        return $this->route(HttpMethod::PATCH, $path, $handler, $middleware);
    }

    /**
     * Register a DELETE endpoint with optional route middleware.
     *
     * @param Endpoint $handler
     * @param Layers   $middleware
     */
    public function delete(string $path, callable|RequestHandlerInterface $handler, MiddlewareInterface|array $middleware = []): self
    {
        return $this->route(HttpMethod::DELETE, $path, $handler, $middleware);
    }

    /**
     * Register one or more verbs against the same handler, optionally scoped to a host.
     *
     * @param HttpMethod|string|list<HttpMethod|string> $methods
     * @param Endpoint                                  $handler
     * @param Layers                                    $middleware
     */
    public function route(
        HttpMethod|string|array $methods,
        string $path,
        callable|RequestHandlerInterface $handler,
        MiddlewareInterface|array $middleware = [],
        ?string $name = null,
        ?string $host = null,
    ): self {
        $verbs = \is_array($methods) ? $methods : [$methods];
        if ($verbs === []) {
            throw new \InvalidArgumentException('A route needs at least one HTTP method.');
        }
        $route = new Route(
            $path,
            array_map(static fn (HttpMethod|string $verb): HttpMethod => \is_string($verb) ? HttpMethod::from(strtoupper($verb)) : $verb, $verbs),
            $name,
            \is_array($middleware) ? $middleware : [$middleware],
            host: $host,
        );
        $this->routes[] = $route;
        $this->handlers[spl_object_id($route)] = $handler;
        $this->router = null;

        return $this;
    }

    /**
     * Run global middleware before consulting the router, including for 404 and 405 responses.
     * The answer to a `HEAD` request never carries a body, whichever layer produced it.
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $response = $this->respond($request);

        return strcasecmp($request->getMethod(), 'HEAD') === 0 ? $this->withoutBody($response) : $response;
    }

    /**
     * Keep every header and drop the content (RFC 9110 §9.3.2). A known size becomes the
     * `Content-Length` that `GET` would have, unless the response already declares one.
     */
    private function withoutBody(ResponseInterface $response): ResponseInterface
    {
        $size = $response->getBody()->getSize();
        if ($size > 0 && !$response->hasHeader('Content-Length')) {
            $response = $response->withHeader('Content-Length', (string) $size);
        }

        return $response->withBody($this->responses->createResponse()->getBody());
    }

    private function respond(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->middleware === []) {
            return $this->dispatch($request);
        }

        return MiddlewarePipeline::run($request, $this->middleware, function (ServerRequestInterface $forwarded) use ($request): ResponseInterface {
            // A path rewrite with PSR-7 withUri() can replace the original Host.
            // Check the input only when middleware forwards a different request.
            if ($forwarded !== $request && HostPattern::fromRequest($request) === null) {
                return $this->responses->createResponse(404);
            }

            return $this->dispatch($forwarded);
        });
    }

    private function dispatch(ServerRequestInterface $request): ResponseInterface
    {
        $match = $this->router()->match($request);
        if ($match->status === MatchStatus::METHOD_NOT_ALLOWED) {
            $verbs = array_unique(array_column($match->allowedMethods, 'value'));

            return $this->responses->createResponse(405)->withHeader('Allow', implode(', ', $verbs));
        }
        $route = $match->route;
        if ($route === null) {
            return $this->responses->createResponse(404);
        }

        return MiddlewarePipeline::run(
            $request->withAttribute(RouteResult::ATTRIBUTE, $match),
            $route->middleware,
            function (ServerRequestInterface $request) use ($route, $match): ResponseInterface {
                $handler = $this->handlers[spl_object_id($route)] ?? self::resolve($route->handler);

                return $handler instanceof RequestHandlerInterface
                    ? $handler->handle($request)
                    : $handler($request, $match);
            },
        );
    }

    /**
     * Routes from a supplied router can name static actions or controllers with
     * a no-argument constructor. Register a live handler for other dependencies.
     *
     * @return Endpoint
     */
    private static function resolve(?HandlerReference $reference): callable|RequestHandlerInterface
    {
        if ($reference === null) {
            throw new \LogicException('The matched route has no handler.');
        }
        $class = $reference->controller;
        $action = [$class, $reference->method];
        if (\is_callable($action)) {
            return $action;
        }
        $controller = new $class();
        $action = [$controller, $reference->method];
        if ($controller instanceof RequestHandlerInterface && $reference->method === '__invoke') {
            return $controller;
        }
        if (!\is_callable($action)) {
            throw new \LogicException("Cannot dispatch {$reference}.");
        }

        return $action;
    }
}
