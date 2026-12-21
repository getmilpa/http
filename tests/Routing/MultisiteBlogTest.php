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
use Milpa\Http\Routing\UrlGenerator;
use Milpa\Http\Routing\UrlReferenceType;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;

/** One router and one in-memory catalogue serve public editions and an editor-only preview. */
final class MultisiteBlogTest extends TestCase
{
    private Router $router;

    protected function setUp(): void
    {
        $pages = [
            new Route('/', name: 'home'),
            new Route('/posts/{slug}', name: 'post'),
            new Route('/feed.xml', name: 'feed'),
        ];
        $this->router = new Router(
            ...Route::group('/', [...$pages, new Route('/admin/posts', HttpMethod::POST, 'save')], namePrefix: 'admin', host: 'admin.blogs.example'),
            ...Route::group('/', $pages, namePrefix: 'client', host: 'editorial.cliente.test'),
            ...Route::group('/', $pages, namePrefix: 'blog', host: '{site}.blogs.example'),
        );
    }

    public function testTheSameSlugAndFeedBelongOnlyToTheSelectedPublication(): void
    {
        foreach ([
            'tech.blogs.example' => 'Tech',
            'arte.blogs.example' => 'Arte',
            'editorial.cliente.test' => 'Cliente',
        ] as $host => $title) {
            self::assertSame($title, (string) $this->read($host, '/')->getBody());
            self::assertSame($title . ':uno', (string) $this->read($host, '/posts/uno')->getBody());
            self::assertSame('<rss>' . $title . ':uno</rss>', (string) $this->read($host, '/feed.xml')->getBody());
            self::assertSame(404, $this->read($host, '/posts/draft', editor: true)->getStatusCode());
            self::assertSame(404, $this->read($host, '/admin/posts')->getStatusCode());
            self::assertSame(404, $this->read($host, '/admin/posts', editor: true, method: 'POST')->getStatusCode());
        }
        self::assertSame(404, $this->read('unknown.blogs.example', '/')->getStatusCode());
        self::assertSame(404, $this->read('editorial.cliente.test.other', '/feed.xml')->getStatusCode());
        self::assertSame(404, $this->read('admin.blogs.example', '/posts/draft')->getStatusCode());
        self::assertSame('Draft:uno', (string) $this->read('admin.blogs.example', '/posts/draft', editor: true)->getBody());
        self::assertSame('<rss>Draft:uno</rss>', (string) $this->read('admin.blogs.example', '/feed.xml', editor: true)->getBody());
        self::assertSame(405, $this->read('admin.blogs.example', '/admin/posts', editor: true)->getStatusCode());
        self::assertSame(201, $this->read('admin.blogs.example', '/admin/posts', editor: true, method: 'POST')->getStatusCode());
    }

    public function testGeneratedArticleAndFeedLinksRoundTripToTheirOwnEdition(): void
    {
        $urls = new UrlGenerator($this->router);
        foreach ([
            ['blog.post', ['site' => 'TECH', 'slug' => 'uno'], '//tech.blogs.example/posts/uno'],
            ['blog.feed', ['site' => 'arte'], '//arte.blogs.example/feed.xml'],
            ['client.post', ['slug' => 'uno'], '//editorial.cliente.test/posts/uno'],
            ['admin.home', [], '//admin.blogs.example/'],
        ] as [$name, $params, $expected]) {
            $reference = $urls->generate($name, $params, UrlReferenceType::NETWORK_PATH);
            self::assertSame($expected, $reference);
            self::assertSame($name, $this->router->match(new ServerRequest('GET', 'https:' . $reference))->route?->name);
        }
    }

    private function read(string $host, string $path, bool $editor = false, string $method = 'GET'): Response
    {
        $result = $this->router->match(new ServerRequest($method, $path, ['Host' => $host]));
        if (!$result->isMatched()) {
            return new Response($result->status === MatchStatus::NOT_FOUND ? 404 : 405);
        }

        // Reserve admin before the wildcard. Only known tenants have a publication.
        [$scope, $page] = explode('.', (string) $result->route?->name);
        $title = match ($scope) {
            'admin' => $editor ? 'Draft' : null,
            'client' => 'Cliente',
            default => ['tech' => 'Tech', 'arte' => 'Arte'][$result->parameter('site')] ?? null,
        };
        if ($title === null) {
            return new Response(404);
        }

        return match ($page) {
            'home' => new Response(200, [], $title),
            'feed' => new Response(200, [], '<rss>' . $title . ':uno</rss>'),
            'save' => new Response(201),
            default => $result->parameter('slug') === ($scope === 'admin' ? 'draft' : 'uno')
                ? new Response(200, [], $title . ':uno')
                : new Response(404),
        };
    }
}
