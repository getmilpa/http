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

namespace Milpa\Http\Tests\Routing;

use Milpa\Http\HttpMethod;
use Milpa\Http\Routing\MatchStatus;
use Milpa\Http\Routing\Route;
use Milpa\Http\Routing\Router;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UriInterface;

/** Routing decisions depend only on the PSR-7 host, path and method. */
final class HostRoutingTest extends TestCase
{
    public function testUriHeaderAndPortNormalizationPreserveTheCaseOfNamesAndPathValues(): void
    {
        $route = new Route('/posts/{slug}', host: '{Region}.{siteId}.Blogs.Example');
        $router = new Router($route);
        $relative = new ServerRequest('GET', '/posts/AbC/');
        $absolute = new ServerRequest('GET', 'https://mx.Tech.blogs.example/posts/AbC?preview=1');

        foreach ([
            $relative->withHeader('host', 'Mx.TECH.BLOGS.EXAMPLE:1'),
            $absolute->withoutHeader('Host'),
            $absolute->withHeader('Host', 'MX.Tech.blogs.example:65535'),
        ] as $request) {
            $result = $router->match($request);
            self::assertSame($route, $result->route);
            self::assertSame(['Region' => 'mx', 'siteId' => 'tech', 'slug' => 'AbC'], $result->parameters);
            self::assertSame('tech', $result->parameter('siteId'));
        }
        foreach (['tech.blogs.example', 'a.b.c.blogs.example', 'mx.tech.blogs.example.other'] as $host) {
            self::assertSame(MatchStatus::NOT_FOUND, $router->match($relative->withHeader('Host', $host))->status);
        }
    }

    public function testOnlyMatchingHostsContributeToAllowEvenForUnknownMethods(): void
    {
        $admin = new Route('/admin/posts', HttpMethod::POST, host: 'admin.blogs.example');
        $router = new Router($admin, new Route('/admin/posts', HttpMethod::DELETE, host: 'editorial.cliente.test'));
        $request = new ServerRequest('GET', '/admin/posts');
        $foreign = $router->match($request->withHeader('Host', 'tech.blogs.example'));
        self::assertSame(MatchStatus::NOT_FOUND, $foreign->status);
        self::assertSame([], $foreign->allowedMethods);
        self::assertSame(MatchStatus::NOT_FOUND, $router->match($request)->status);
        self::assertSame(MatchStatus::NOT_FOUND, $router->match($request->withMethod('POST')->withHeader('Host', 'tech.blogs.example'))->status);
        $local = $request->withHeader('Host', 'ADMIN.BLOGS.EXAMPLE');
        self::assertSame(MatchStatus::METHOD_NOT_ALLOWED, $router->match($local)->status);
        self::assertSame([HttpMethod::POST], $router->match($local)->allowedMethods);
        self::assertSame([HttpMethod::POST], $router->match($local->withMethod('CUSTOM'))->allowedMethods);
        self::assertSame($admin, $router->match($local->withMethod('POST'))->route);
    }

    public function testAMissingHostNeverFillsASlotAndForwardingHeadersGrantNoAuthority(): void
    {
        $agnostic = new Route('/hello');
        $admin = new Route('/hello', host: 'admin.test');
        $router = new Router($admin, new Route('/hello', host: '{site}'), $agnostic);
        $request = new ServerRequest('GET', '/hello');
        self::assertSame($agnostic, $router->match($request)->route);
        $spoof = $request->withHeader('X-Forwarded-Host', 'admin.test')->withHeader('Forwarded', 'host=admin.test');
        self::assertSame($agnostic, $router->match($spoof)->route);
        self::assertSame($agnostic, $router->match($spoof->withHeader('Host', 'blog.test'))->route);
        self::assertSame($agnostic, $router->match($request->withHeader('Host', '[::1]:8080'))->route);
        self::assertSame($admin, $router->match($spoof->withHeader('Host', 'admin.test'))->route);
        self::assertSame($agnostic, (new Router($agnostic, $admin))->match($request->withHeader('Host', 'admin.test'))->route);
    }

