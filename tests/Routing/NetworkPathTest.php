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

use Milpa\Http\Exceptions\MissingRouteParametersException;
use Milpa\Http\Exceptions\RouteNotFoundException;
use Milpa\Http\Routing\Route;
use Milpa\Http\Routing\Router;
use Milpa\Http\Routing\UrlGenerator;
use Milpa\Http\Routing\UrlReferenceType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Generate references from declarations alone. A host label is a separate input from a path segment. */
final class NetworkPathTest extends TestCase
{
    private function urls(): UrlGenerator
    {
        return new UrlGenerator(new Router(
            new Route('/posts/{slug}', name: 'post', host: '{site}.{Region}.Blogs.Example'),
            new Route('/feed.xml', name: 'feed', host: 'Editorial.Cliente.Test'),
            new Route('relative/{slug}', name: 'relative', host: 'blog.test'),
            new Route('/global', name: 'global'),
        ));
    }

    public function testNetworkPathNormalizesLabelsEscapesThePathAndPreservesTheQueryOrder(): void
    {
        $parameters = ['q' => 'x y', 'site' => 'MY-Blog', 'Region' => 0, 'slug' => 'one/two?#', 'page' => 3];
        self::assertSame(
            '//my-blog.0.blogs.example/posts/one%2Ftwo%3F%23?q=x+y&page=3',
            $this->urls()->generate('post', $parameters, UrlReferenceType::NETWORK_PATH),
        );
        self::assertSame('//editorial.cliente.test/feed.xml', $this->urls()->generate('feed', [], UrlReferenceType::NETWORK_PATH));
        self::assertSame('//blog.test/relative/%40x', $this->urls()->generate('relative', ['slug' => '@x'], UrlReferenceType::NETWORK_PATH));
    }

    public function testDefaultPathConsumesOnlyDeclaredHostFieldsAndNeverRequiresThem(): void
    {
        self::assertSame('/posts/x', $this->urls()->generate('post', ['slug' => 'x']));
        self::assertSame('/posts/x?p=2', $this->urls()->generate('post', ['site' => 'a', 'slug' => 'x', 'p' => 2]));
        self::assertSame('/posts/x', $this->urls()->generate('post', ['site' => 'a.b', 'slug' => 'x', 'Region' => 'a']));
        self::assertSame('/global?site=a', $this->urls()->generate('global', ['site' => 'a']));
    }

    public function testANetworkReferenceRequiresADeclaredHost(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('host');
        $this->urls()->generate('global', ['host' => 'guessed.test'], UrlReferenceType::NETWORK_PATH);
    }

    public function testMissingHostAndPathFieldsAreNamedTogether(): void
    {
        $this->expectException(MissingRouteParametersException::class);
        $this->expectExceptionMessage('site, slug');
        $this->urls()->generate('post', ['Region' => 'mx'], UrlReferenceType::NETWORK_PATH);
    }

    public function testUnknownNetworkDestinationKeepsTheNamedException(): void
    {
        $this->expectException(RouteNotFoundException::class);
        $this->urls()->generate('unknown', [], UrlReferenceType::NETWORK_PATH);
    }

    /** @return iterable<string, array{string|int}> */
    public static function invalidLabels(): iterable
    {
        foreach ([
            '', 'sub.site', 'a/b', 'a\b', 'a@b', 'a?b', 'a#b', 'a%2fb', 'a b', 'ab:42', "a\r\nb", "a\n",
            "\tb", "a\0", 'á', '-x', 'x-', '_', '{site}', str_repeat('x', 64), -1,
        ] as $i => $value) {
            yield 'invalid label ' . $i => [$value];
        }
    }

    #[DataProvider('invalidLabels')]
    public function testAnInterpolatedValueCanNeverEscapeItsSingleDnsLabel(string|int $value): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->urls()->generate('post', ['site' => $value, 'Region' => 'mx', 'slug' => 'post'], UrlReferenceType::NETWORK_PATH);
    }
}
