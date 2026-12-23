<?php

declare(strict_types=1);

namespace Whity\Core\Look;

use PDO;

/**
 * What is measured while looks are compared (WHIT-1819, design section 55
 * "What is measured"): how long a named job takes and whether it is finished,
 * errors in the browser, and one question. Everything counts for the look a
 * person was given first, whatever they chose since.
 *
 * A job's start gives the browser a signed note with the server's own time in
 * it. The end hands it back, so a time can't be made up and no row says who
 * worked on what.
 */
final class LookMeasures
{
    /** Days with a look before the question. */
    public const ASK_AFTER_DAYS = 14;
    /** Names of jobs in one comparison: enough for every product, and an end to made-up ones. */
    private const MOST_JOBS = 40;
    private const MOST_NOTE = 1000;
    private const LONGEST = 86_400;

    /**
     * @param \Closure(): string $today the day it is for the installation, Y-m-d
     * @param \Closure(): int    $now
     */
    public function __construct(
        private readonly PDO $db,
        private readonly LookForPerson $person,
        private readonly string $secret,
        private readonly \Closure $today,
        private readonly \Closure $now,
    ) {
    }

    /** The note to hand back at the end; null for somebody outside a comparison, whose work isn't measured. */
    public function start(int $tenantId, int $profileId, string $job): ?string
    {
        if (preg_match('/^[A-Za-z][A-Za-z0-9]{0,39}:[a-z][a-z0-9-]{0,38}$/D', $job) !== 1) {
            throw new LookRefused('Name the job as Plugin:job-id.', 422);
        }
        $given = $this->person->given($tenantId, $profileId);
        if ($given === null || !$this->mayCount($given['id'], $job)) {
            return null;
        }
        LookCounts::add($this->db, $given['id'], $given['look'], $job, ($this->today)());
        $note = implode('|', [$given['id'], $given['look'], $job, ($this->now)(), bin2hex(random_bytes(6))]);

        return rtrim(strtr(base64_encode($note), '+/', '-_'), '=') . '.' . $this->sign($note);
    }

    public function finish(int $tenantId, int $profileId, string $token): void
    {
        [$note, $signature] = explode('.', $token, 2) + ['', ''];
        $note = (string) base64_decode(strtr($note, '-_', '+/'), true);
        if (!hash_equals($this->sign($note), $signature)) {
            throw new LookRefused('This job was not started here.', 422);
        }
        [$id, $look, $job, $began] = explode('|', $note) + ['', '', '', ''];
        $given = $this->person->given($tenantId, $profileId);
        $seconds = ($this->now)() - (int) $began;
        // A page left open overnight says nothing about the look.
        if ($given !== null && $given['id'] === (int) $id && $given['look'] === $look && $seconds >= 0 && $seconds <= self::LONGEST) {
            LookCounts::add($this->db, $given['id'], $look, $job, ($this->today)(), LookCounts::band($seconds));
        }
    }

    public function error(int $tenantId, int $profileId): void
    {
        $given = $this->person->given($tenantId, $profileId);
        if ($given !== null) {
            LookCounts::add($this->db, $given['id'], $given['look'], LookCounts::ERRORS, ($this->today)());
        }
    }

    /** The one question. No number is "Not now", an answer too: nobody is asked twice. */
    public function answer(int $tenantId, int $profileId, ?int $ease, string $note): void
    {
        if ($ease !== null && ($ease < 1 || $ease > 5)) {
            throw new LookRefused('Choose a number from 1 to 5.', 422, ['ease' => 'Choose a number from 1 to 5.']);
        }
        $note = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $note));
        if (!mb_check_encoding($note, 'UTF-8') || mb_strlen($note) > self::MOST_NOTE) {
            throw new LookRefused('Write up to ' . self::MOST_NOTE . ' characters.', 422, ['note' => 'Write up to ' . self::MOST_NOTE . ' characters.']);
        }
        $given = $this->person->given($tenantId, $profileId) ?? throw new LookRefused('There is nothing to answer.', 404);
        $this->db->prepare('UPDATE look_comparison_people SET asked_on = :today, ease = :ease, note = :note WHERE comparison_id = :id AND profile_id = :pid AND asked_on IS NULL')
            ->execute([':today' => ($this->today)(), ':ease' => $ease, ':note' => $ease === null || $note === '' ? null : $note, ':id' => $given['id'], ':pid' => $profileId]);
    }

    private function mayCount(int $comparisonId, string $job): bool
    {
        $stmt = $this->db->prepare('SELECT DISTINCT job FROM look_comparison_jobs WHERE comparison_id = :id');
        $stmt->execute([':id' => $comparisonId]);
        $jobs = $stmt->fetchAll(PDO::FETCH_COLUMN);

        return in_array($job, $jobs, true) || count($jobs) < self::MOST_JOBS;
    }

    private function sign(string $note): string
    {
        return hash_hmac('sha256', 'look-job|' . $note, $this->secret);
    }
}
