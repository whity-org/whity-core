<?php

declare(strict_types=1);

namespace Whity\Core\Observability;

/**
 * Something broke in a person's browser (WHIT-1765), for the error list: the kind of
 * error, the place in our own script and the page it was on, as a pattern.
 *
 * It arrives on a route anyone can call, so everything is checked against a shape and
 * nothing free is kept. In particular the browser's own message is never sent: it can
 * quote what the person typed.
 */
final class BrowserError extends \RuntimeException
{
    /** At most this many different ones are kept, so the open route can't fill the list. Known ones still count. */
    public const MAX_ENTRIES = 500;

    /** The entry that tells the operator the limit was reached. */
    public const LIMIT_TYPE = 'BrowserErrorLimit';

    private const MAX_CALLS = 10;

    /** @param list<string> $calls The places that led to it, "/file.js:line:column", nearest first. */
    private function __construct(string $kind, public readonly string $page, public readonly array $calls, ?int $react)
    {
        parent::__construct($kind . ' in the browser on ' . $page . ($react !== null ? ' (React error ' . $react . ')' : ''));
        // Each call has this shape: fromReport() keeps no other.
        [$this->file, $line] = explode(':', $calls[0]);
        $this->line = (int) $line;
    }

    /** From what the browser sent, or null when it is not a report of ours. */
    public static function fromReport(mixed $report): ?self
    {
        if (!is_array($report) || !is_array($report['calls'] ?? null) || !is_string($report['page'] ?? null)) {
            return null;
        }
        $kind = $report['kind'] ?? null;
        if (!is_string($kind) || preg_match('#^[A-Z][A-Za-z]{2,39}$#D', $kind) !== 1) {
            $kind = 'Error';
        }
        $calls = array_slice(array_values(array_filter(
            $report['calls'],
            static fn (mixed $call): bool => is_string($call) && preg_match('#^/[\w./()\[\]~-]{1,200}\.js:\d{1,8}:\d{1,8}$#D', $call) === 1
        )), 0, self::MAX_CALLS);
        if ($calls === []) {
            return null;
        }
        $react = $report['react'] ?? null;

        return new self($kind, self::pattern($report['page']), $calls, is_int($react) && $react > 0 && $react < 10000 ? $react : null);
    }

    /**
     * "/forms/[id]". The browser already put the names of the changing parts in; a part
     * that still looks like a value (a number, a token, a name) is taken out here.
     */
    private static function pattern(string $page): string
    {
        $path = (string) preg_replace('/[?#].*$/s', '', substr($page, 0, 400));
        $parts = array_slice(array_values(array_filter(explode('/', $path), static fn (string $part): bool => $part !== '')), 0, 10);

        return '/' . implode('/', array_map(
            static fn (string $part): string => preg_match('#^(?:\[(?:\.\.\.)?[A-Za-z_]{1,30}\]|[a-z]+(?:-[a-z]+){0,3})$#D', $part) === 1 && strlen($part) <= 40 ? $part : '[…]',
            $parts
        ));
    }
}
