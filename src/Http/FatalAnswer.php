<?php

declare(strict_types=1);

namespace Whity\Http;

use Whity\Core\Http\Outcome;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Observability\ErrorReference;
use Whity\Database\QueryStopped;
use Whity\Sdk\Http\Request;
use Whity\Sdk\Http\Response;

/**
 * The answer when PHP itself stops a request, for its 30 seconds or its memory
 * (WHIT-2049). Nothing else runs any more then, and the person got an empty
 * page. The entry point calls {@see self::send()} from a shutdown function.
 */
final class FatalAnswer
{
    private static ?Request $request = null;

    /** @var array<string, string> */
    private static array $headers = [];

    /** Memory the answer can use when a page took all of it. */
    private static ?string $spare = null;

    private function __construct()
    {
    }

    /** @param array<string, string> $headers what every answer to this request carries */
    public static function begin(Request $request, array $headers): void
    {
        self::$request = $request;
        self::$headers = $headers;
        self::$spare ??= str_repeat(' ', 262144);
    }

    public static function end(): void
    {
        self::$request = null;
    }

    /** @param array{type: int, message: string, file: string, line: int}|null $error {@see error_get_last()} */
    public static function send(?array $error): void
    {
        self::$spare = null;
        if ($error === null || headers_sent()) {
            return;
        }
        $answer = self::of($error);
        if ($answer === null) {
            return;
        }
        // What the page had written so far is half an answer.
        while (ob_get_level() > 0 && @ob_end_clean()) {
            continue;
        }
        $answer->send();
    }

    /** @param array{type: int, message: string, file: string, line: int} $error */
    public static function of(array $error): ?Response
    {
        $request = self::$request;
        self::$request = null;
        if ($request === null || ($error['type'] & (E_ERROR | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR | E_PARSE)) === 0) {
            return null;
        }
        $tooLong = str_starts_with($error['message'], 'Maximum execution time');
        $tooMuch = str_starts_with($error['message'], 'Allowed memory size') || str_starts_with($error['message'], 'Out of memory');
        if (Outcome::changesThings($request)) {
            // PHP can stop after the save, the email or the payment.
            $answer = Outcome::unknown($request, $tooLong || $tooMuch ? 503 : 500, $tooLong ? 'took_too_long' : ($tooMuch ? 'too_much' : null));
        } elseif ($tooLong) {
            $answer = (new QueryStopped(false, 0))->answer($request);
        } else {
            $arabic = $request->getLanguage() === 'ar';
            $answer = Response::error(match (true) {
                $tooMuch && $arabic => 'هذا أكثر مما يمكن عرضه مرة واحدة. اختر فترة أقصر أو عناصر أقل.',
                $tooMuch => 'This is too much to show at once. Choose a shorter period or fewer items.',
                $arabic => 'في هذه الصفحة مشكلة. حاول مجددًا بعد قليل.',
                default => 'This page has a problem. Try again in a moment.',
            }, $tooMuch ? 503 : 500, $tooMuch ? ['reason' => 'too_much'] : []);
        }
        $answer = ErrorReference::attach($answer, $request);
        ScrubbedErrorLog::write(sprintf(
            '[FatalAnswer] [%s] %s in %s:%d',
            $answer->getHeaders()[ErrorReference::HEADER] ?? $answer->getHeaders()[strtolower(ErrorReference::HEADER)] ?? '',
            strtok($error['message'], "\n"),
            $error['file'],
            $error['line']
        ));

        return $answer->withHeaders(self::$headers);
    }
}
