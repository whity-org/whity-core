<?php

declare(strict_types=1);

namespace Whity\Core\Http;

use Whity\Sdk\Http\Request;
use Whity\Sdk\Http\Response;

/**
 * Whether a request that was stopped may already have done something (WHIT-2049):
 * saved a row that stays, sent an email, asked for a payment. "Try again" would
 * then do it twice, so the person is asked to look first, and a program reads
 * `outcome: unknown`.
 */
final class Outcome
{
    private static bool $done = false;

    private function __construct()
    {
    }

    /** What sign-in and the other steps before the handler saved doesn't count. */
    public static function start(): void
    {
        self::$done = false;
    }

    /** Something stays, whatever happens to the rest of the request. */
    public static function done(): void
    {
        self::$done = true;
    }

    public static function mayBeDone(Request $request): bool
    {
        return self::$done && self::changesThings($request);
    }

    public static function changesThings(Request $request): bool
    {
        return !in_array(strtoupper($request->getMethod()), ['GET', 'HEAD'], true);
    }

    public static function unknown(Request $request, int $status, ?string $reason): Response
    {
        return Response::error(
            $request->getLanguage() === 'ar'
                ? 'أُوقف هذا قبل أن يكتمل. تحقق هل حُفظ قبل أن تحاول مجددًا.'
                : 'This was stopped. Check whether it was saved before you try again.',
            $status,
            ($reason !== null ? ['reason' => $reason] : []) + ['outcome' => 'unknown']
        );
    }
}
