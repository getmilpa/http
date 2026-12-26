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

namespace Milpa\Http\Tests;

use Milpa\Http\HttpMethod;
use Milpa\Http\MicroApp;
use Milpa\Http\Routing\HandlerReference;
use Milpa\Http\Routing\Route;
use Milpa\Http\Routing\RouteResult;
use Milpa\Http\Routing\Router;
use Milpa\Http\Server\IncomingRequestFactory;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class MicroAppTest extends TestCase
{
    private MicroApp $app;

    protected function setUp(): void
    {
        $this->app = new MicroApp(new Psr17Factory());
    }

    public function testCallbacksAndPsr15HandlersReceiveTheSameRouteResultAsTheRequest(): void
    {
        $this->app->get('/books/{id}', static function (ServerRequestInterface $request, RouteResult $match): ResponseInterface {
            self::assertSame($match, $request->getAttribute(RouteResult::ATTRIBUTE));

            return new Response(200, [], $match->parameter('id'));
        })->post('/books/{id}', new BookEndpoint());

        $get = new ServerRequest('GET', '/books/42');
        self::assertSame('42', (string) $this->app->handle($get)->getBody());
        self::assertNull($get->getAttribute(RouteResult::ATTRIBUTE));
        $post = $this->app->handle($get->withMethod('POST'));
        self::assertSame(201, $post->getStatusCode());
        self::assertSame('42', $post->getHeaderLine('Book'));
    }

    public function testAllVerbsAndTheAllowHeaderUseTheSameOrderedRouteTable(): void
    {
        $path = '/books';
        $write = static fn (ServerRequestInterface $request): Response => new Response(200, [], $request->getMethod());
        $this->app->put($path, $write)->patch($path, $write)->delete($path, $write)
            ->route([HttpMethod::HEAD, 'patch'], $path, $write)
            ->route('options', $path, $write);

        foreach (['PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS'] as $verb) {
            self::assertSame($verb, (string) $this->app->handle(new ServerRequest($verb, $path))->getBody());
        }
        $miss = $this->app->handle(new ServerRequest('GET', $path));
        self::assertSame(405, $miss->getStatusCode());
        self::assertSame('PUT, PATCH, DELETE, HEAD, OPTIONS', $miss->getHeaderLine('Allow'));
        $unknown = $this->app->handle(new ServerRequest('GET', '/missing'));
        self::assertSame(404, $unknown->getStatusCode());
        self::assertFalse($unknown->hasHeader('Allow'));
    }

    public function testGlobalLayersWrapMatchingAndRouteLayersInDeclarationOrderOnEveryRequest(): void
    {
        $trace = [];
        $layer = static function (string $name, bool $routed) use (&$trace): MiddlewareInterface {
            return new CallbackLayer(static function (ServerRequestInterface $request, RequestHandlerInterface $next) use ($name, $routed, &$trace): ResponseInterface {
                self::assertSame($routed, $request->getAttribute(RouteResult::ATTRIBUTE) instanceof RouteResult);
                $trace[] = '+' . $name;
                $response = $next->handle($request->withAddedHeader('Layers', $name));
                $trace[] = '-' . $name;

                return $response->withAddedHeader('Seen', $name);
            });
        };
        $this->app->use($layer('a', false), $layer('b', false))->use($layer('c', false));
        $this->app->get('/ok', static function (ServerRequestInterface $request) use (&$trace): ResponseInterface {
            $trace[] = 'handler';

            return new Response(200, [], implode('', $request->getHeader('Layers')));
        }, [$layer('d', true), $layer('e', true)]);

        foreach ([1, 2] as $_) {
            $trace = [];
            $response = $this->app->handle(new ServerRequest('GET', '/ok'));
            self::assertSame('abcde', (string) $response->getBody());
            self::assertSame(['e', 'd', 'c', 'b', 'a'], $response->getHeader('Seen'));
            self::assertSame(['+a', '+b', '+c', '+d', '+e', 'handler', '-e', '-d', '-c', '-b', '-a'], $trace);
        }
        foreach ([['POST', '/ok', 405], ['GET', '/other', 404]] as [$method, $path, $status]) {
            $trace = [];
            $response = $this->app->handle(new ServerRequest($method, $path));
            self::assertSame($status, $response->getStatusCode());
            self::assertSame(['+a', '+b', '+c', '-c', '-b', '-a'], $trace);
        }
    }

    public function testGlobalMiddlewareCanReturnWithoutEvenReadingTheRequestUri(): void
    {
        $request = $this->createMock(ServerRequestInterface::class);
        $request->expects(self::never())->method('getUri');
        $early = new Response(301, ['Location' => '/books?lang=en']);
        $this->app->use(
            new CallbackLayer(static fn (): ResponseInterface => $early),
            new CallbackLayer(static fn (): never => self::fail('Later middleware must not run.')),
        );

        self::assertSame($early, $this->app->handle($request));
    }

    public function testPathRewritingPrecedesRoutingAndPreservesTheQuery(): void
    {
        $this->app->use(new CallbackLayer(static function (ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface {
            $uri = $request->getUri();

            return $next->handle($request->withUri($uri->withPath(rtrim($uri->getPath(), '/'))));
        }));
        $this->app->get('/books', static fn (ServerRequestInterface $request): Response => new Response(200, [], (string) $request->getUri()));
        $input = new ServerRequest('GET', 'https://app.example/books/?lang=en');
        self::assertSame('https://app.example/books?lang=en', (string) $this->app->handle($input)->getBody());
        self::assertSame('/books/', $input->getUri()->getPath());
    }

    /** @param list<string> $hosts */
    #[TestWith(['GET', ['app.example', 'app.example']])]
    #[TestWith(['GET', ['other.example']])]
    #[TestWith(['DELETE', ['app.example', 'app.example']])]
    public function testRewritingOnlyThePathCannotHideAnInvalidIncomingHost(string $method, array $hosts): void
    {
        $input = IncomingRequestFactory::creator(new Psr17Factory())->fromArrays(
            ['REQUEST_METHOD' => $method, 'REQUEST_URI' => '/books/', 'HTTP_HOST' => 'app.example'],
            ['Host' => $hosts],
        );
        $this->app->use(new CallbackLayer(static function (ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface {
            // PSR-7 withUri() replaces Host by default, even when only the path changes.
            $rewritten = $request->withUri($request->getUri()->withPath('/books'));
            self::assertSame(['app.example'], $rewritten->getHeader('Host'));

            return $next->handle($rewritten)->withHeader('Visited', 'yes');
        }));
        $this->app->get('/books', static fn (): Response => new Response(200));
        $response = $this->app->handle($input);

        self::assertSame(404, $response->getStatusCode());
        self::assertFalse($response->hasHeader('Allow'));
        self::assertSame('yes', $response->getHeaderLine('Visited'));
        self::assertSame($hosts, $input->getHeader('Host'));
    }

    public function testGlobalMiddlewareCanDispatchTwiceToDifferentRoutesWithoutConsumingTheStack(): void
    {
        $this->app->use(
            new CallbackLayer(static function (ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface {
                $first = $next->handle($request);
                self::assertSame(404, $first->getStatusCode());
                self::assertSame('yes', $first->getHeaderLine('Visited'));

                return $next->handle($request->withUri($request->getUri()->withPath('/books/7')));
            }),
            new VisitedLayer(),
        );
        $this->app->get('/books/{id}', new BookEndpoint());
        $response = $this->app->handle(new ServerRequest('GET', '/retry'));
        self::assertSame('7', $response->getHeaderLine('Book'));
        self::assertSame('yes', $response->getHeaderLine('Visited'));
    }

    public function testRouteMiddlewareCanUseTheMatchedHostAndStopBeforeDispatch(): void
    {
        $guard = new CallbackLayer(static function (ServerRequestInterface $request): ResponseInterface {
            $result = $request->getAttribute(RouteResult::ATTRIBUTE);
            self::assertInstanceOf(RouteResult::class, $result);
            self::assertSame('books', $result->route?->name);

            return new Response(403, [], $result->parameter('tenant'));
        });
        $this->app->route(HttpMethod::GET, '/', static fn (): never => self::fail('Blocked'), $guard, name: 'books', host: '{tenant}.example');
        $request = new ServerRequest('GET', 'https://shop.example/');
        $response = $this->app->handle($request);
        self::assertSame(403, $response->getStatusCode());
        self::assertSame('shop', (string) $response->getBody());
        self::assertSame(404, $this->app->handle($request->withAddedHeader('Host', 'shop.example'))->getStatusCode());
    }

    public function testSuppliedRouterKeepsItsPriorityAndSupportsControllerReferences(): void
    {
        $router = new Router(
            new Route('/books/{id}', middleware: [VisitedLayer::class], handler: HandlerReference::action(BookEndpoint::class)),
            Route::get('/count', [BookEndpoint::class, 'count']),
            Route::get('/total', [BookEndpoint::class, 'total']),
        );
        $app = new MicroApp(new Psr17Factory(), $router);
        self::assertSame($router, $app->router());
        $app->get('/books/42', static fn (): never => self::fail('The first matching route wins.'));
        self::assertCount(3, $router->routes());
        self::assertCount(4, $app->router()->routes());
        self::assertSame($app->router(), $app->router());
        $book = $app->handle(new ServerRequest('GET', '/books/42'));
        self::assertSame('42', $book->getHeaderLine('Book'));
        self::assertSame('yes', $book->getHeaderLine('Visited'));
        self::assertSame('count', (string) $app->handle(new ServerRequest('GET', '/count'))->getBody());
        self::assertSame('total', (string) $app->handle(new ServerRequest('GET', '/total'))->getBody());
    }

    #[TestWith([null])]
    #[TestWith(['missing'])]
    public function testIncompleteRouteDeclarationsAreReportedAsConfigurationErrors(?string $method): void
    {
        $reference = $method !== null ? HandlerReference::method(BookEndpoint::class, $method) : null;
        $app = new MicroApp(new Psr17Factory(), new Router(new Route('/', handler: $reference)));
        $this->expectException(\LogicException::class);
        $app->handle(new ServerRequest('GET', '/'));
    }

    public function testEmptyVerbListsAreRejectedAtRegistration(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->app->route([], '/', new BookEndpoint());
    }
}

final readonly class CallbackLayer implements MiddlewareInterface
{
    /** @param \Closure(ServerRequestInterface, RequestHandlerInterface): ResponseInterface $callback */
    public function __construct(private \Closure $callback)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        return ($this->callback)($request, $handler);
    }
}

final class VisitedLayer implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        return $handler->handle($request)->withHeader('Visited', 'yes');
    }
}

final class BookEndpoint implements RequestHandlerInterface
{
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $match = $request->getAttribute(RouteResult::ATTRIBUTE);

        return new Response(201, ['Book' => $match->parameter('id')]);
    }

    public function count(): ResponseInterface
    {
        return new Response(200, [], 'count');
    }

    public static function total(): ResponseInterface
    {
        return new Response(200, [], 'total');
    }
}
