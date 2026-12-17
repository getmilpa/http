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

namespace Milpa\Http;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;

/** Builds PSR-7 JSON responses with the application's PSR-17 response factory. */
final class JsonResponse
{
    /**
     * Encode a value as JSON. Caller headers replace the defaults case-insensitively.
     *
     * @param array<string, string|list<string>> $headers
     *
     * @throws \JsonException when the value cannot be encoded
     */
    public static function of(ResponseFactoryInterface $factory, mixed $data, int $status = 200, array $headers = []): ResponseInterface
    {
        $body = json_encode($data, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
        $response = $factory->createResponse($status)->withHeader('Content-Type', 'application/json; charset=utf-8');
        foreach ($headers as $name => $value) {
            $response = $response->withHeader($name, $value);
        }
        $response->getBody()->write($body);

        return $response;
    }
}
