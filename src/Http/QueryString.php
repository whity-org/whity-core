<?php

declare(strict_types=1);

namespace Whity\Http;

use Whity\Sdk\Http\Request;

/**
 * The query of a request, wherever it is.
 *
 * Over HTTP the path has no query ({@see Request::fromGlobals()}), so it is in
 * `$_GET`, which the worker resets for each request. A request built in the
 * process, such as one in a test, carries it on its path, and that one wins.
 * A handler that reads the path alone ignores every filter and page it is asked for.
 */
final class QueryString
{
    /** @return array<int|string, mixed> */
    public static function of(Request $request): array
    {
        $onPath = [];
        parse_str((string) parse_url($request->getPath(), PHP_URL_QUERY), $onPath);

        return $onPath + $_GET;
    }
}
