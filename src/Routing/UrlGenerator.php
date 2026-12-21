<?php

/**
 * This file is part of Milpa HTTP — the routing and HTTP contracts of the Milpa PHP framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/http
 */

declare(strict_types=1);

namespace Milpa\Http\Routing;

use Milpa\Http\Exceptions\MissingRouteParametersException;
use Milpa\Http\Exceptions\RouteNotFoundException;

/**
 * Resolve a named route against the router's own table to produce an absolute path
 * or a network reference.
 *
 * Until this existed, `UrlGeneratorInterface` had zero implementations and every URL in the framework
 * was a string literal — so a path could be changed in its route declaration and left stale in the
 * three other places that named it, with nothing to notice (greenhouse decisions/0215, F4).
 *
 * The default absolute path works for every route. Host fields are optional there.
 * They belong to the route even when omitted from the result, so supplying a site
 * identifier never sends it to the query string.
 *
 * A network path needs a declared host and all of its fields. The declaration
 * supplies the authority independently of the request that rendered the link.
 * A slash always separates the resolved host from the path, even for a route
 * registered with a relative path (greenhouse decisions/0663).
 *
 * ── SURPLUS PARAMETERS BECOME A QUERY STRING ────────────────────────────────────────────────────
 *
 * The interface says so, and it is the useful half: `generate('post', ['id' => 7, 'page' => 2])` on
 * `/posts/{id}` answers `/posts/7?page=2`. What it never does is guess — a MISSING path parameter is
 * refused by name, because a URL with a literal `{id}` in it is a bug that travels.
 */
final class UrlGenerator implements UrlGeneratorInterface
{
    /** @var array<string, Route> */
    private readonly array $byName;

    /**
     * Index the router's table by route name, once.
     *
     * A route without a name cannot be generated and is skipped rather than refused: naming is
     * optional in {@see Route}, and a table that cannot be indexed would make reverse routing
     * impossible for every app that has one unnamed route.
     */
    public function __construct(Router $router)
    {
        // array_column keeps the last occurrence. Reverse once so registration order wins.
        $this->byName = array_column(array_reverse(array_filter(
            $router->routes(),
            static fn (Route $route): bool => $route->name !== null && $route->name !== '',
        )), null, 'name');
    }

    /**
     * Build the path for a named route, filling its parameters and appending the surplus as a query.
     *
     * @param array<string, string|int> $parameters
     *
     * @throws RouteNotFoundException          when no route is registered under `$name`
     * @throws MissingRouteParametersException when a required path or host parameter has no value
     * @throws \InvalidArgumentException       when a network reference lacks a host or uses a malformed label
     */
    public function generate(string $name, array $parameters = [], UrlReferenceType $referenceType = UrlReferenceType::ABSOLUTE_PATH): string
    {
        $route = $this->byName[$name] ?? throw RouteNotFoundException::forName($name);

        $network = $referenceType === UrlReferenceType::NETWORK_PATH;
        $host = $route->host ?? ($network ? throw new \InvalidArgumentException('A network path requires a route host.') : '');
        $labels = HostPattern::fields($host);
        $fields = HostPattern::fields($route->path);
        $missing = array_values(array_diff($network ? [...$labels, ...$fields] : $fields, array_keys($parameters)));
        if ($missing !== []) {
            throw MissingRouteParametersException::forRoute($name, $missing);
        }

        $path = preg_replace_callback(
            '/\{(\w+)\}/',
            static fn (array $match): string => rawurlencode((string) $parameters[$match[1]]),
            $route->path,
        );
        $query = array_diff_key($parameters, array_flip([...$labels, ...$fields]));
        $url = $network
            ? '//' . HostPattern::render($host, $parameters) . '/' . ltrim((string) $path, '/')
            : (string) $path;

        return $query === [] ? $url : $url . '?' . http_build_query($query);
    }
}
