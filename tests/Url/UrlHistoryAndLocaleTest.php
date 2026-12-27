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

namespace Milpa\Http\Tests\Url;

use Milpa\Http\Url\ContentLocale;
use Milpa\Http\Url\InMemoryUrlHistoryResolver;
use Milpa\Http\Url\UrlHistoryRecord;
use Milpa\Http\Url\UrlHistoryRedirectMiddleware;
use Milpa\Http\Url\UrlHistoryResolverInterface;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class UrlHistoryAndLocaleTest extends TestCase
{
    public function testContentLocaleCanonicalizesBcp47LegacyUndAndUrlPrefixes(): void
    {
        $esMx = new ContentLocale('ES-mx');
        self::assertSame('es-MX', $esMx->tag);
        self::assertFalse($esMx->isUndetermined());
        self::assertSame('/es-mx', $esMx->urlPrefix());
        self::assertSame('/es-mx/posts/hola', $esMx->prefixPath('/posts/hola'));
        self::assertSame('/es-mx/posts/hola', $esMx->prefixPath('/es-mx/posts/hola'));
        self::assertSame('/es-mx', $esMx->prefixPath('/'));

        $zh = new ContentLocale('zh-hant-tw');
        self::assertSame('zh-Hant-TW', $zh->tag);
        self::assertSame('/zh-hant-tw', $zh->urlPrefix());

        $latam = new ContentLocale('es-419');
        self::assertSame('es-419', $latam->tag);

        $und = ContentLocale::undetermined();
        self::assertSame('und', $und->tag);
        self::assertTrue($und->isUndetermined());
        self::assertSame('', $und->urlPrefix());
        self::assertSame('/posts/legacy', $und->prefixPath('/posts/legacy'));

        $supported = [$esMx, new ContentLocale('en'), $und];
        $extracted = ContentLocale::extractFromPath('/es-mx/posts/hola', $supported);
        self::assertSame('es-MX', $extracted['locale']?->tag);
        self::assertSame('/posts/hola', $extracted['path']);

        $localeRoot = ContentLocale::extractFromPath('/en', $supported);
        self::assertSame('en', $localeRoot['locale']?->tag);
        self::assertSame('/', $localeRoot['path']);

        $rootOnly = ContentLocale::extractFromPath('/', $supported);
        self::assertNull($rootOnly['locale']);
        self::assertSame('/', $rootOnly['path']);

        $unmatched = ContentLocale::extractFromPath('/fr/bonjour', $supported);
        self::assertNull($unmatched['locale']);
        self::assertSame('/fr/bonjour', $unmatched['path']);

        $invalidTags = ['', 'e', 'es_MX', 'es-1234', "es\n", '123'];
        foreach ($invalidTags as $bad) {
            try {
                new ContentLocale($bad);
                self::fail('Expected invalid locale tag to fail: ' . $bad);
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testUrlHistoryRecordValidatesFieldsAndResolvesSingleHopWithoutChainsOrCycles(): void
    {
        $esMx = new ContentLocale('es-MX');
        $resolver = new InMemoryUrlHistoryResolver();
        $resolver->setCurrentPath($esMx, 'post-42', '/es-mx/posts/final-slug');

        // Multiple historical renames all point straight to contentId 'post-42' → 1 hop every time
        $r1 = new UrlHistoryRecord($esMx, '/es-mx/posts/first-slug/', 'post-42', 1700000000, 'grp-42');
        $r2 = new UrlHistoryRecord($esMx, '/es-mx/posts/second-slug', 'post-42', 1700000100, 'grp-42');
        $rSelf = new UrlHistoryRecord($esMx, '/es-mx/posts/final-slug', 'post-42', 1700000200);
        $rOrphan = new UrlHistoryRecord($esMx, '/es-mx/posts/deleted', 'post-99', 1700000300);
        $rootRecord = new UrlHistoryRecord(ContentLocale::undetermined(), '/', 'home', 0);

        self::assertSame('/es-mx/posts/first-slug', $r1->path);
        self::assertSame('grp-42', $r1->translationGroup);
        self::assertNull($rSelf->translationGroup);
        self::assertSame('/', $rootRecord->path);

        $resolver->recordHistory($r1);
        $resolver->recordHistory($r2);
        $resolver->recordHistory($rSelf);
        $resolver->recordHistory($rOrphan);

        self::assertSame('/es-mx/posts/final-slug', $resolver->resolveCurrentPath('/es-mx/posts/first-slug'));
        self::assertSame('/es-mx/posts/final-slug', $resolver->resolveCurrentPath('/es-mx/posts/second-slug'));
        self::assertNull($resolver->resolveCurrentPath('/es-mx/posts/final-slug'));
        self::assertNull($resolver->resolveCurrentPath('/es-mx/posts/deleted'));
        self::assertNull($resolver->resolveCurrentPath('/es-mx/posts/never-existed'));

        $invalidRecords = [
            static fn () => new UrlHistoryRecord($esMx, 'no-leading-slash', 'p1', 1),
            static fn () => new UrlHistoryRecord($esMx, '/bad?query=1', 'p1', 1),
            static fn () => new UrlHistoryRecord($esMx, '/ok', '', 1),
            static fn () => new UrlHistoryRecord($esMx, '/ok', "p1\n", 1),
            static fn () => new UrlHistoryRecord($esMx, '/ok', 'p1', -1),
            static fn () => new UrlHistoryRecord($esMx, '/ok', 'p1', 1, ''),
            static fn () => new UrlHistoryRecord($esMx, '/ok', 'p1', 1, "bad\x00"),
        ];

        foreach ($invalidRecords as $index => $call) {
            try {
                $call();
                self::fail('Expected InvalidArgumentException for invalid record #' . $index);
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testRedirectMiddlewareExecutesZeroLookupsOn200AndRedirects404Safely(): void
    {
        $factory = new Psr17Factory();
        $innerResolver = new InMemoryUrlHistoryResolver();
        $esMx = new ContentLocale('es-MX');
        $innerResolver->setCurrentPath($esMx, 'post-42', '/es-mx/posts/new-slug');
        $innerResolver->recordHistory(new UrlHistoryRecord($esMx, '/es-mx/posts/old-slug', 'post-42', 1700000000));

        $lookups = 0;
        $countingResolver = new class ($innerResolver, $lookups) implements UrlHistoryResolverInterface {
            public function __construct(
                private UrlHistoryResolverInterface $inner,
                private int &$lookups,
            ) {
            }

            public function resolveCurrentPath(string $requestPath): ?string
            {
                $this->lookups++;

                return $this->inner->resolveCurrentPath($requestPath);
            }
        };

        $middleware = new UrlHistoryRedirectMiddleware($countingResolver, $factory);

        // 200 OK → ZERO resolver lookups
        $ok = $middleware->process(
            new ServerRequest('GET', 'https://example.test/es-mx/posts/new-slug'),
            $this->fixedResponse(new Response(200, [], 'live')),
        );
        self::assertSame(200, $ok->getStatusCode());
        self::assertSame(0, $lookups);

        // 404 on POST → ZERO resolver lookups
        $post404 = $middleware->process(
            new ServerRequest('POST', 'https://example.test/es-mx/posts/old-slug'),
            $this->fixedResponse(new Response(404)),
        );
        self::assertSame(404, $post404->getStatusCode());
        self::assertSame(0, $lookups);

        // 404 on GET with history + query string → 301 preserving query string
        $redirected = $middleware->process(
            new ServerRequest('GET', 'https://example.test/es-mx/posts/old-slug?utm=1'),
            $this->fixedResponse(new Response(404)),
        );
        self::assertSame(1, $lookups);
        self::assertSame(301, $redirected->getStatusCode());
        self::assertSame('/es-mx/posts/new-slug?utm=1', $redirected->getHeaderLine('Location'));

        // 404 on HEAD without query string → 301 without trailing '?'
        $headRedirect = $middleware->process(
            new ServerRequest('HEAD', 'https://example.test/es-mx/posts/old-slug'),
            $this->fixedResponse(new Response(404)),
        );
        self::assertSame(2, $lookups);
        self::assertSame(301, $headRedirect->getStatusCode());
        self::assertSame('/es-mx/posts/new-slug', $headRedirect->getHeaderLine('Location'));

        // 404 with unknown history → stays 404
        $still404 = $middleware->process(
            new ServerRequest('GET', 'https://example.test/es-mx/posts/unknown'),
            $this->fixedResponse(new Response(404)),
        );
        self::assertSame(404, $still404->getStatusCode());

        // Self-redirect loop guard and CRLF guard in middleware
        $badResolver = new class () implements UrlHistoryResolverInterface {
            public function resolveCurrentPath(string $requestPath): ?string
            {
                return $requestPath === '/loop' ? '/loop/' : "/evil\r\nX-Bad: 1";
            }
        };
        $guarded = new UrlHistoryRedirectMiddleware($badResolver, $factory);

        self::assertSame(404, $guarded->process(new ServerRequest('GET', 'https://example.test/loop'), $this->fixedResponse(new Response(404)))->getStatusCode());
        self::assertSame(404, $guarded->process(new ServerRequest('GET', 'https://example.test/crlf'), $this->fixedResponse(new Response(404)))->getStatusCode());
    }

    private function fixedResponse(ResponseInterface $response): RequestHandlerInterface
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
