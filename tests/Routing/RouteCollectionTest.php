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
use Milpa\Http\Routing\Router;
use Milpa\Http\Routing\UrlGenerator;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Server\MiddlewareInterface;

final class RouteCollectionTest extends TestCase
{
    public function testGroupPreservesHandlersAndMethodsAndPrependsOuterMiddleware(): void
    {
        $outer = $this->createStub(MiddlewareInterface::class);
        $inner = $this->createStub(MiddlewareInterface::class);
        $handler = HandlerReference::method(self::class, 'show');
        $methods = [HttpMethod::GET, HttpMethod::POST];
        $child = new Route('//users//0', $methods, 'users', [$inner], $handler);
        $unbound = new Route('health');

        [$first, $second] = Route::group('/api//v1/', [$child, $unbound], [$outer], 'admin.');

        self::assertSame('/api/v1/users/0', $first->path);
        self::assertSame('admin.users', $first->name);
        self::assertSame($methods, $first->methods);
        self::assertSame($handler, $first->handler);
        self::assertSame([$outer, $inner], $first->middleware);
        self::assertSame('/api/v1/health', $second->path);
        self::assertNull($second->name);
        self::assertNull($second->handler);
        self::assertSame([$outer], $second->middleware);
        self::assertSame('//users//0', $child->path);
        self::assertSame('users', $child->name);
        self::assertSame([$inner], $child->middleware);
    }

    public function testCrudRoutesMatchAndGenerateUrlsForTheSixControllerMethods(): void
    {
        $gate = $this->createStub(MiddlewareInterface::class);
        $routes = Route::crud('items/', self::class, [$gate], 'items');
        $router = new Router(...$routes);
        $urls = new UrlGenerator($router);
        $actions = [
            ['index', HttpMethod::GET, '/items'],
            ['store', HttpMethod::POST, '/items'],
            ['show', HttpMethod::GET, '/items/{id}'],
            ['update', HttpMethod::PUT, '/items/{id}'],
            ['patch', HttpMethod::PATCH, '/items/{id}'],
            ['destroy', HttpMethod::DELETE, '/items/{id}'],
        ];

        self::assertCount(6, $routes);
        foreach ($actions as $index => [$action, $method, $path]) {
            $route = $routes[$index];
            self::assertSame($path, $route->path);
            self::assertSame([$method], $route->methods);
            self::assertSame([$gate], $route->middleware);
            self::assertSame('items.' . $action, $route->name);
            self::assertEquals(HandlerReference::method(self::class, $action), $route->handler);
            $params = $path === '/items' ? [] : ['id' => '12'];
            $uri = $urls->generate('items.' . $action, $params);
            $match = $router->match(new ServerRequest($method->value, $uri));
            self::assertSame($route, $match->route);
            self::assertSame($params, $match->parameters);
        }
    }

    public function testNestedGroupsNormalizeRootPathsAndOptionalNamePrefixes(): void
    {
        $root = new Route('/', name: 'root');
        self::assertSame('/', Route::group('/', [$root])[0]->path);
        self::assertSame('root', Route::group('/', [$root])[0]->name);
        self::assertSame([], Route::group('api', []));
        $nested = Route::group('api/', Route::group('/v1/', [$root], namePrefix: 'v1.'), namePrefix: 'api');
        self::assertSame('/api/v1', $nested[0]->path);
        self::assertSame('api.v1.root', $nested[0]->name);
    }

    public function testCrudHandlesTheRootAndCanonicalizesSelectionsBeforeGrouping(): void
    {
        $only = ['destroy', 'show', 'index', 'show'];
        $routes = Route::crud('/', self::class, namePrefix: 'items', only: $only);
        self::assertSame(['/', '/{id}', '/{id}'], array_column($routes, 'path'));
        self::assertSame(['items.index', 'items.show', 'items.destroy'], array_column($routes, 'name'));
        $group = Route::group('/api/items', $routes, namePrefix: 'api');
        self::assertSame('/api/items/42', (new UrlGenerator(new Router(...$group)))->generate('api.items.show', ['id' => '42']));
        self::assertSame([], Route::crud('/items', self::class, only: []));
    }

    public function testAnEmptySelectionCannotHideInvalidMiddleware(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Route::crud('/items', self::class, middleware: [null], only: []);
    }

    public function testOnlyCanRemoveAllWriteRoutes(): void
    {
        $routes = Route::crud('/users', self::class, only: ['index', 'show']);
        self::assertCount(2, $routes);
        self::assertNull($routes[0]->name);
        self::assertSame([], $routes[1]->middleware);
        $router = new Router(...$routes);
        self::assertFalse($router->match(new ServerRequest('DELETE', '/users/1'))->isMatched());
    }

    /** @return iterable<string, array{string, string, ?array<mixed>}> */
    public static function invalidDeclarations(): iterable
    {
        yield 'empty prefix' => ['', self::class, null];
        yield 'blank prefix' => [" \n", self::class, []];
        yield 'blank controller' => ['/users', " \t", []];
        yield 'empty controller' => ['/users', '', null];
        yield 'unknown action in subset' => ['/users', self::class, ['index', 'remove']];
        yield 'action is not a string' => ['/users', self::class, [1]];
        yield 'nested array as action' => ['/users', self::class, [['index']]];
    }

    /** @param ?array<mixed> $only */
    #[DataProvider('invalidDeclarations')]
    public function testInvalidCrudDeclarationFailsClosed(string $prefix, string $controller, ?array $only): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Route::crud($prefix, $controller, only: $only);
    }
}
