<?php

declare(strict_types=1);

namespace Whity\Core\Chat\PrivateChats;

use PDO;
use Whity\Core\Chat\ChatException;
use Whity\Core\Db\DbBool;

/**
 * What a member of staff chose for private messages to them (WHIT-1743, design
 * section 51 §6, §9): whether they take them, a sentence of their own, and when
 * they usually answer. Nobody else can set it, and nobody can force it on.
 *
 * @phpstan-type Chosen array{takes_messages: bool, note: string|null, usual_days: list<int>|null, usual_from: string|null, usual_to: string|null}
 */
final class PrivateChatStaff
{
    private const USUAL = ['takes_messages' => true, 'note' => null, 'usual_days' => null, 'usual_from' => null, 'usual_to' => null];

    /** @param \Closure(int): \DateTimeZone $zone the workspace's time zone */
    public function __construct(private readonly PDO $db, private readonly \Closure $zone)
    {
    }

    /** @return Chosen days are 0 (Sunday) to 6 */
    public function of(int $tenantId, int $profileId): array
    {
        $stmt = $this->db->prepare(
            'SELECT takes_messages, note, usual_days, usual_from, usual_to FROM private_chat_staff WHERE tenant_id = :tid AND profile_id = :pid'
        );
        $stmt->execute([':tid' => $tenantId, ':pid' => $profileId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return self::USUAL;
        }

        return [
            'takes_messages' => DbBool::of($row['takes_messages']),
            'note' => $row['note'] === null ? null : (string) $row['note'],
            'usual_days' => $row['usual_days'] === null ? null : array_map(intval(...), explode(',', (string) $row['usual_days'])),
            'usual_from' => $row['usual_from'] === null ? null : (string) $row['usual_from'],
            'usual_to' => $row['usual_to'] === null ? null : (string) $row['usual_to'],
        ];
    }

    /**
     * @param array<mixed> $changes any of the choices; the others stay. The three about usual hours are all given or all null
     * @return Chosen
     */
    public function change(int $tenantId, int $profileId, array $changes): array
    {
        if (array_diff_key($changes, self::USUAL) !== []) {
            throw new ChatException('That is not a choice about private messages.');
        }
        $now = $changes + $this->of($tenantId, $profileId);
        if (!is_bool($now['takes_messages'])) {
            throw new ChatException('takes_messages is true or false.');
        }
        $note = is_string($now['note']) ? trim($now['note']) : $now['note'];
        if ($note !== null && (!is_string($note) || mb_strlen($note) > 280)) {
            throw new ChatException('The sentence is too long (280 characters at most).', reason: 'note_too_long', values: ['max' => 280]);
        }
        [$days, $from, $to] = self::hours($now['usual_days'], $now['usual_from'], $now['usual_to']);

        $stmt = $this->db->prepare(
            'INSERT INTO private_chat_staff (tenant_id, profile_id, takes_messages, note, usual_days, usual_from, usual_to, updated_at)
             VALUES (:tid, :pid, :takes, :note, :days, :from, :to, NOW())
             ON CONFLICT (tenant_id, profile_id) DO UPDATE SET takes_messages = excluded.takes_messages, note = excluded.note,
                    usual_days = excluded.usual_days, usual_from = excluded.usual_from, usual_to = excluded.usual_to, updated_at = excluded.updated_at'
        );
        $stmt->bindValue(':tid', $tenantId, PDO::PARAM_INT);
        $stmt->bindValue(':pid', $profileId, PDO::PARAM_INT);
        $stmt->bindValue(':takes', $now['takes_messages'], PDO::PARAM_BOOL);
        foreach ([':note' => $note === '' ? null : $note, ':days' => $days === null ? null : implode(',', $days), ':from' => $from, ':to' => $to] as $key => $value) {
            $stmt->bindValue($key, $value, $value === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        }
        $stmt->execute();

        return $this->of($tenantId, $profileId);
    }

    /**
     * What a private person is told about when an answer may come, in the
     * workspace's time. It promises nothing.
     *
     * @param Chosen $chose
     * @return array{days: list<int>, from: string, to: string, now: bool, next: string}|null `next` is when the hours begin next, in UTC
     */
    public function usual(int $tenantId, array $chose, ?int $at = null): ?array
    {
        if ($chose['usual_days'] === null || $chose['usual_from'] === null || $chose['usual_to'] === null) {
            return null;
        }
        $here = (new \DateTimeImmutable('@' . ($at ?? time())))->setTimezone(($this->zone)($tenantId));
        $clock = $here->format('H:i');
        $now = in_array((int) $here->format('w'), $chose['usual_days'], true) && $clock >= $chose['usual_from'] && $clock < $chose['usual_to'];
        [$hour, $minute] = array_map(intval(...), explode(':', $chose['usual_from']));
        $next = $here;
        for ($ahead = 0; $ahead <= 7; $ahead++) {
            $next = $here->add(new \DateInterval("P{$ahead}D"))->setTime($hour, $minute);
            if ($next > $here && in_array((int) $next->format('w'), $chose['usual_days'], true)) {
                break;
            }
        }

        return [
            'days' => $chose['usual_days'],
            'from' => $chose['usual_from'],
            'to' => $chose['usual_to'],
            'now' => $now,
            'next' => gmdate('Y-m-d\TH:i:s\Z', $next->getTimestamp()),
        ];
    }

    /** @return array{0: list<int>|null, 1: string|null, 2: string|null} */
    private static function hours(mixed $days, mixed $from, mixed $to): array
    {
        if ($days === null && $from === null && $to === null) {
            return [null, null, null];
        }
        $time = '/^([01]\d|2[0-3]):[0-5]\d$/D';
        if (!is_array($days) || $days === [] || !is_string($from) || !is_string($to)
            || preg_match($time, $from) !== 1 || preg_match($time, $to) !== 1 || $from >= $to) {
            throw new ChatException('Say the days, and from when until when on the same day.', reason: 'usual_times');
        }
        $clean = [];
        foreach ($days as $day) {
            if (!is_int($day) || $day < 0 || $day > 6) {
                throw new ChatException('A day is a number from 0 (Sunday) to 6 (Saturday).');
            }
            $clean[$day] = $day;
        }
        sort($clean);

        return [$clean, $from, $to];
    }
}
