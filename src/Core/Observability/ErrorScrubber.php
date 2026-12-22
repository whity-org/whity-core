<?php

declare(strict_types=1);

namespace Whity\Core\Observability;

/**
 * Redacts secrets and personal data before an error is stored or transmitted
 * (WC-error-tracking).
 *
 * Error payloads are the least-curated data in the system: an exception message
 * can contain a DSN, a bound SQL parameter, an email address, a JWT. This is a
 * MULTI-TENANT deployment whose tenant isolation is enforced by a CI gate, so an
 * unscrubbed error tracker is a cross-tenant exfiltration path — into a
 * third-party UI when the provider is remote. Scrubbing is therefore applied at
 * CAPTURE time, before anything is written or sent, and both providers go
 * through it. There is no "raw" path.
 *
 * The rules are deliberately blunt. A scrubber that tries to be clever about
 * what is safe will eventually be wrong in the direction that matters, and the
 * cost of over-redacting is a slightly less convenient stack trace.
 */
final class ErrorScrubber
{
    public const REDACTED = '[redacted]';

    /**
     * Context keys whose VALUE is dropped outright, matched case-insensitively
     * as a substring — `db_password`, `Authorization`, `smtp_pass` all match.
     */
    private const SENSITIVE_KEY_FRAGMENTS = [
        'password', 'passwd', 'secret', 'token', 'authorization', 'auth',
        'cookie', 'session', 'csrf', 'api_key', 'apikey', 'private',
        'credential', 'dsn', 'signature', 'encryption', 'jwt', 'bearer',
    ];

    /**
     * Value patterns redacted wherever they appear in free text (messages,
     * stack traces, and string context values).
     *
     * @var array<string, string> regex => replacement
     */
    private const VALUE_PATTERNS = [
        // Sentry-style DSN: the project key is a credential.
        '#\b[a-z][a-z0-9+.-]*://[^:\s/@]+(?::[^@\s/]+)?@[^\s/]+#i' => '[redacted-dsn]',
        // Bearer / JWT-shaped triplets.
        '#\beyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}#' => '[redacted-jwt]',
        // Network addresses: they say where a person was.
        '#(?<![\d.])(?:\d{1,3}\.){3}\d{1,3}(?![\d.])#' => '[redacted-address]',
        '#(?<![\w:])(?:(?:[0-9a-f]{1,4}:){7}[0-9a-f]{1,4}|(?:[0-9a-f]{1,4}:){2,6}:[0-9a-f:]*|(?:\d[0-9a-f]{0,3}|fe80|f[cd][0-9a-f]{2})::[0-9a-f:]*)(?![\w:])#i' => '[redacted-address]',
        // Phone numbers written the international way.
        '#(?<![\w+])\+\d(?:[ -]?\d){7,14}(?!\d)#' => '[redacted-phone]',
        // Email addresses — personal data, and frequently a tenant's user.
        '#[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}#' => '[redacted-email]',
        // Long opaque hex/base64 runs: keys, hashes, session ids.
        '#\b[A-Fa-f0-9]{32,}\b#' => '[redacted-hex]',
        // Anything that reads like `password=...` / `"secret": "..."` inline.
        '#((?:password|secret|token|api[_-]?key)["\']?\s*[:=]\s*["\']?)[^"\',;\s&)]+#i' => '$1[redacted]',
    ];

    /**
     * What a database says about the values it was given (WHIT-1761): a row
     * somebody filled in, or an answer of the wrong kind.
     *
     * @var array<string, string> regex => replacement
     */
    private const DATABASE_VALUES = [
        '#(Key \([^)]*\)=\().*(\) (?:already exists|is not present|is still referenced|conflicts))#sU' => '$1[redacted]$2',
        '#(Failing row contains \().*#s' => '$1[redacted])',
        '#(invalid input syntax for [^:]*: |invalid input value for enum [^:]*: |out of range[^:]*: )"[^"]*"#i' => '$1[redacted]',
        '#(parameter \$\d+ = )\'[^\']*\'#i' => '$1[redacted]',
    ];

