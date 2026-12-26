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

namespace Milpa\Http\Tests\Server;

use Milpa\Http\Routing\MatchStatus;
use Milpa\Http\Routing\Route;
use Milpa\Http\Routing\Router;
use Milpa\Http\Server\IncomingRequestFactory;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class IncomingRequestFactoryTest extends TestCase
{
    /** @param list<string> $hosts */
    #[TestWith(['app.example', ['app.example'], null, true])]
    #[TestWith(['app.example:8080', ['app.example:8080'], 8080, true])]
    #[TestWith(['app.example', ['app.example', 'app.example'], null, false])]
    #[TestWith(['app.example', ['app.example', 'other.example'], null, false])]
    #[TestWith(['app.example', ['other.example'], null, false])]
    public function testTheRouterReceivesExactlyTheHostValuesFromTheServer(string $authority, array $hosts, ?int $port, bool $matches): void
    {
        $request = IncomingRequestFactory::creator(new Psr17Factory())->fromArrays(
            ['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => $authority, 'REQUEST_URI' => '/'],
            ['hOsT' => $hosts, 'Accept' => 'text/plain'],
        );

        self::assertSame($hosts, $request->getHeader('Host'));
        self::assertSame('app.example', $request->getUri()->getHost());
        self::assertSame($port, $request->getUri()->getPort());
        self::assertSame('text/plain', $request->getHeaderLine('Accept'));
        $router = new Router(new Route('/', host: 'app.example'));
        self::assertSame($matches ? MatchStatus::MATCHED : MatchStatus::NOT_FOUND, $router->match($request)->status);
    }

    public function testAnIncomingRequestWithoutAnAuthorityKeepsItsBodyCookiesAndQuery(): void
    {
        $server = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/save?view=short'];
        $request = IncomingRequestFactory::creator(new Psr17Factory())->fromArrays(
            $server,
            ['Content-Type' => 'application/json'],
            cookie: ['lang' => 'en'],
            get: ['view' => 'short'],
            body: '{"value":7}',
        );

        self::assertSame('POST', $request->getMethod());
        self::assertSame($server, $request->getServerParams());
        self::assertFalse($request->hasHeader('Host'));
        self::assertSame('', $request->getUri()->getHost());
        self::assertSame('/save', $request->getUri()->getPath());
        self::assertSame(['lang' => 'en'], $request->getCookieParams());
        self::assertSame(['view' => 'short'], $request->getQueryParams());
        self::assertSame('{"value":7}', (string) $request->getBody());
    }

    public function testGlobalsSupplyTheHostOnceAndForwardFormData(): void
    {
        $original = [$_SERVER, $_GET, $_COOKIE, $_POST, $_FILES];
        try {
            $_SERVER = [
                'REQUEST_METHOD' => 'POST',
                'REQUEST_URI' => '/save',
                'HTTP_HOST' => 'app.example:8080',
                'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            ];
            $_GET = $_COOKIE = $_FILES = [];
            $_POST = ['title' => 'hello'];
            $request = IncomingRequestFactory::creator(new Psr17Factory())->fromGlobals();
            self::assertSame(['app.example:8080'], $request->getHeader('Host'));
            self::assertSame($_POST, $request->getParsedBody());
        } finally {
            [$_SERVER, $_GET, $_COOKIE, $_POST, $_FILES] = $original;
        }
    }

    public function testThePsr17AdapterLeavesAnAbsoluteUriIntactUntilHeadersAreAppended(): void
    {
        $psr17 = new Psr17Factory();
        $uri = $psr17->createUri('https://app.example:9000/');
        $request = (new IncomingRequestFactory($psr17))->createServerRequest('GET', $uri);
        self::assertSame((string) $uri, (string) $request->getUri());
        self::assertSame([], $request->getHeader('Host'));
        $request = $request->withAddedHeader('Host', 'app.example:9000')->withAddedHeader('host', 'app.example:9000');
        self::assertSame(['app.example:9000', 'app.example:9000'], $request->getHeader('Host'));
    }
}
