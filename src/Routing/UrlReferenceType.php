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

namespace Milpa\Http\Routing;

/**
 * How {@see UrlGeneratorInterface} renders a generated reference — the typed replacement for
 * the integer flags routers traditionally use.
 *
 * A network path is possible because the route declares its own authority.
 * The generator needs neither a request nor server globals to render it.
 * References requiring a scheme or the current directory remain outside
 * this contract (greenhouse decisions/0215 and 0663).
 */
enum UrlReferenceType
{
    /** An absolute path from the host root, e.g. `/posts/7`. */
    case ABSOLUTE_PATH;

    /** A scheme-independent reference with a declared host, e.g. `//tech.blogs.example/posts/7`. */
    case NETWORK_PATH;
}
