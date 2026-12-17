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

namespace Milpa\Http\Routing;

use Milpa\Http\HttpMethod;
use Psr\Http\Server\MiddlewareInterface;

/**
 * An immutable route used as a repeatable method attribute and as the match inside a {@see RouteResult}.
 * Middleware runs outermost first. A class name defers construction to the host container.
 * Each configured PSR-15 instance is used as supplied.
 *
 * The `handler` is null only between declaration (an attribute cannot name its own method
 * as a constant expression) and binding: the kernel calls {@see self::withHandler()} once
 * reflection supplies the controller and method. Assert it with {@see self::isBound()}.
 */
#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final readonly class Route
{
    private const CRUD = [
        'index' => [HttpMethod::GET, ''],
        'store' => [HttpMethod::POST, ''],
        'show' => [HttpMethod::GET, '{id}'],
        'update' => [HttpMethod::PUT, '{id}'],
        'patch' => [HttpMethod::PATCH, '{id}'],
        'destroy' => [HttpMethod::DELETE, '{id}'],
    ];

    /** @var non-empty-list<HttpMethod> */
    public array $methods;

    /**
     * Declare a route with one or more HTTP methods and optional PSR-15 middleware.
     *
     * @param HttpMethod|non-empty-list<HttpMethod>                       $methods
     * @param list<class-string<MiddlewareInterface>|MiddlewareInterface> $middleware
     *
     * @throws \InvalidArgumentException for an invalid middleware entry
     */
    public function __construct(
        public string $path,
        HttpMethod|array $methods = HttpMethod::GET,
        public ?string $name = null,
        public array $middleware = [],
        public ?HandlerReference $handler = null,
    ) {
        self::validateMiddleware($middleware);
        $this->methods = \is_array($methods) ? $methods : [$methods];
    }

    /**
     * A `GET` route, its handler named the way a controller is named: `[Controller::class, 'method']`.
     *
     * @param array<mixed> $handler
     */
    public static function get(string $path, array $handler, ?string $name = null): self
    {
        return new self($path, HttpMethod::GET, $name, [], HandlerReference::of($handler));
    }

    /**
     * A `POST` route — the handler is named as in {@see self::get()}.
     *
     * @param array<mixed> $handler
     */
    public static function post(string $path, array $handler, ?string $name = null): self
    {
        return new self($path, HttpMethod::POST, $name, [], HandlerReference::of($handler));
    }

    /**
     * A `PUT` route with a controller and method pair.
     *
     * @param array<mixed> $handler
     */
    public static function put(string $path, array $handler, ?string $name = null): self
    {
        return new self($path, HttpMethod::PUT, $name, [], HandlerReference::of($handler));
    }

    /**
     * A `PATCH` route with a controller and method pair.
     *
     * @param array<mixed> $handler
     */
    public static function patch(string $path, array $handler, ?string $name = null): self
    {
        return new self($path, HttpMethod::PATCH, $name, [], HandlerReference::of($handler));
    }

    /**
     * A `DELETE` route with a controller and method pair.
     *
     * @param array<mixed> $handler
     */
    public static function delete(string $path, array $handler, ?string $name = null): self
    {
        return new self($path, HttpMethod::DELETE, $name, [], HandlerReference::of($handler));
    }

    /**
     * Copy the routes under a common path. Group middleware runs before each child's middleware.
     * A name prefix applies only to named routes and accepts an optional trailing dot.
     *
     * @param list<self>                                                  $routes
     * @param list<class-string<MiddlewareInterface>|MiddlewareInterface> $middleware
     *
     * @return list<self>
     */
    public static function group(string $prefix, array $routes, array $middleware = [], ?string $namePrefix = null): array
    {
        self::validateMiddleware($middleware);
        $group = [];
        foreach ($routes as $route) {
            $group[] = new self(
                self::joinPath($prefix, $route->path),
                $route->methods,
                self::prefixedName($namePrefix, $route->name),
                [...$middleware, ...$route->middleware],
                $route->handler,
            );
        }

        return $group;
    }

    /**
     * Declare collection and item routes in REST order. Each action names its controller method.
     * Pass `only: []` to expose no actions or omit `only` to expose all six.
     *
     * @param class-string                                                $controller
     * @param list<class-string<MiddlewareInterface>|MiddlewareInterface> $middleware
     * @param list<string>|null                                           $only       a subset of index, store, show, update, patch and destroy
     *
     * @return list<self>
     *
     * @throws \InvalidArgumentException for an empty path or controller, an unknown action or invalid middleware
     */
    public static function crud(string $prefix, string $controller, array $middleware = [], ?string $namePrefix = null, ?array $only = null): array
    {
        if (trim($prefix) === '' || trim($controller) === '') {
            throw new \InvalidArgumentException('A CRUD route requires a non-empty prefix and controller.');
        }
        self::validateMiddleware($middleware);
        $actions = $only === null ? self::CRUD : self::selectActions($only);
        $routes = [];
        foreach ($actions as $action => [$method, $path]) {
            $routes[] = new self(
                self::joinPath($prefix, $path),
                $method,
                $namePrefix === null ? null : self::prefixedName($namePrefix, $action),
                $middleware,
                HandlerReference::of([$controller, $action]),
            );
        }

        return $routes;
    }

    /**
     * Validate the complete selection before constructing any route.
     *
     * @param array<mixed> $only
     *
     * @return array<string, array{HttpMethod, string}>
     */
    private static function selectActions(array $only): array
    {
        $selected = [];
        foreach ($only as $action) {
            if (!\is_string($action) || !isset(self::CRUD[$action])) {
                throw new \InvalidArgumentException('Unknown CRUD action. Choose from ' . implode(', ', array_keys(self::CRUD)) . '.');
            }
            $selected[$action] = true;
        }

        return array_intersect_key(self::CRUD, $selected);
    }

    /** Keep literal segments such as `0` while dropping empty segments. */
    private static function joinPath(string $prefix, string $path): string
    {
        $segments = explode('/', $prefix . '/' . $path);

        return '/' . implode('/', array_filter($segments, static fn (string $part): bool => $part !== ''));
    }

    /** Preserve unnamed routes and join named segments with one dot. */
    private static function prefixedName(?string $prefix, ?string $name): ?string
    {
        return $prefix === null || $name === null ? $name : rtrim($prefix, '.') . '.' . $name;
    }

    /**
     * Prepend the same middleware to each route, keeping the existing entries innermost.
     *
     * @param list<class-string<MiddlewareInterface>|MiddlewareInterface> $middleware
     *
     * @return list<self>
     */
    public static function behind(array $middleware, self ...$routes): array
    {
        self::validateMiddleware($middleware);

        return array_map(
            static fn (self $route): self => $route->withMiddleware([...$middleware, ...$route->middleware]),
            array_values($routes),
        );
    }

    /**
     * Return a copy carrying the given per-route middleware, outermost first.
     *
     * @param list<class-string<MiddlewareInterface>|MiddlewareInterface> $middleware
     */
    public function withMiddleware(array $middleware): self
    {
        return new self($this->path, $this->methods, $this->name, $middleware, $this->handler);
    }

    /**
     * Validate declarations without autoloading middleware before the container is ready.
     *
     * @param array<mixed> $middleware
     */
    private static function validateMiddleware(array $middleware): void
    {
        foreach ($middleware as $entry) {
            if (!$entry instanceof MiddlewareInterface && (!\is_string($entry) || trim($entry) === '')) {
                throw new \InvalidArgumentException('Route middleware must be a non-empty class name or a PSR-15 middleware instance.');
            }
        }
    }

    /** Bind the handler discovered by attribute reflection, returning a new instance. */
    public function withHandler(HandlerReference $handler): self
    {
        return new self($this->path, $this->methods, $this->name, $this->middleware, $handler);
    }

    /** Return a copy carrying the given route name. */
    public function withName(string $name): self
    {
        return new self($this->path, $this->methods, $name, $this->middleware, $this->handler);
    }

    /** Whether this route accepts the given HTTP method. */
    public function allows(HttpMethod $method): bool
    {
        return \in_array($method, $this->methods, true);
    }

    /** Whether the handler has been bound (never null once the kernel has processed the route). */
    public function isBound(): bool
    {
        return $this->handler !== null;
    }
}
