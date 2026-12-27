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

namespace Milpa\Http\Url;

/**
 * Resolves a historical URL path to the current canonical path of its `contentId` in a single hop.
 */
interface UrlHistoryResolverInterface
{
    /**
     * Returns the current canonical path for `$requestPath`, or `null` when no redirect applies.
     */
    public function resolveCurrentPath(string $requestPath): ?string;
}
