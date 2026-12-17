<?php

declare(strict_types=1);

namespace Whity\Core\Log;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;
use Stringable;
use Throwable;
use Whity\Core\Observability\ErrorScrubber;

/**
 * Minimal PSR-3 logger that writes structured records to PHP's `error_log`.
 *
 * Provides a real PSR-3 sink for bootstrap-time wiring (tenant audit logging via
 * {@see \Whity\Core\Tenant\TenantContext::setLogger()}, cross-tenant bypass
 * auditing in {@see \Whity\Http\Middleware\EnforceTenantIsolation}, and plugin
 * error boundaries) without pulling in a heavyweight logging dependency. In the
 * FrankenPHP/Docker deployment `error_log` lands in the container's stderr, where
 * the platform's log aggregation collects it.
 *
 * Two settings shape the output (WHIT-180):
 *
 * - `LOG_LEVEL`: the lowest PSR-3 level written (`debug` … `emergency`).
 *   Records below it are dropped. Unset or unknown, every record is written.
 * - `LOG_FORMAT`: `line` (the default) writes `[level] message {json-context}`;
 *   `json` writes one JSON object per record, with `ts` (ISO 8601, UTC),
 *   `level`, `message` and `context`.
 *
 * The PSR-3 `{placeholder}` interpolation contract is honoured so message
 * templates referencing context keys are expanded. An exception in the context
 * is reduced to its class, message, file and line; other objects are not
 * written.
 *
 * Every record is scrubbed first (READINESS CO-1): a context key that names a
 * secret loses its value, and emails, JWTs, DSNs and long keys are redacted
 * from the message and the context, with the {@see ErrorScrubber} the error
 * tracker uses. stderr is shipped to log aggregation, so it gets no raw path.
 */
final class ErrorLogLogger extends AbstractLogger
{
    /** PSR-3 levels by severity; a lower number is more severe. */
    private const SEVERITY = [
        LogLevel::EMERGENCY => 0,
        LogLevel::ALERT     => 1,
        LogLevel::CRITICAL  => 2,
        LogLevel::ERROR     => 3,
        LogLevel::WARNING   => 4,
        LogLevel::NOTICE    => 5,
        LogLevel::INFO      => 6,
        LogLevel::DEBUG     => 7,
    ];

    /** How deep an exception's previous chain is followed. */
    private const MAX_PREVIOUS = 3;

    private readonly int $threshold;
    private readonly bool $json;

    /**
     * @param string|null $level  Lowest level to write; null reads `LOG_LEVEL`.
     * @param string|null $format `line` or `json`; null reads `LOG_FORMAT`.
     */
    public function __construct(?string $level = null, ?string $format = null)
    {
        $level = strtolower(trim($level ?? self::env('LOG_LEVEL')));
        $this->threshold = self::SEVERITY[$level] ?? self::SEVERITY[LogLevel::DEBUG];

        $format = strtolower(trim($format ?? self::env('LOG_FORMAT')));
        $this->json = $format === 'json';
    }

    /**
     * Log a record at an arbitrary level.
     *
     * @param mixed                $level   The PSR-3 log level.
     * @param string|Stringable    $message The log message (may contain `{key}` placeholders).
     * @param array<string, mixed> $context Structured context; interpolated into the message
     *                                       and appended as JSON.
     * @return void
     */
    public function log($level, string|Stringable $message, array $context = []): void
    {
        $levelLabel = is_string($level) ? $level : (string) json_encode($level);

        // A level outside PSR-3 cannot be ranked, so it is never dropped.
        $severity = self::SEVERITY[strtolower($levelLabel)] ?? null;
        if ($severity !== null && $severity > $this->threshold) {
            return;
        }

        $scrubber = new ErrorScrubber();
        $context = $scrubber->context($this->reduceThrowables($context));
        $interpolated = $scrubber->text($this->interpolate((string) $message, $context));

        error_log($this->json
            ? $this->jsonLine($levelLabel, $interpolated, $context)
            : $this->textLine($levelLabel, $interpolated, $context));
    }

    /**
     * @param array<array-key, mixed> $context Scrubbed context.
     */
    private function textLine(string $level, string $message, array $context): string
    {
        $line = sprintf('[%s] %s', $level, $message);

        if ($context !== []) {
            $encoded = json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($encoded !== false) {
                $line .= ' ' . $encoded;
            }
        }

        return $line;
    }

    /**
     * One JSON object, on one line. json_encode escapes newlines inside strings,
     * so a multi-line message cannot split the record.
     *
     * @param array<array-key, mixed> $context Scrubbed context.
     */
    private function jsonLine(string $level, string $message, array $context): string
    {
        $flags = JSON_UNESCAPED_SLASHES
            | JSON_UNESCAPED_UNICODE
            | JSON_INVALID_UTF8_SUBSTITUTE
            | JSON_PARTIAL_OUTPUT_ON_ERROR;

        $record = [
            'ts'      => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z'),
            'level'   => $level,
            'message' => $message,
            'context' => $context === [] ? new \stdClass() : $context,
        ];

        $encoded = json_encode($record, $flags);
        if ($encoded === false) {
            // Never lose the record itself over a context that will not encode.
            $record['context'] = ['[unencodable]' => true];
            $encoded = (string) json_encode($record, $flags);
        }

        return $encoded;
    }

    /**
     * Replace every exception in the context (at any depth) with its class,
     * message, file and line, so it survives scrubbing as plain data rather
     * than being dropped as an object. No trace: it is large and can carry
     * argument values.
     *
     * @param array<array-key, mixed> $context
     * @return array<array-key, mixed>
     */
    private function reduceThrowables(array $context, int $depth = 0): array
    {
        foreach ($context as $key => $value) {
            if ($value instanceof Throwable) {
                $context[$key] = $this->describeThrowable($value);
            } elseif (is_array($value) && $depth < 5) {
                $context[$key] = $this->reduceThrowables($value, $depth + 1);
            }
        }

        return $context;
    }

    /**
     * @return array<string, mixed>
     */
    private function describeThrowable(Throwable $e, int $depth = 0): array
    {
        $out = [
            'class'   => $e::class,
            'message' => $e->getMessage(),
            'file'    => $e->getFile(),
            'line'    => $e->getLine(),
        ];

        $previous = $e->getPrevious();
        if ($previous !== null && $depth < self::MAX_PREVIOUS) {
            $out['previous'] = $this->describeThrowable($previous, $depth + 1);
        }

        return $out;
    }

    /**
     * Interpolate PSR-3 `{key}` placeholders using scalar/Stringable context values.
     *
     * Non-scalar context values are left in place (the full context is still
     * appended as JSON), per the PSR-3 recommendation.
     *
     * @param string               $message The message template.
     * @param array<string, mixed> $context The context values.
     * @return string The interpolated message.
     */
    private function interpolate(string $message, array $context): string
    {
        if ($message === '' || !str_contains($message, '{')) {
            return $message;
        }

        $replacements = [];
        foreach ($context as $key => $value) {
            if (is_scalar($value) || $value instanceof Stringable || $value === null) {
                $replacements['{' . $key . '}'] = (string) $value;
            }
        }

        return strtr($message, $replacements);
    }

    private static function env(string $name): string
    {
        $value = $_ENV[$name] ?? getenv($name);

        return is_string($value) ? $value : '';
    }
}
