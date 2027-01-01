<?php

declare(strict_types=1);

namespace Whity\Core\ProblemReports;

use PDO;
use Whity\Core\Db\DbBool;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Storage\StoredFiles;
use Whity\Core\Storage\UnusedFiles;
use Whity\Database\SequenceCounters;
use Whity\Storage\StorageDriverInterface;

/**
 * The problems people report (WHIT-2180).
 *
 * A report belongs to one workspace, and every read and write here names it.
 * The two that don't are marked: the platform administrators' read, which finds
 * only what an admin passed on, and the clean-up.
 *
 * A report goes {@see self::CLOSED_DAYS} days after it was closed, and
 * {@see self::KEPT_DAYS} days after it was sent whatever its status. Its
 * picture goes with it, at once.
 *
 * @phpstan-type Report array{id: int, tenant_id: int, number: int, status: string, reporter_profile_id: ?int, reporter_email: ?string, words: string, language: string, page: ?string, doing: ?string, steps: list<array<string, mixed>>, browser: ?string, device: ?string, screen_width: ?int, screen_height: ?int, app_version: ?string, picture_file_id: ?int, passed_on_at: ?string, passed_on_by: ?int, passed_on_picture: bool, created_at: string, closed_at: ?string}
 */
final class ProblemReports
{
    public const NEW = 'new';
    public const LOOKING = 'looking';
    public const CLOSED = 'closed';
    public const STATUSES = [self::NEW, self::LOOKING, self::CLOSED];
    public const CLOSED_DAYS = 90;
    public const KEPT_DAYS = 365;

    private const COUNTER = 'problem_report';
    /** The first report of a workspace is P-1001. */
    private const BEFORE_FIRST = 1000;
    private const SEGMENT = 'problem-reports';
    private const COLUMNS = 'r.id, r.tenant_id, r.number, r.status, r.reporter_profile_id, r.reporter_email, r.words, r.language, r.page, r.doing, r.steps, r.browser, r.device,
        r.screen_width, r.screen_height, r.app_version, r.picture_file_id, r.passed_on_at, r.passed_on_by, r.passed_on_picture, r.created_at, r.closed_at';

    /** @param \Closure(): \DateTimeImmutable $clock */
    public function __construct(
        private readonly PDO $db,
        private readonly StorageDriverInterface $storage,
        private readonly \Closure $clock,
    ) {
    }

    /** "P-1041", as people say it. */
    public static function label(int $number): string
    {
        return 'P-' . $number;
    }

    /**
     * @param array{words: string, language: string, page: ?string, doing: ?string, steps: list<array<string, int|string|null>>, browser: ?string, device: ?string, screen_width: ?int, screen_height: ?int, app_version: ?string} $facts
     * @param array{bytes: string, type: string, extension: string}|null $picture redrawn by {@see ReportPicture}
     * @return Report
     */
    public function add(int $tenantId, ?int $profileId, ?string $email, array $facts, ?array $picture): array
    {
        $stored = $picture === null ? null : StoredFiles::store($this->storage, $tenantId, self::SEGMENT, 'pictures', $picture['bytes'], $picture['type'], $picture['extension']);
        $this->db->beginTransaction();
        try {
            $fileId = $stored === null ? null : StoredFiles::remember($this->db, $tenantId, StoredFiles::PROBLEM_PICTURE, $stored, null, $profileId);
            $number = self::BEFORE_FIRST + (new SequenceCounters($this->db))->next($tenantId, self::COUNTER);
            $this->db->prepare(
                'INSERT INTO problem_reports (tenant_id, number, status, reporter_profile_id, reporter_email, words, language, page, doing, steps,
                                              browser, device, screen_width, screen_height, app_version, picture_file_id, created_at)
                 VALUES (:tenant_id, :number, :status, :profile, :email, :words, :language, :page, :doing, :steps,
                         :browser, :device, :width, :height, :version, :picture, :now)'
            )->execute([
                ':tenant_id' => $tenantId, ':number' => $number, ':status' => self::NEW, ':profile' => $profileId, ':email' => $email,
                ':words' => $facts['words'], ':language' => $facts['language'], ':page' => $facts['page'], ':doing' => $facts['doing'],
                ':steps' => json_encode($facts['steps'], JSON_THROW_ON_ERROR), ':browser' => $facts['browser'], ':device' => $facts['device'],
                ':width' => $facts['screen_width'], ':height' => $facts['screen_height'], ':version' => $facts['app_version'],
                ':picture' => $fileId, ':now' => $this->now(),
            ]);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            if ($stored !== null) {
                try {
                    $this->storage->delete($stored['storage_key']);
                } catch (\Throwable $left) {
                    ScrubbedErrorLog::failure('[problem-reports] a picture without a report could not be deleted', $left);
                }
            }
            throw $e;
        }

