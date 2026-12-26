<?php

declare(strict_types=1);

namespace Whity\Database;

use Whity\Core\Http\Outcome;
use Whity\Sdk\Http\Request;
use Whity\Sdk\Http\Response;

/** One statement the web's limits ended (WHIT-2032): what the person reads and what the log says. */
final class QueryStopped
{
    public function __construct(public readonly bool $waitedForLock, public readonly int $limitMs)
    {
    }

    /** Names the page's pattern and the limit; never the query, its values or the address, which can hold a name. */
    public function logLine(Request $request, ?string $route): string
    {
        return sprintf(
            '[QueryLimits] %s %s: %s %s s (%s)',
            $request->getMethod(),
            $route ?? '(no route)',
            $this->waitedForLock ? 'waited for a lock longer than' : 'one query took longer than',
            rtrim(rtrim(number_format($this->limitMs / 1000, 3, '.', ''), '0'), '.'),
            $this->waitedForLock ? QueryLimits::LOCK_SETTING : QueryLimits::QUERY_SETTING
        );
    }

    public function answer(Request $request): Response
    {
        if (Outcome::mayBeDone($request)) {
            return Outcome::unknown($request, 503, $this->waitedForLock ? 'busy' : 'took_too_long');
        }
        $arabic = $request->getLanguage() === 'ar';
        if ($this->waitedForLock) {
            return Response::error(
                $arabic ? 'ما زال شيء آخر يُحفظ الآن. حاول مجددًا بعد قليل.' : 'Something else is still being saved. Try again in a moment.',
                503,
                ['reason' => 'busy']
            );
        }

        return Response::error(
            $arabic
                ? 'استغرق هذا وقتًا طويلًا فأوقفناه. حاول مجددًا بعد قليل. وإن كان تقريرًا أو بحثًا، فاختر فترة أقصر أو عناصر أقل.'
                : 'This took too long, so we stopped it. Try again in a moment. For a report or a search, choose a shorter period or fewer items.',
            503,
            ['reason' => 'took_too_long']
        );
    }
}
