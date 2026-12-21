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

use Psr\Http\Message\ServerRequestInterface;

/**
 * The DNS grammar shared by declarations, request authorities and network references.
 * Labels are ASCII. Placeholder names retain their original case.
 *
 * @internal
 */
final class HostPattern
{
    private const LABEL = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';
    private const AUTHORITY = '/\A(' . self::LABEL . '(?:\.' . self::LABEL . ')*|\[[a-f0-9:.]+\])(?::([0-9]+))?\z/';

    /**
     * Fields in template order, including the inline fields supported by reverse routing.
     *
     * @return list<string>
     */
    public static function fields(string $template): array
    {
        preg_match_all('/\{(\w+)\}/', $template, $fields);

        return $fields[1];
    }

    /**
     * Validate the whole declaration, including a path prefix added after the host was assigned.
     *
     * @throws \InvalidArgumentException for ambiguous names or malformed labels
     */
    public static function normalize(string $host, string $path = ''): string
    {
        $names = self::fields($host);
        if ($names !== array_unique($names) || array_intersect($names, self::fields($path)) !== []) {
            throw new \InvalidArgumentException('Host placeholders must be unique and distinct from path parameters.');
        }

        return implode('.', array_map(
            static fn (string $label): string => preg_match('/\A\{[A-Za-z_][A-Za-z0-9_]*\}\z/', $label) === 1
                ? $label
                : self::label($label),
            explode('.', $host),
        ));
    }

    /**
     * Group and CRUD declarations can omit the scope. Keep each child's own host in that case.
     * Reindex before unpacking because an associative key could be a named argument.
     *
     * @param array<array-key, Route> $routes
     *
     * @return list<Route>
     */
    public static function scope(array $routes, ?string $host): array
    {
        return $host === null ? array_values($routes) : Route::forHost($host, ...array_values($routes));
    }

    /**
     * Validate even an empty scope, then bind the same normalized host to each child.
     *
     * @return \Closure(Route): Route
     */
    public static function binding(string $host): \Closure
    {
        $host = self::normalize($host);

        return static fn (Route $route): Route => match ($route->host) {
            null => $route->withHost($host),
            $host => $route,
            default => throw new \InvalidArgumentException('A route cannot inherit a conflicting host.'),
        };
    }

    /**
     * Render an already validated pattern once the generator has checked for missing keys.
     *
     * @param array<string, string|int> $parameters
     */
    public static function render(string $pattern, array $parameters): string
    {
        return implode('.', array_map(
            static fn (string $label): string => $label[0] === '{'
                ? self::label($parameters[substr($label, 1, -1)])
                : $label,
            explode('.', $pattern),
        ));
    }

    /** Reject a delimiter before it can change the authority, even at the end of a value. */
    private static function label(mixed $value): string
    {
        $label = \is_string($value) || \is_int($value) ? strtolower((string) $value) : '';

        return preg_match('/\A' . self::LABEL . '\z/', $label) === 1
            ? $label
            : throw new \InvalidArgumentException('A host label must be a single ASCII DNS label.');
    }

    /**
     * A missing host or a valid IPv6 literal can reach only unscoped routes.
     * Reject any malformed authority before even a global route can contribute verbs.
     *
     * @return list<string>|null normalized DNS labels, an empty list for unscoped requests, null on failure
     */
    public static function fromRequest(ServerRequestInterface $request): ?array
    {
        $uri = strtolower($request->getUri()->getHost());
        $values = $request->getHeader('Host');
        $present = $request->hasHeader('Host');

        return match (true) {
            \count($values) !== ($present ? 1 : 0),
            $present && !\is_string($values[0] ?? null),
            !self::validPort($request->getUri()->getPort()) => null,
            !$present && $uri === '' => [],
            default => self::parse($present ? strtolower($values[0]) : $uri, $uri),
        };
    }

    /**
     * Only compare complete normalized hosts. The port never participates in route selection.
     *
     * @return list<string>|null
     */
    private static function parse(string $authority, string $uri): ?array
    {
        return match (true) {
            preg_match(self::AUTHORITY, $authority, $match) !== 1 => null,
            $uri !== '' && $uri !== $match[1],
            !self::validPort(isset($match[2]) ? (int) $match[2] : null) => null,
            $match[1][0] === '[' => filter_var(substr($match[1], 1, -1), \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6) ? [] : null,
            default => explode('.', $match[1]),
        };
    }

    /** The grammar has already excluded signs, whitespace and non-decimal digits. */
    private static function validPort(?int $port): bool
    {
        return $port === null || ($port >= 1 && $port <= 65535);
    }
}
