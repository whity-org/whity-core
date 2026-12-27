<?php

declare(strict_types=1);

namespace Whity\Core\Http;

use Whity\Core\Response;
use Whity\Sdk\Http\Request;

/**
 * The bytes of a file only some people may open.
 *
 * The browser may keep its copy, but asks before each use (`private,
 * no-cache` with an ETag), so the permission check runs every time and an
 * address whose file was replaced shows the new one. When the copy is still
 * right the answer is a 304 without the bytes.
 *
 * Call it only after deciding that the caller may have the file: a 304 is an
 * answer about the file too.
 */
final class PrivateFile
{
    /**
     * @param string                $checksum what the ETag is made from: a hash of the bytes
     * @param \Closure(): string    $bytes    reads them; not called for a 304
     * @param array<string, string> $headers  Content-Type, Content-Disposition
     */
    public static function respond(Request $request, string $checksum, \Closure $bytes, array $headers): Response
    {
        $etag = '"' . $checksum . '"';
        $always = [
            'ETag' => $etag,
            'Cache-Control' => 'private, no-cache',
            'Vary' => 'Cookie, Authorization',
            'X-Content-Type-Options' => 'nosniff',
        ];
        if (self::matches($request->getHeader('If-None-Match'), $etag)) {
            return new Response(304, '', $always);
        }

        return new Response(200, $bytes(), $headers + $always);
    }

    /**
     * {@see respond()} for bytes already in hand, with no stored checksum.
     *
     * @param array<string, string> $headers
     */
    public static function ofBytes(Request $request, string $bytes, array $headers): Response
    {
        return self::respond($request, hash('sha256', $bytes), static fn (): string => $bytes, $headers + ['Content-Length' => (string) strlen($bytes)]);
    }

    /** Whether an If-None-Match header names this ETag (or is `*`). */
    private static function matches(?string $ifNoneMatch, string $etag): bool
    {
        foreach (explode(',', (string) $ifNoneMatch) as $candidate) {
            $candidate = trim($candidate);
            if ($candidate === '*' || $candidate === $etag || $candidate === 'W/' . $etag) {
                return true;
            }
        }

        return false;
    }
}