        return $this->find($tenantId, $number) ?? throw new \RuntimeException('A report that was just added is gone.');
    }

    /** @return Report|null */
    public function find(int $tenantId, int $number): ?array
    {
        $stmt = $this->db->prepare('SELECT ' . self::COLUMNS . ' FROM problem_reports r WHERE r.tenant_id = :tenant_id AND r.number = :number');
        $stmt->execute([':tenant_id' => $tenantId, ':number' => $number]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? self::row($row) : null;
    }

    /** @return Report|null the person's own; anybody else's is not there */
    public function findOwn(int $tenantId, int $number, int $profileId): ?array
    {
        $report = $this->find($tenantId, $number);

        return $report !== null && $report['reporter_profile_id'] === $profileId ? $report : null;
    }

    /** @return list<Report> newest first */
    public function page(int $tenantId, bool $closed, int $limit, int $offset): array
    {
        $stmt = $this->db->prepare(
            'SELECT ' . self::COLUMNS . ' FROM problem_reports r
              WHERE r.tenant_id = :tenant_id AND r.status ' . ($closed ? '=' : '<>') . " 'closed'
              ORDER BY r.created_at DESC, r.id DESC LIMIT " . $limit . ' OFFSET ' . $offset
        );
        $stmt->execute([':tenant_id' => $tenantId]);

        return array_values(array_map(self::row(...), $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /** @return array{new: int, open: int, closed: int} */
    public function counts(int $tenantId): array
    {
        $stmt = $this->db->prepare('SELECT status, COUNT(*) AS how_many FROM problem_reports WHERE tenant_id = :tenant_id GROUP BY status');
        $stmt->execute([':tenant_id' => $tenantId]);
        $by = array_map(intval(...), array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'how_many', 'status'));

        return ['new' => $by[self::NEW] ?? 0, 'open' => ($by[self::NEW] ?? 0) + ($by[self::LOOKING] ?? 0), 'closed' => $by[self::CLOSED] ?? 0];
    }

    /** @return bool whether it changed: a report already in this status keeps its closing time */
    public function setStatus(int $tenantId, int $number, string $status): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE problem_reports SET status = :status, closed_at = :closed_at WHERE tenant_id = :tenant_id AND number = :number AND status <> :same'
        );
        $stmt->execute([
            ':status' => $status, ':closed_at' => $status === self::CLOSED ? $this->now() : null,
            ':tenant_id' => $tenantId, ':number' => $number, ':same' => $status,
        ]);

        return $stmt->rowCount() > 0;
    }

    /** @param Report $report */
    public function answer(array $report, int $authorId, bool $fromTeam, string $body): void
    {
        $this->db->prepare(
            'INSERT INTO problem_report_answers (tenant_id, report_id, author_profile_id, from_team, body, created_at)
             VALUES (:tenant_id, :report_id, :author, ' . ($fromTeam ? 'TRUE' : 'FALSE') . ', :body, :now)'
        )->execute([':tenant_id' => $report['tenant_id'], ':report_id' => $report['id'], ':author' => $authorId, ':body' => $body, ':now' => $this->now()]);
    }

    /**
     * @param Report $report
     * @return list<array{id: int, from_team: bool, author_profile_id: ?int, body: string, at: string}>
     */
    public function answers(array $report): array
    {
        $stmt = $this->db->prepare(
            'SELECT id, from_team, author_profile_id, body, created_at FROM problem_report_answers WHERE tenant_id = :tenant_id AND report_id = :report_id ORDER BY id'
        );
        $stmt->execute([':tenant_id' => $report['tenant_id'], ':report_id' => $report['id']]);

        return array_values(array_map(static fn (array $a): array => [
            'id' => (int) $a['id'],
            'from_team' => DbBool::of($a['from_team']),
            'author_profile_id' => $a['author_profile_id'] === null ? null : (int) $a['author_profile_id'],
            'body' => (string) $a['body'],
            'at' => self::time((string) $a['created_at']),
        ], $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /**
     * Let the platform administrators read this report.
     *
     * @return bool false when it was passed on already, and nothing changed
     */
    public function passOn(int $tenantId, int $number, int $by, bool $withPicture): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE problem_reports SET passed_on_at = :now, passed_on_by = :by, passed_on_picture = ' . ($withPicture ? 'TRUE' : 'FALSE') . '
              WHERE tenant_id = :tenant_id AND number = :number AND passed_on_at IS NULL'
        );
        $stmt->execute([':now' => $this->now(), ':by' => $by, ':tenant_id' => $tenantId, ':number' => $number]);

        return $stmt->rowCount() > 0;
    }

    /** @return array{items: list<Report>, total: int} passed on to the platform administrators, newest first */
    public function passedOnPage(int $limit, int $offset): array
    {
        // @tenant-guard-ignore: read by the platform administrators only, across workspaces; it finds only what a workspace's admin passed on to them
        $stmt = $this->db->prepare('SELECT ' . self::COLUMNS . ' FROM problem_reports r WHERE r.passed_on_at IS NOT NULL ORDER BY r.passed_on_at DESC, r.id DESC LIMIT ' . $limit . ' OFFSET ' . $offset);
        $stmt->execute();
        $items = array_values(array_map(self::row(...), $stmt->fetchAll(PDO::FETCH_ASSOC)));
        // @tenant-guard-ignore: the same, counted
        $total = $this->db->query('SELECT COUNT(*) FROM problem_reports WHERE passed_on_at IS NOT NULL');

        return ['items' => $items, 'total' => $total === false ? 0 : (int) $total->fetchColumn()];
    }

    /** @return Report|null only when it was passed on */
    public function findPassedOn(int $id): ?array
    {
        // @tenant-guard-ignore: read by the platform administrators only, across workspaces; it finds only what a workspace's admin passed on to them
        $stmt = $this->db->prepare('SELECT ' . self::COLUMNS . ' FROM problem_reports r WHERE r.id = :id AND r.passed_on_at IS NOT NULL');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? self::row($row) : null;
    }

    /**
     * @param Report $report
     * @return array{bytes: string, type: string}|null
     */
    public function picture(array $report): ?array
    {
        if ($report['picture_file_id'] === null) {
            return null;
        }
        $stmt = $this->db->prepare('SELECT storage_key, content_type FROM stored_files WHERE tenant_id = :tenant_id AND id = :id AND kind = :kind');
        $stmt->execute([':tenant_id' => $report['tenant_id'], ':id' => $report['picture_file_id'], ':kind' => StoredFiles::PROBLEM_PICTURE]);
        $file = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($file) ? ['bytes' => $this->storage->get((string) $file['storage_key']), 'type' => (string) $file['content_type']] : null;
    }

    /**
     * The report, its answers and its picture, for everybody.
     *
     * @param Report $report
     */
    public function delete(array $report): void
    {
        self::remove($this->db, [$report]);
        if ($report['picture_file_id'] !== null) {
            $this->deletePicture($report['tenant_id'], $report['picture_file_id']);
        }
    }

    /**
     * Everything a person reported, in every workspace: their account is being
     * deleted. The pictures are out of reach at once; the clean-up deletes them
     * within the hour.
     */
    public static function forgetPerson(PDO $db, int $profileId): void
    {
        // @tenant-guard-ignore: the person's OWN reports across every workspace; each is removed within its own.
        $stmt = $db->prepare('SELECT id, tenant_id, picture_file_id FROM problem_reports WHERE reporter_profile_id = :profile');
        $stmt->execute([':profile' => $profileId]);
        self::remove($db, array_values(array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'tenant_id' => (int) $r['tenant_id'],
            'picture_file_id' => $r['picture_file_id'] === null ? null : (int) $r['picture_file_id'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC))));
    }

    /**
     * Delete what is past its time, and pictures whose report is gone.
     *
     * @return array{reports: int, pictures: int, failed: int}
     */
    public function cleanUp(): array
    {
        $now = ($this->clock)()->setTimezone(new \DateTimeZone('UTC'));
        $done = ['reports' => 0, 'pictures' => 0, 'failed' => 0];
        // @tenant-guard-ignore: the clean-up lists the due reports of every workspace, then deletes each within its own.
        $due = $this->db->prepare('SELECT id, tenant_id, picture_file_id FROM problem_reports WHERE closed_at <= :closed OR created_at <= :sent ORDER BY id');
        $due->execute([
            ':closed' => $now->modify('-' . self::CLOSED_DAYS . ' days')->format('Y-m-d H:i:s'),
            ':sent' => $now->modify('-' . self::KEPT_DAYS . ' days')->format('Y-m-d H:i:s'),
        ]);
        foreach ($due->fetchAll(PDO::FETCH_ASSOC) as $row) {
            try {
                self::remove($this->db, [['id' => (int) $row['id'], 'tenant_id' => (int) $row['tenant_id'], 'picture_file_id' => $row['picture_file_id'] === null ? null : (int) $row['picture_file_id']]]);
                $done['reports']++;
            } catch (\Throwable $e) {
                $done['failed']++;
                ScrubbedErrorLog::failure('[problem-reports] a report past its time could not be deleted', $e);
            }
        }
        // @tenant-guard-ignore: pictures left by the above, by a deleted account, or when the storage was away; each is deleted within its own workspace.
        $left = $this->db->prepare('SELECT id, tenant_id FROM stored_files WHERE kind = :kind AND unused_since IS NOT NULL ORDER BY id');
        $left->execute([':kind' => StoredFiles::PROBLEM_PICTURE]);
        foreach ($left->fetchAll(PDO::FETCH_ASSOC) as $file) {
            $done[$this->deletePicture((int) $file['tenant_id'], (int) $file['id']) ? 'pictures' : 'failed']++;
        }

        return $done;
    }

    /**
     * When this report goes by itself, as things stand.
     *
     * @param Report $report
     */
    public static function goesAt(array $report): string
    {
        $sent = new \DateTimeImmutable($report['created_at'])->modify('+' . self::KEPT_DAYS . ' days');
        $closed = $report['closed_at'] === null ? $sent : new \DateTimeImmutable($report['closed_at'])->modify('+' . self::CLOSED_DAYS . ' days');

        return min($sent, $closed)->format('Y-m-d\TH:i:s\Z');
    }

    /** The time a report would be passed on, if it were now. */
    public function at(): string
    {
        return self::time($this->now());
    }

    /** @param list<array{id: int, tenant_id: int, picture_file_id: ?int, ...}> $reports */
    private static function remove(PDO $db, array $reports): void
    {
        $own = !$db->inTransaction();
        if ($own) {
            $db->beginTransaction();
        }
        try {
            foreach ($reports as $report) {
                $which = [':tenant_id' => $report['tenant_id'], ':id' => $report['id']];
                $db->prepare('DELETE FROM problem_report_answers WHERE tenant_id = :tenant_id AND report_id = :id')->execute($which);
                $db->prepare('DELETE FROM problem_reports WHERE tenant_id = :tenant_id AND id = :id')->execute($which);
                if ($report['picture_file_id'] !== null) {
                    StoredFiles::setAside($db, $report['tenant_id'], [$report['picture_file_id']]);
                }
            }
            if ($own) {
                $db->commit();
            }
        } catch (\Throwable $e) {
            if ($own) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    private function deletePicture(int $tenantId, int $fileId): bool
    {
        try {
            return (new UnusedFiles($this->db, $this->storage))->delete($tenantId, $fileId);
        } catch (\Throwable $e) {
            // Nobody can reach it any more, and the next clean-up tries again.
            ScrubbedErrorLog::failure('[problem-reports] a picture could not be deleted yet', $e);

            return false;
        }
    }

    private function now(): string
    {
        return ($this->clock)()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private static function time(string $stored): string
    {
        return new \DateTimeImmutable($stored, new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * @param array<string, mixed> $r
     * @return Report
     */
    private static function row(array $r): array
    {
        $int = static fn (string $column): ?int => $r[$column] === null ? null : (int) $r[$column];
        $text = static fn (string $column): ?string => $r[$column] === null ? null : (string) $r[$column];
        $time = static fn (string $column): ?string => $r[$column] === null ? null : self::time((string) $r[$column]);
        $steps = json_decode((string) $r['steps'], true);

        return [
            'id' => (int) $r['id'],
            'tenant_id' => (int) $r['tenant_id'],
            'number' => (int) $r['number'],
            'status' => (string) $r['status'],
            'reporter_profile_id' => $int('reporter_profile_id'),
            'reporter_email' => $text('reporter_email'),
            'words' => (string) $r['words'],
            'language' => (string) $r['language'],
            'page' => $text('page'),
            'doing' => $text('doing'),
            'steps' => is_array($steps) ? array_values($steps) : [],
            'browser' => $text('browser'),
            'device' => $text('device'),
            'screen_width' => $int('screen_width'),
            'screen_height' => $int('screen_height'),
            'app_version' => $text('app_version'),
            'picture_file_id' => $int('picture_file_id'),
            'passed_on_at' => $time('passed_on_at'),
            'passed_on_by' => $int('passed_on_by'),
            'passed_on_picture' => DbBool::of($r['passed_on_picture']),
            'created_at' => self::time((string) $r['created_at']),
            'closed_at' => $time('closed_at'),
        ];
    }
}
