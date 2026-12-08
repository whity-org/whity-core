<?php

declare(strict_types=1);

namespace Whity\Core\Notification;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * When a person's devices stay quiet (design section 47 §6, WHIT-1499).
 *
 * Quiet hours are the person's own, in every workspace: from one time to
 * another each day, in their time zone, and whole days off. A status can pause
 * notifications too, in its workspace, for as long as it lasts.
 *
 * Only pushes stop, whatever they are about. The Inbox and Chat fill as usual,
 * and security notifications always come ({@see Push\PushTransport::send()}).
 */
final class QuietHours
{
    public const DEFAULTS = ['on' => false, 'from' => '20:00', 'to' => '08:00', 'days_off' => [], 'time_zone' => null];

    public function __construct(private readonly PDO $db)
    {
    }

    /** @return array{on: bool, from: string, to: string, days_off: list<int>, time_zone: string|null} */
    public function of(int $profileId): array
    {
        $stmt = $this->db->prepare('SELECT quiet_hours FROM profiles WHERE id = :id');
        $stmt->execute([':id' => $profileId]);
        $raw = $stmt->fetchColumn();
        $saved = is_string($raw) ? json_decode($raw, true) : null;

        return (is_array($saved) ? self::clean($saved) : null) ?? self::DEFAULTS;
    }

    /**
     * @param array<mixed> $input
     * @return array{on: bool, from: string, to: string, days_off: list<int>, time_zone: string|null}|null null when it makes no sense
     */
    public function save(int $profileId, array $input): ?array
    {
        $clean = self::clean($input);
        if ($clean === null) {
            return null;
        }
        $this->db->prepare('UPDATE profiles SET quiet_hours = :q WHERE id = :id')
            ->execute([':q' => json_encode($clean, JSON_THROW_ON_ERROR), ':id' => $profileId]);

        return $clean;
    }

    /** Whether nothing should be pushed to this person now. */
    public function isQuiet(int $tenantId, int $profileId, int $now): bool
    {
        if (self::covers($this->of($profileId), $now)) {
            return true;
        }
        $stmt = $this->db->prepare(
            'SELECT 1 FROM chat_profile_settings
              WHERE tenant_id = :tid AND profile_id = :pid AND status_paused = TRUE AND (status_until IS NULL OR status_until > :now)'
        );
        $stmt->execute([':tid' => $tenantId, ':pid' => $profileId, ':now' => gmdate('Y-m-d H:i:s', $now)]);

        return $stmt->fetchColumn() !== false;
    }

    /** @param array{on: bool, from: string, to: string, days_off: list<int>, time_zone: string|null} $hours */
    public static function covers(array $hours, int $now): bool
    {
        if (!$hours['on'] || $hours['time_zone'] === null) {
            return false;
        }
        $local = (new DateTimeImmutable('@' . $now))->setTimezone(new DateTimeZone($hours['time_zone']));
        if (in_array((int) $local->format('w'), $hours['days_off'], true)) {
            return true;
        }
        $time = $local->format('H:i');
        ['from' => $from, 'to' => $to] = $hours;

        // 20:00 to 08:00 goes over midnight; the same time twice is no hours at all.
        return $from <= $to ? $time >= $from && $time < $to : $time >= $from || $time < $to;
    }

    /**
     * @param array<mixed> $input
     * @return array{on: bool, from: string, to: string, days_off: list<int>, time_zone: string|null}|null
     */
    private static function clean(array $input): ?array
    {
        $from = $input['from'] ?? null;
        $to = $input['to'] ?? null;
        $zone = $input['time_zone'] ?? null;
        $days = $input['days_off'] ?? [];
        if (!self::isTime($from) || !self::isTime($to) || !is_array($days)) {
            return null;
        }
        if ($zone !== null && (!is_string($zone) || !self::isZone($zone))) {
            return null;
        }
        $on = ($input['on'] ?? false) === true;
        if ($on && $zone === null) {
            return null;
        }
        $off = [];
        foreach ($days as $day) {
            if (!is_int($day) || $day < 0 || $day > 6) {
                return null;
            }
            $off[$day] = $day;
        }
        sort($off);

        return ['on' => $on, 'from' => $from, 'to' => $to, 'days_off' => $off, 'time_zone' => $zone];
    }

    /** @phpstan-assert-if-true string $time */
    private static function isTime(mixed $time): bool
    {
        return is_string($time) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $time) === 1;
    }

    /** A named zone (Asia/Amman), which knows its own clock changes; browsers also send older names. */
    private static function isZone(string $zone): bool
    {
        return in_array($zone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true);
    }
}
