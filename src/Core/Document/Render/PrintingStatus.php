<?php

declare(strict_types=1);

namespace Whity\Core\Document\Render;

use Whity\Core\Http\AfterResponse;

/**
 * Whether this app can print, in one word, for the public `GET /api/health`
 * (WHIT-1720). A renderer was once moved to a release an app refused: every
 * print in that app failed while every health check stayed green. This is what
 * an outside monitor can see of it.
 *
 * - `ok`: a print would go through.
 * - `down`: printing is set up and would fail.
 * - `off`: printing is not set up, or an administrator switched it off.
 * - `unknown`: not asked yet, or not lately; the next request has an answer.
 *
 * It says no more than that word: no reason, version, address or secret. The
 * reason is on the admin Stats page and in `whity-cli render:check`.
 *
 * {@see current()} NEVER WAITS for the renderer. It reads the last answer and,
 * when that is getting old, asks again after the response has gone out, so a
 * renderer that hangs cannot make the health check slow or fail. The answer is
 * kept in a file, not in the process, so that all of an app's workers share
 * one and a monitor that reaches a different worker each time still sees it.
 */
final class PrintingStatus
{
    public const OK = 'ok';
    public const DOWN = 'down';
    public const OFF = 'off';
    public const UNKNOWN = 'unknown';

    /** An answer older than this is asked for again. */
    private const REFRESH_AFTER_SECONDS = 30;

    /** An answer older than this is no longer given. Long enough for a monitor that looks every few minutes. */
    private const EXPIRES_AFTER_SECONDS = 900;

    /**
     * @param \Closure(): bool $switchedOn Whether `documents.render_enabled` is on. May throw.
     * @param string           $file       Where the app's workers share the answer.
     */
    public function __construct(
        private readonly RenderServiceClientInterface $renderService,
        private readonly \Closure $switchedOn,
        private readonly string $file,
    ) {
    }

    /** The word for a readiness answer and the operator's switch. */
    public static function of(RenderReadiness $readiness, bool $switchedOn): string
    {
        return match (true) {
            !$switchedOn, !$readiness->isSetUp() => self::OFF,
            $readiness->isReady() => self::OK,
            default => self::DOWN,
        };
    }

    public function current(): string
    {
        [$state, $age] = $this->last();
        if ($age >= self::REFRESH_AFTER_SECONDS) {
            AfterResponse::defer(function (): void {
                $this->refresh();
            });
        }

        return $age < self::EXPIRES_AFTER_SECONDS ? $state : self::UNKNOWN;
    }

    /** Ask now and keep the answer. */
    public function refresh(): string
    {
        try {
            $switchedOn = ($this->switchedOn)();
        } catch (\Throwable) {
            // No database, so no switch to read: say what the renderer says.
            $switchedOn = true;
        }
        $state = $switchedOn ? self::of($this->renderService->readiness(true), true) : self::OFF;

        // Renamed into place, so another worker never reads half an answer.
        $part = $this->file . '.' . getmypid() . '.' . bin2hex(random_bytes(4));
        if (@file_put_contents($part, (string) json_encode(['state' => $state, 'at' => time()])) !== false) {
            if (!@rename($part, $this->file)) {
                @unlink($part);
            }
        }

        return $state;
    }

    /** @return array{0: string, 1: int} the last answer and its age in seconds */
    private function last(): array
    {
        $raw = is_file($this->file) ? @file_get_contents($this->file, false, null, 0, 256) : false;
        $kept = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($kept) || !is_int($kept['at'] ?? null)
            || !in_array($kept['state'] ?? null, [self::OK, self::DOWN, self::OFF], true)) {
            return [self::UNKNOWN, PHP_INT_MAX];
        }

        // A clock set back must not keep an answer alive for longer.
        return [$kept['state'], abs(time() - $kept['at'])];
    }
}
