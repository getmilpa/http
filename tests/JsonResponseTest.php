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

use Milpa\Http\JsonResponse;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;

final class JsonResponseTest extends TestCase
{
    public function testDefaultResponsePreservesUnicodeAndSlashes(): void
    {
        $response = JsonResponse::of(new Psr17Factory(), ['path' => '/café/42']);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['application/json; charset=utf-8'], $response->getHeader('Content-Type'));
        self::assertSame('{"path":"/café/42"}', (string) $response->getBody());
    }

    public function testHeadersReplaceTheDefaultCaseInsensitivelyAndSupportMultipleValues(): void
    {
        $response = JsonResponse::of(new Psr17Factory(), ['error' => 'missing'], 404, [
            'content-TYPE' => 'application/problem+json',
            'X-Trace' => ['one', 'two'],
        ]);

        self::assertSame(404, $response->getStatusCode());
        self::assertSame(['application/problem+json'], $response->getHeader('Content-Type'));
        self::assertSame(['one', 'two'], $response->getHeader('X-Trace'));
        self::assertSame('{"error":"missing"}', (string) $response->getBody());
    }

    public function testScalarValuesUseJsonEncoding(): void
    {
        self::assertSame('null', (string) JsonResponse::of(new Psr17Factory(), null)->getBody());
        self::assertSame('"ok"', (string) JsonResponse::of(new Psr17Factory(), 'ok')->getBody());
    }

    public function testInvalidDataRaisesAnEncodingError(): void
    {
        $this->expectException(\JsonException::class);
        JsonResponse::of(new Psr17Factory(), ["\xFF"]);
    }
}
