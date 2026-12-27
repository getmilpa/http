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
use Psr\Http\Message\ServerRequestInterface;

/**
 * The family's reference {@see RouterInterface} implementation: exact path segments plus
 * single-segment `{placeholder}` parameters and optional DNS label patterns. A
 * {@see RouteResult} always carries the outcome, exactly as the contract demands.
 *
 * A trailing slash is normalized away before matching (`/posts/` and `/posts` are the same
 * route), and the root path always matches as `/`. Route order matters for the `Allow`
 * header on a method miss. Every matching host and path contributes its verbs
 * to the eventual {@see MatchStatus::METHOD_NOT_ALLOWED}
 * result.
 */
final class Router implements RouterInterface
{
    /** @var list<Route> */
    private readonly array $routes;

    /** @param Route ...$routes the route table, in match priority order */
    public function __construct(Route ...$routes)
    {
        $this->routes = array_values($routes);
    }

    /**
     * The route table this router matches against, in the order it was given.
     *
     * Reverse routing needs to READ the table, and until this existed the table was reachable by
     * nobody: the Kernel builds it, hands it to this constructor, and the only public method was
     * {@see self::match()}. Additive and read-only — the array is already `readonly`, and a caller
     * gets the same immutable value objects the matcher uses, so there is no second table to drift
     * (greenhouse decisions/0215, F4).
     *
     * @return list<Route>
     */
    public function routes(): array
    {
        return $this->routes;
    }

    /**
     * Resolves the request to a typed result — always MATCHED, NOT_FOUND or
     * METHOD_NOT_ALLOWED, never null.
     *
     * `HEAD` asks for what `GET` would answer, without the content (RFC 9110 §9.3.2). A route that
     * names `HEAD` always wins. When none does, the request reaches the route `GET` would reach.
     * `GET` never falls back to `HEAD`, and `allowedMethods` lists only the verbs routes declare.
     */
    public function match(ServerRequestInterface $request): RouteResult
    {
        $labels = HostPattern::fromRequest($request);
        if ($labels === null) {
            return RouteResult::notFound();
        }
        $parts = explode('/', trim(rtrim($request->getUri()->getPath(), '/') ?: '/', '/'));
        $method = HttpMethod::tryFrom(strtoupper($request->getMethod()));
        $result = $this->firstMatch($labels, $parts, $method);

        return $method === HttpMethod::HEAD && \in_array(HttpMethod::GET, $result->allowedMethods, true)
            ? $this->firstMatch($labels, $parts, HttpMethod::GET)
            : $result;
    }

    /**
     * Walk the table once, in priority order, for exactly the given verb.
     *
     * @param list<string> $labels
     * @param list<string> $parts
     */
    private function firstMatch(array $labels, array $parts, ?HttpMethod $method): RouteResult
    {
        $allowedElsewhere = [];

        foreach ($this->routes as $route) {
            $result = $this->matchRoute($route, $labels, $parts, $method);
            if ($result->isMatched()) {
                return $result;
            }
            array_push($allowedElsewhere, ...$result->allowedMethods);
        }

        return $allowedElsewhere === []
            ? RouteResult::notFound()
            : RouteResult::methodNotAllowed($allowedElsewhere);
    }

    /**
     * Resolve one entry independently. Only a method miss contributes to Allow.
     *
     * @param list<string> $labels
     * @param list<string> $parts
     */
    private function matchRoute(Route $route, array $labels, array $parts, ?HttpMethod $method): RouteResult
    {
        $host = $route->host === null ? [] : $this->captures(explode('.', $route->host), $labels);
        $params = $this->captures(explode('/', trim($route->path, '/')), $parts);

        return match (true) {
            $host === null || $params === null => RouteResult::notFound(),
            $method !== null && $route->allows($method) => RouteResult::matched($route, $host + $params),
            default => RouteResult::methodNotAllowed($route->methods),
        };
    }

    /**
     * Matches path segments or host labels at their original positions, extracting
     * `{placeholder}` values along the way.
     *
     * Both grammars use whole fields. The keys on the
     * captures preserve their order, including a repeated placeholder name.
     *
     * @param list<string> $pattern
     * @param list<string> $parts
     *
     * @return array<string, string>|null the extracted parameters on a match
     */
    private function captures(array $pattern, array $parts): ?array
    {
        $fields = preg_grep('/^\{\w+\}$/', $pattern) ?: [];
        if (\count($pattern) !== \count($parts) || array_diff_assoc(array_diff_key($pattern, $fields), $parts) !== []) {
            return null;
        }

        return array_combine(
            array_map(static fn (string $field): string => trim($field, "{}\n"), $fields),
            array_intersect_key($parts, $fields),
        );
    }
}