    public function testARepeatedHeaderOrDisagreementWithTheUriInvalidatesTheWholeTable(): void
    {
        $router = new Router(new Route('/', host: 'admin.test'), new Route('/'));
        $request = new ServerRequest('GET', 'https://admin.test/');
        foreach ([
            $request->withAddedHeader('hOsT', 'admin.test'),
            $request->withAddedHeader('HOST', 'other.test'),
            $request->withHeader('Host', 'other.test'),
            $request->withHeader('Host', 'admin.test, admin.test'),
        ] as $invalid) {
            self::assertSame(MatchStatus::NOT_FOUND, $router->match($invalid)->status);
            self::assertSame([], $router->match($invalid->withMethod('POST'))->allowedMethods);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function malformedAuthorities(): iterable
    {
        foreach ([
            '', 'a,b', 'a, b', 'a@b', 'a/b', 'a\b', 'a?b', 'a#b', 'a b', ' a', 'a ',
            "a\0b", "\tb", "a\n", "a\r\nb", "a\x7f", 'a:0', 'a:', 'a:+1', 'a:-1', 'a:65536',
            'a:80:90', 'a:one', 'a:80/', 'a:9999999999999999999999999', '::1', '[bad]', '[::1]:0',
            '.a', 'a.', 'a..b', 'a_b', '-a', 'a-', 'á', '%61', '{a}', str_repeat('a', 64),
        ] as $i => $host) {
            yield 'bad authority ' . $i => [$host];
        }
    }

    #[DataProvider('malformedAuthorities')]
    public function testEvenAnAgnosticRouteRejectsMalformedHostBytesBeforeMatchingTheMethod(string $value): void
    {
        // Use the PSR boundary directly. Some message constructors trim or reject these bytes first.
        $router = new Router(new Route('/'), new Route('/', host: '{site}'));
        $invalid = $this->request([$value], '');
        self::assertSame(MatchStatus::NOT_FOUND, $router->match($invalid)->status);
        self::assertSame([], $router->match($invalid)->parameters);
        if ($value !== '') {
            self::assertSame(MatchStatus::NOT_FOUND, $router->match($this->request([], $value))->status);
        }
    }

    public function testAnEmptyPresentHeaderAndAnOutOfRangeUriPortAreRejected(): void
    {
        $router = new Router(new Route('/'));
        self::assertSame(MatchStatus::NOT_FOUND, $router->match($this->request([], 'a', present: true))->status);
        self::assertSame(MatchStatus::NOT_FOUND, $router->match($this->request(['a'], 'a', present: false))->status);
        self::assertSame(MatchStatus::NOT_FOUND, $router->match($this->request([42], ''))->status);
        self::assertSame(MatchStatus::NOT_FOUND, $router->match($this->request([''], 'a'))->status);
        self::assertSame(MatchStatus::NOT_FOUND, $router->match($this->request([], 'a', port: 0))->status);
        self::assertSame(MatchStatus::NOT_FOUND, $router->match($this->request(['a'], 'a', port: 65536))->status);
    }

    /** @param list<mixed> $values */
    private function request(array $values, string $host, ?int $port = null, ?bool $present = null): ServerRequestInterface
    {
        $uri = $this->createStub(UriInterface::class);
        $uri->method('getHost')->willReturn($host);
        $uri->method('getPort')->willReturn($port);
        $uri->method('getPath')->willReturn('/');
        $request = $this->createStub(ServerRequestInterface::class);
        $request->method('getUri')->willReturn($uri);
        $request->method('getHeader')->willReturn($values);
        $request->method('hasHeader')->willReturn($present ?? $values !== []);
        $request->method('getMethod')->willReturn('GET');

        return $request;
    }
}
