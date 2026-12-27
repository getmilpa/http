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

namespace Milpa\Http\Tests\Caching;

use Milpa\Http\Caching\CachedResponse;
use Milpa\Http\Caching\EtagMiddleware;
use Milpa\Http\Caching\InMemoryResponseCacheStore;
use Milpa\Http\Caching\TaggedResponseCacheMiddleware;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class HttpCachingTest extends TestCase
{
    public function testEtagMiddlewareComputesDeterministicBodyHashAndEmits304(): void
    {
        $factory = new Psr17Factory();
        $middleware = new EtagMiddleware($factory);
        $handler = $this->staticHandler(new Response(
            200,
            [
                'Content-Type' => 'text/html; charset=utf-8',
                'Cache-Control' => 'public, max-age=120',
                'Vary' => 'Accept-Encoding',
            ],
            '<main>hello world</main>',
        ));

        $first = $middleware->process(new ServerRequest('GET', 'https://example.test/hello'), $handler);
        $expectedEtag = CachedResponse::hashBody('<main>hello world</main>');
        self::assertSame(200, $first->getStatusCode());
        self::assertSame($expectedEtag, $first->getHeaderLine('ETag'));

        // Exact strong ETag match → 304
        $conditional = $middleware->process(
            (new ServerRequest('GET', 'https://example.test/hello'))->withHeader('If-None-Match', $expectedEtag),
            $handler,
        );
        self::assertSame(304, $conditional->getStatusCode());
        self::assertSame('', (string) $conditional->getBody());
        self::assertSame($expectedEtag, $conditional->getHeaderLine('ETag'));
        self::assertSame('public, max-age=120', $conditional->getHeaderLine('Cache-Control'));
        self::assertSame('Accept-Encoding', $conditional->getHeaderLine('Vary'));

        // Weak ETag and wildcard match on HEAD → 304
        $weakMatch = $middleware->process(
            (new ServerRequest('HEAD', 'https://example.test/hello'))
                ->withHeader('If-None-Match', '"other", W/' . $expectedEtag),
            $this->staticHandler(new Response(200, ['ETag' => $expectedEtag])),
        );
        self::assertSame(304, $weakMatch->getStatusCode());

        $wildcardMatch = $middleware->process(
            (new ServerRequest('GET', 'https://example.test/hello'))->withHeader('If-None-Match', '*'),
            $handler,
        );
        self::assertSame(304, $wildcardMatch->getStatusCode());

        // Non-matching ETag → 200
        $staleMatch = $middleware->process(
            (new ServerRequest('GET', 'https://example.test/hello'))->withHeader('If-None-Match', '"stale"'),
            $handler,
        );
        self::assertSame(200, $staleMatch->getStatusCode());
    }

    public function testEtagMiddlewareSkipsUnsafePrivateCookieAndAuthenticatedResponses(): void
    {
        $factory = new Psr17Factory();
        $middleware = new EtagMiddleware($factory);
        $publicHandler = $this->staticHandler(new Response(200, ['Cache-Control' => 'public'], 'ok'));

        $post = $middleware->process(new ServerRequest('POST', 'https://example.test/hello'), $publicHandler);
        self::assertSame('', $post->getHeaderLine('ETag'));

        $notFound = $middleware->process(
            new ServerRequest('GET', 'https://example.test/missing'),
            $this->staticHandler(new Response(404, [], 'nope')),
        );
        self::assertSame('', $notFound->getHeaderLine('ETag'));

        $authReq = $middleware->process(
            (new ServerRequest('GET', 'https://example.test/hello'))->withHeader('Authorization', 'Bearer secret'),
            $publicHandler,
        );
        self::assertSame('', $authReq->getHeaderLine('ETag'));

        $setCookie = $middleware->process(
            new ServerRequest('GET', 'https://example.test/hello'),
            $this->staticHandler(new Response(200, ['Set-Cookie' => 'sid=1; HttpOnly'], 'ok')),
        );
        self::assertSame('', $setCookie->getHeaderLine('ETag'));

        $noStore = $middleware->process(
            new ServerRequest('GET', 'https://example.test/hello'),
            $this->staticHandler(new Response(200, ['Cache-Control' => 'no-store, private'], 'ok')),
        );
        self::assertSame('', $noStore->getHeaderLine('ETag'));
    }

    public function testTaggedResponseCacheStoresVerifiesHashServesHit304HeadAndInvalidatesByTag(): void
    {
        $factory = new Psr17Factory();
        $store = new InMemoryResponseCacheStore();
        $middleware = new TaggedResponseCacheMiddleware($store, $factory, $factory);

        $version = 1;
        $originCalls = 0;
        $handler = new class ($version, $originCalls) implements RequestHandlerInterface {
            public function __construct(
                private int &$version,
                private int &$originCalls,
            ) {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->originCalls++;

                return new Response(
                    200,
                    [
                        'Content-Type' => 'text/html; charset=utf-8',
                        'Cache-Control' => 'public, max-age=300',
                        'Vary' => 'Accept-Encoding',
                        'X-Milpa-Cache-Tags' => 'post:7, list:posts, post:7, ',
                    ],
                    '<article>v' . $this->version . '</article>',
                );
            }
        };

        // First GET → MISS, strips internal tags header, caches with SHA-256 ETag
        $first = $middleware->process(new ServerRequest('GET', 'https://example.test/posts/7?b=2&a=1'), $handler);
        $etagV1 = CachedResponse::hashBody('<article>v1</article>');
        self::assertSame(1, $originCalls);
        self::assertSame('MISS', $first->getHeaderLine('X-Milpa-Cache'));
        self::assertSame('', $first->getHeaderLine('X-Milpa-Cache-Tags'));
        self::assertSame($etagV1, $first->getHeaderLine('ETag'));

        // Equivalent reordered query string → HIT without hitting origin
        $hit = $middleware->process(new ServerRequest('GET', 'https://example.test/posts/7?a=1&b=2'), $handler);
        self::assertSame(1, $originCalls);
        self::assertSame('HIT', $hit->getHeaderLine('X-Milpa-Cache'));
        self::assertSame('<article>v1</article>', (string) $hit->getBody());
        self::assertSame($etagV1, $hit->getHeaderLine('ETag'));

        // HEAD on cached entry → HIT with empty body & ETag
        $headHit = $middleware->process(new ServerRequest('HEAD', 'https://example.test/posts/7?a=1&b=2'), $handler);
        self::assertSame(1, $originCalls);
        self::assertSame('HIT', $headHit->getHeaderLine('X-Milpa-Cache'));
        self::assertSame('', (string) $headHit->getBody());
        self::assertSame($etagV1, $headHit->getHeaderLine('ETag'));

        // Conditional If-None-Match on HIT → 304 without origin call
        $hit304 = $middleware->process(
            (new ServerRequest('GET', 'https://example.test/posts/7?a=1&b=2'))->withHeader('If-None-Match', $etagV1),
            $handler,
        );
        self::assertSame(1, $originCalls);
        self::assertSame(304, $hit304->getStatusCode());
        self::assertSame('HIT', $hit304->getHeaderLine('X-Milpa-Cache'));
        self::assertSame('public, max-age=300', $hit304->getHeaderLine('Cache-Control'));

        // Invalidating unknown tag removes 0
        self::assertSame(0, $store->invalidateTags('nonexistent'));

        // Replace entry with fewer tags to verify detachTags cleanup
        $store->put('/posts/7?a=1&b=2', new CachedResponse(
            200,
            ['Cache-Control' => ['public, max-age=300']],
            '<article>v1</article>',
            $etagV1,
            ['post:7'],
        ));
        self::assertSame(0, $store->invalidateTags('list:posts'));

        // Mutate underlying data & invalidate by tag → next request MUST hit origin and return new body hash!
        $version = 2;
        self::assertSame(1, $store->invalidateTags('post:7'));

        $afterInvalidation = $middleware->process(
            (new ServerRequest('GET', 'https://example.test/posts/7?a=1&b=2'))->withHeader('If-None-Match', $etagV1),
            $handler,
        );
        $etagV2 = CachedResponse::hashBody('<article>v2</article>');
        self::assertSame(2, $originCalls);
        self::assertSame(200, $afterInvalidation->getStatusCode());
        self::assertSame('MISS', $afterInvalidation->getHeaderLine('X-Milpa-Cache'));
        self::assertNotSame($etagV1, $etagV2);
        self::assertSame($etagV2, $afterInvalidation->getHeaderLine('ETag'));
        self::assertSame('<article>v2</article>', (string) $afterInvalidation->getBody());

        // Corrupted cached entry fails closed (hash mismatch forces fresh origin fetch!)
        $store->put('/posts/7?a=1&b=2', new CachedResponse(
            200,
            ['Cache-Control' => ['public, max-age=300']],
            '<article>tampered</article>',
            $etagV2,
            ['post:7'],
        ));
        $recovered = $middleware->process(new ServerRequest('GET', 'https://example.test/posts/7?a=1&b=2'), $handler);
        self::assertSame(3, $originCalls);
        self::assertSame('MISS', $recovered->getHeaderLine('X-Milpa-Cache'));
        self::assertSame('<article>v2</article>', (string) $recovered->getBody());

        // Clear store empties entries
        $store->clear();
        self::assertNull($store->get('/posts/7?a=1&b=2'));
    }

    public function testTaggedResponseCacheBypassesAuthCookiesLiveBootNonPublicAndUnsafeMethods(): void
    {
        $factory = new Psr17Factory();
        $store = new InMemoryResponseCacheStore();
        $middleware = new TaggedResponseCacheMiddleware($store, $factory, $factory);

        $public = $this->staticHandler(new Response(200, [
            'Cache-Control' => 'public, max-age=60',
            'X-Milpa-Cache-Tags' => 'page:home',
        ], '<p>public</p>'));

        // Unsafe method, Authorization header, Cookie header → BYPASS
        self::assertSame('BYPASS', $middleware->process(new ServerRequest('POST', 'https://example.test/'), $public)->getHeaderLine('X-Milpa-Cache'));
        self::assertSame('BYPASS', $middleware->process((new ServerRequest('GET', 'https://example.test/'))->withHeader('Authorization', 'Bearer x'), $public)->getHeaderLine('X-Milpa-Cache'));
        self::assertSame('BYPASS', $middleware->process((new ServerRequest('GET', 'https://example.test/'))->withHeader('Cookie', 'sid=1'), $public)->getHeaderLine('X-Milpa-Cache'));
        // Cold HEAD miss does not populate GET cache
        self::assertSame('BYPASS', $middleware->process(new ServerRequest('HEAD', 'https://example.test/head-only'), $public)->getHeaderLine('X-Milpa-Cache'));
        self::assertNull($store->get('/head-only'));

        // Non-200, Set-Cookie, non-public Cache-Control, private/no-store, milpa-live-boot, embedded authorization → BYPASS
        $uncacheable = [
            new Response(404, ['Cache-Control' => 'public, max-age=60'], 'missing'),
            new Response(200, ['Cache-Control' => 'public, max-age=60', 'Set-Cookie' => 'a=1'], 'cookie'),
            new Response(200, ['Cache-Control' => 'max-age=60'], 'not explicitly public'),
            new Response(200, ['Cache-Control' => 'public, no-store'], 'contradictory no-store'),
            new Response(200, ['Cache-Control' => 'public, max-age=60'], '<script id="milpa-live-boot" type="application/json">{}</script>'),
            new Response(200, ['Cache-Control' => 'public, max-age=60'], '{"authorization":"Bearer secret"}'),
        ];

        foreach ($uncacheable as $index => $candidate) {
            $path = '/uncacheable-' . $index;
            $res = $middleware->process(new ServerRequest('GET', 'https://example.test' . $path), $this->staticHandler($candidate));
            self::assertSame('BYPASS', $res->getHeaderLine('X-Milpa-Cache'), 'Case #' . $index . ' must bypass cache.');
            self::assertNull($store->get($path), 'Case #' . $index . ' must not be stored in cache.');
        }
    }

    private function staticHandler(ResponseInterface $response): RequestHandlerInterface
    {
        return new class ($response) implements RequestHandlerInterface {
            public function __construct(private ResponseInterface $response)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return $this->response;
            }
        };
    }
}