    /** Quoted words that name a type or a column, never a person. */
    private const CODE_WORDS = [
        'array', 'bool', 'boolean', 'float', 'int', 'integer', 'json', 'jsonb', 'null', 'object', 'string', 'text', 'timestamp', 'uuid',
        'code', 'data', 'date', 'email', 'fields', 'id', 'key', 'label', 'name', 'status', 'step', 'title', 'token', 'type', 'value',
    ];

    /** Bound on any single stored string, so one enormous payload cannot bloat a row. */
    private const MAX_STRING = 4000;

    /** Bound on nesting, so a self-referential structure cannot spin. */
    private const MAX_DEPTH = 6;

    /**
     * Scrub a free-text string (exception message, stack trace).
     */
    public function text(string $value): string
    {
        // A database refuses a NUL (every anonymous class name has one) and
        // broken UTF-8, and then the error would not be recorded at all.
        $value = str_replace("\0", '', mb_scrub($value, 'UTF-8'));

        foreach (self::DATABASE_VALUES + self::VALUE_PATTERNS as $pattern => $replacement) {
            $result = preg_replace($pattern, $replacement, $value);
            // A regex failure must not silently pass the ORIGINAL through.
            $value = is_string($result) ? $result : self::REDACTED;
        }

        if (mb_strlen($value) > self::MAX_STRING) {
            $value = mb_substr($value, 0, self::MAX_STRING) . '… [truncated]';
        }

        return $value;
    }

    /**
     * An exception's message. Quoted text stays only when it has the shape of
     * code (`"user_id"`, `"App\Form"`) or is a common type or column word.
     * Anything else, one plain word included, may be what a person wrote
     * (WHIT-1761).
     */
    public function message(string $value): string
    {
        $value = $this->text($value);
        foreach (['#"([^"]*)"#', "#(?<!\w)'([^']*)'(?!\w)#", '#“([^”]*)”#u'] as $pattern) {
            $result = preg_replace_callback(
                $pattern,
                static fn (array $m): string => self::isCode($m[1])
                    ? $m[0]
                    : '"' . self::REDACTED . '"',
                $value
            );
            $value = is_string($result) ? $result : self::REDACTED;
        }

        return $value;
    }

    private static function isCode(string $quoted): bool
    {
        return $quoted === ''
            || in_array(strtolower($quoted), self::CODE_WORDS, true)
            || preg_match('#^(?=.*[_.\\\\/\d()\[\]])[\w.\\\\/:$()\[\]{}-]{1,120}$#', $quoted) === 1;
    }

    /**
     * The calls that led to an exception, WITHOUT their arguments: PHP's own
     * text holds the start of every one, and those are what people typed
     * (WHIT-1761).
     */
    public function trace(\Throwable $e): string
    {
        $lines = [];
        foreach ($e->getTrace() as $i => $frame) {
            $lines[] = sprintf(
                '#%d %s: %s%s%s()',
                $i,
                isset($frame['file']) ? $frame['file'] . '(' . ($frame['line'] ?? 0) . ')' : '[internal function]',
                $frame['class'] ?? '',
                $frame['type'] ?? '',
                $frame['function']
            );
        }
        $lines[] = '#' . count($lines) . ' {main}';

        return $this->text(implode("\n", $lines));
    }

    /**
     * Scrub a structured context array: sensitive KEYS lose their value
     * entirely, everything else is scrubbed by value.
     *
     * @param array<array-key, mixed> $context
     * @return array<array-key, mixed>
     */
    public function context(array $context, int $depth = 0): array
    {
        if ($depth >= self::MAX_DEPTH) {
            return ['[truncated]' => self::REDACTED];
        }

        $out = [];
        foreach ($context as $key => $value) {
            if (is_string($key) && $this->isSensitiveKey($key)) {
                $out[$key] = self::REDACTED;
                continue;
            }

            $out[$key] = match (true) {
                is_array($value) => $this->context($value, $depth + 1),
                is_string($value) => $this->text($value),
                is_scalar($value), $value === null => $value,
                // Objects/resources are not safely serialisable and may hold
                // anything; record only that something was there.
                default => '[object]',
            };
        }

        return $out;
    }

    private function isSensitiveKey(string $key): bool
    {
        $lower = strtolower($key);
        foreach (self::SENSITIVE_KEY_FRAGMENTS as $fragment) {
            if (str_contains($lower, $fragment)) {
                return true;
            }
        }

        return false;
    }
}
