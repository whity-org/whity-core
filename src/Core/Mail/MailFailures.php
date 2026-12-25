<?php

declare(strict_types=1);

namespace Whity\Core\Mail;

use Whity\Core\Settings\GlobalSettingsRepository;

/**
 * How many emails could not be sent lately, and when the last one failed, for
 * the operator's email settings page (WHIT-2074). An email that leaves after
 * the page has answered has nobody else to tell.
 *
 * A count and two times, never an address or a subject. Stored under an
 * internal key that is not in the settings registry, like
 * {@see \Whity\Core\Scheduler\SchedulerHeartbeat}.
 */
final class MailFailures
{
    public const KEY = 'mail.failures';
    private const WINDOW_SECONDS = 86400;

    /** @param (\Closure(): int)|null $clock */
    public function __construct(
        private readonly GlobalSettingsRepository $globals,
        private readonly ?\Closure $clock = null,
    ) {
    }

    /** Never throws: the caller already has a failure to report. */
    public function note(): void
    {
        try {
            $now = $this->now();
            $seen = $this->stored();
            $this->globals->set(self::KEY, (string) json_encode([
                'since' => $seen['since'] ?? $now,
                'count' => ($seen['count'] ?? 0) + 1,
                'last' => $now,
            ]));
        } catch (\Throwable $e) {
            \Whity\Core\Log\ScrubbedErrorLog::failure('[mail] could not note a failed send', $e);
        }
    }

    /** @return array{count: int, last_at: string}|null those of the last 24 hours */
    public function recent(): ?array
    {
        $seen = $this->stored();

        return $seen === null ? null : ['count' => $seen['count'], 'last_at' => gmdate('Y-m-d\TH:i:s\Z', $seen['last'])];
    }

    /** @return array{since: int, count: int, last: int}|null */
    private function stored(): ?array
    {
        $value = json_decode((string) $this->globals->get(self::KEY), true);
        if (!is_array($value) || !is_int($value['since'] ?? null) || !is_int($value['count'] ?? null) || !is_int($value['last'] ?? null)) {
            return null;
        }

        return $this->now() - $value['since'] >= self::WINDOW_SECONDS
            ? null
            : ['since' => $value['since'], 'count' => $value['count'], 'last' => $value['last']];
    }

    private function now(): int
    {
        return $this->clock === null ? time() : ($this->clock)();
    }
}
