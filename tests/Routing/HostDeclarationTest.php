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
use Milpa\Http\Routing\HandlerReference;
use Milpa\Http\Routing\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Server\MiddlewareInterface;

/** Host declarations are validated before the first request, including empty collections. */
final class HostDeclarationTest extends TestCase
{
    #[Route('/posts/{slug}', host: '{siteId}.BLOGS.Example')]
    public function testAttributesCopiesAndExplicitRebindingPreserveEveryOtherField(): void
    {
        $attribute = (new \ReflectionMethod($this, __FUNCTION__))->getAttributes(Route::class)[0];
        $original = $attribute->newInstance();
        $host = '{siteId}.blogs.example';
        $handler = HandlerReference::action(self::class);
        $gate = $this->createStub(MiddlewareInterface::class);

        self::assertSame($host, $original->host);
        $route = $original->withHandler($handler)->withName('post')->withMiddleware([$gate]);
        self::assertSame($host, $route->host);
        self::assertSame($host, Route::behind([], $route)[0]->host);
        $copy = $route->withHost('Editorial.Cliente.TEST');
        self::assertSame('editorial.cliente.test', $copy->host);
        self::assertSame('/posts/{slug}', $copy->path);
        self::assertSame([HttpMethod::GET], $copy->methods);
        self::assertSame('post', $copy->name);
        self::assertSame([$gate], $copy->middleware);
        self::assertSame($handler, $copy->handler);
        self::assertNull($copy->withHost(null)->host);
        self::assertNull($original->handler);
        self::assertSame($host, $route->host);
    }

    public function testScopesKeepOrderAndDoNotRewritePathsOrAlreadyDeclaredHosts(): void
    {
        $blog = new Route('//posts//', host: '{_Site2}.Example');
        $feed = new Route('/feed.xml');
        $routes = Route::forHost('{_Site2}.EXAMPLE', $blog, $feed);
        self::assertSame(['//posts//', '/feed.xml'], array_column($routes, 'path'));
        self::assertSame(['{_Site2}.example', '{_Site2}.example'], array_column($routes, 'host'));
        self::assertNull($feed->host);
        self::assertSame('{_Site2}.example', Route::group('/v1', [$blog])[0]->host);
        $group = Route::group('/v1', [$blog, $feed], host: '{_Site2}.example');
        self::assertSame(['/v1/posts', '/v1/feed.xml'], array_column($group, 'path'));
        self::assertSame(array_column($routes, 'host'), array_column($group, 'host'));
        self::assertSame([], Route::forHost('localhost'));
        self::assertSame('localhost', Route::group('/', ['host' => $feed], host: 'localhost')[0]->host);
        self::assertSame('0', Route::forHost('0', rss: $feed)[0]->host);
    }

    public function testCrudUsesTheScopeForAllActionsAndSupportsBoundaryLabels(): void
    {
        $host = '0.' . str_repeat('A', 63) . '.a-1.{site}';
        $routes = Route::crud('/posts', self::class, namePrefix: 'posts', host: $host);
        self::assertSame(array_fill(0, 6, strtolower($host)), array_column($routes, 'host'));
        self::assertSame('posts.destroy', $routes[5]->name);
        self::assertSame('/posts/{id}', $routes[5]->path);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidHosts(): iterable
    {
        foreach ([
            '', '.', 'blog.', '.blog', 'a..b', 'https://a.test', 'a:443', 'a/b', 'a\b',
            'a?x', 'a#x', 'a@b', 'a b', "a\n", "a\r\n", "a\0", "a\t", 'a,b',
            '-a', 'a-', 'a_b', 'ñ', '*.example', str_repeat('a', 64), '[::1]',
            '{}', '{1}', '{a-b}', '{x.y}', '{two}{labels}', 'pre{x}', '{x}-post',
            '{x', 'x}', '{site}.{site}', '{slug}.test', "{name}\n",
        ] as $i => $host) {
            yield 'invalid pattern ' . $i => [$host];
        }
    }

    #[DataProvider('invalidHosts')]
    public function testAHostMustHaveDistinctWholeLabelsAndAvoidInlinePathFields(string $host): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Route('/posts/rev-{slug}', host: $host);
    }

    /** @return iterable<string, array{\Closure(): mixed}> */
    public static function invalidCollections(): iterable
    {
        $admin = new Route('/', host: 'admin.test');
        yield 'group conflict' => [static fn () => Route::group('', [$admin], host: 'blog.test')];
        yield 'scope conflict' => [static fn () => Route::forHost('blog.test', $admin)];
        yield 'same literal, different key' => [static fn () => Route::forHost('{x}.test', new Route('/', host: '{X}.test'))];
        yield 'scope path' => [static fn () => Route::forHost('{x}.test', new Route('/{x}'))];
        yield 'prefix' => [static fn () => Route::group('/{site}', [new Route('/', host: '{site}.test')])];
        yield 'item id' => [static fn () => Route::crud('/posts', self::class, host: '{id}.test')];
        yield 'empty scope' => [static fn () => Route::forHost('bad:80')];
        yield 'empty group' => [static fn () => Route::group('/', [], host: 'bad:80')];
        yield 'empty CRUD' => [static fn () => Route::crud('/posts', self::class, only: [], host: 'bad:80')];
    }

    /** @param \Closure(): mixed $declare */
    #[DataProvider('invalidCollections')]
    public function testACollectionCannotHideAConflictOrInvalidHost(\Closure $declare): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $declare();
    }
}
