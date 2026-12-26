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

namespace Milpa\Http\Server;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7Server\ServerRequestCreator;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Prepare a PSR-17 request for a server adapter that appends incoming headers.
 *
 * The URI seeds a synthetic Host. Remove it before the adapter adds the actual
 * values so the router still sees duplicates and mismatches (decisions/0663).
 */
final readonly class IncomingRequestFactory implements ServerRequestFactoryInterface
{
    public function __construct(private ServerRequestFactoryInterface $factory)
    {
    }

    /** Build Nyholm's optional server adapter for fromGlobals() and fromArrays(). */
    public static function creator(Psr17Factory $psr17): ServerRequestCreator
    {
        return new ServerRequestCreator(new self($psr17), $psr17, $psr17, $psr17);
    }

    /**
     * Keep the URI and all server parameters while removing only the initial Host.
     *
     * @param array<string, mixed> $serverParams
     */
    public function createServerRequest(string $method, $uri, array $serverParams = []): ServerRequestInterface
    {
        return $this->factory->createServerRequest($method, $uri, $serverParams)->withoutHeader('Host');
    }
}
