<?php

declare(strict_types=1);

namespace Whity\Core\Printing;

use Closure;
use PDO;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Document\Render\PageImages;

/**
 * What waits to be printed and how it ended (WHIT-2155, whity-desktop ADR
 * 0011, section 5).
 *
 * waiting → sending (the computer took it) → sent, failed or unknown. A job
 * that nobody took in ten minutes is expired. There is no "printed": the most
 * a computer knows is that it passed the job on.
 *
 * A job is taken once. When the computer took it and never said how it went,
 * it may be on paper, so it becomes unknown and is never sent again by itself.
 *
 * Every way out goes through {@see self::end()}, which empties the document in
 * the same statement and writes one line to the activity log, without content.
 *
 * @phpstan-type Job array{id: int, tenant_id: int, computer_id: int, printer_id: int, profile_id: int, plugin: string|null, kind: string, copies: int, document_id: int|null, document_type: string|null, document_sha256: string|null, state: string, reason: string|null, expires_at: string, collected_at: string|null, ended_at: string|null, created_at: string, request_key: string, asked_sha256: string|null, printer_name: string, computer_name: string}
 * @phpstan-import-type Printer from Printers
 */
final class PrintJobs
{
    public const TEST = 'test';

    public const WAITING = 'waiting';
    public const SENDING = 'sending';
    public const SENT = 'sent';
    public const FAILED = 'failed';
    public const UNKNOWN = 'unknown';
    public const EXPIRED = 'expired';
    public const CANCELLED = 'cancelled';

    /** What a computer can say about a job it took. */
    public const RESULTS = [self::SENT, self::FAILED, self::UNKNOWN];
    /** Why a computer didn't print, in words Whity can translate. Anything else is `other`. */
    public const REASONS = ['printer_missing', 'printer_not_allowed', 'printer_refused', 'wrong_mode', 'bad_document', 'not_supported', 'interrupted', 'other'];

    public const EXPIRES_SECONDS = 600;
    /** How long a computer has to say how a job went. */
    public const ANSWER_SECONDS = 600;
    public const MAX_WAITING_PER_PRINTER = 50;
    public const MAX_DOCUMENT_BYTES = 10485760;
    public const DOCUMENT_TYPES = [PageImages::TYPE, LabelDocument::TYPE];
    private const KEEP_DAYS = 30;

    private const COLUMNS = 'j.id, j.tenant_id, j.computer_id, j.printer_id, j.profile_id, j.plugin, j.kind, j.copies, j.document_id, j.document_type, j.document_sha256,
        j.state, j.reason, j.expires_at, j.collected_at, j.ended_at, j.created_at, j.request_key, j.asked_sha256, COALESCE(p.name, p.system_name) AS printer_name, c.name AS computer_name';
    private const JOINS = 'FROM print_jobs j
        JOIN print_printers p ON p.id = j.printer_id AND p.tenant_id = j.tenant_id
        JOIN print_computers c ON c.id = j.computer_id AND c.tenant_id = j.tenant_id';

    /** @var Closure(): int */
    private readonly Closure $clock;

    /**
     * @param (Closure(int, int): void)|null $nudge tells a computer (workspace, computer) that a job waits
     * @param (Closure(): int)|null          $clock unix seconds; time() when null
     */
    public function __construct(
        private readonly PDO $db,
        private readonly Printers $printers,
        private readonly PrintAccess $access,
        private readonly ?AuditLoggerInterface $audit = null,
        private readonly ?Closure $nudge = null,
        ?Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
    }

    // ── Making one ───────────────────────────────────────────────────────

    /**
     * Puts a job in the printer's line. The same key from the same person finds
     * the job it already made, whatever became of it, for as long as ended jobs are
     * kept (30 days). For anything but the same print it is `key_reused`. A
     * plugin's key is the plugin's own: it finds its job whoever asks.
     *
     * @param Printer $printer
     * @param array{type: string, bytes: string}|(Closure(): (array{type: string, bytes: string}|string))|null $document
     *        what Whity made, or how to make it once nothing else is in the way (its refusal is this one's);
     *        null for a test page, which the computer draws
     * @param int|null    $documentId which stored document this is, for the activity log and the key
     * @param string|null $sha256     of what $document will make, when that is known before
     * @param string|null $asked      SHA-256 of what a plugin asked for, before it is drawn
     * @return array{job: Job, new: bool}|string the job, or why not
     */
    public function create(int $tenantId, int $profileId, array $printer, string $kind, string $key, int $copies = 1, array|Closure|null $document = null, ?string $plugin = null, ?int $documentId = null, ?string $sha256 = null, ?string $asked = null): array|string
    {
        $sha256 ??= is_array($document) ? hash('sha256', $document['bytes']) : null;
        $same = static fn (array $job): bool => $job['printer_id'] === $printer['id'] && $job['kind'] === $kind && $job['copies'] === $copies
            && $job['document_id'] === $documentId && $job['plugin'] === $plugin && $job['asked_sha256'] === $asked && ($sha256 === null || $job['document_sha256'] === $sha256);
        $find = fn (): ?array => $plugin === null ? $this->byKey($tenantId, $profileId, $key) : $this->ofPlugin($tenantId, $plugin, $key);
        $before = $find();
        if ($before !== null) {
            return $same($before) ? ['job' => $before, 'new' => false] : 'key_reused';
        }
        $refused = $this->access->refusal($tenantId, $profileId, $printer, $kind, $plugin);
        if ($refused !== null) {
            return $refused;
        }
        if ($kind !== self::TEST && $kind !== $printer['kind']) {
            return 'wrong_kind';
        }
        if ($copies < 1 || $copies > ($kind === self::TEST ? 1 : Printers::maxCopies($printer))) {
            return 'too_many_copies';
        }
        if (($document === null) !== ($kind === self::TEST)) {
            return 'bad_document';
        }
        $this->settle($tenantId);
        $waiting = $this->db->prepare("SELECT COUNT(*) FROM print_jobs WHERE tenant_id = :t AND printer_id = :p AND state = 'waiting'");
        $waiting->execute([':t' => $tenantId, ':p' => $printer['id']]);
        if ((int) $waiting->fetchColumn() >= self::MAX_WAITING_PER_PRINTER) {
            return 'line_full';
        }
        if ($document instanceof Closure) {
            $document = $document();
            if (is_string($document)) {
                return $document;
            }
        }
        if ($document !== null && (!in_array($document['type'], self::DOCUMENT_TYPES, true)
            || ($document['type'] === LabelDocument::TYPE) !== ($kind === Printers::LABEL) || $document['bytes'] === '' || strlen($document['bytes']) > self::MAX_DOCUMENT_BYTES)) {
            return 'bad_document';
        }

        $insert = $this->db->prepare(
            "INSERT INTO print_jobs (tenant_id, computer_id, printer_id, profile_id, plugin, request_key, asked_sha256, kind, copies, document_id, document_type, document_sha256, document, state, expires_at, created_at)
             VALUES (:t, :c, :p, :who, :plugin, :key, :asked, :kind, :copies, :document_id, :type, :sha, :document, 'waiting', :expires, :now)
             ON CONFLICT DO NOTHING"
        );
        $insert->execute([
            ':t' => $tenantId, ':c' => $printer['computer_id'], ':p' => $printer['id'], ':who' => $profileId, ':plugin' => $plugin,
            ':key' => $plugin === null ? $key : self::pluginKey($plugin, $key), ':asked' => $asked, ':kind' => $kind, ':copies' => $copies, ':document_id' => $documentId,
            ':type' => $document['type'] ?? null,
            ':sha' => $document === null ? null : hash('sha256', $document['bytes']),
            ':document' => $document === null ? null : base64_encode($document['bytes']),
            ':expires' => $this->at(self::EXPIRES_SECONDS), ':now' => $this->at(0),
        ]);
        $job = $find();
        if ($job === null) {
            throw new \RuntimeException('A print job was gone right after it was made.');
        }
        if ($insert->rowCount() !== 1) {
            // Two presses at the same moment: the other one made it.
            return $same($job) ? ['job' => $job, 'new' => false] : 'key_reused';
        }
        // Turning off writes first and cancels after; this looks again after it
        // wrote. So whichever came first, no job is left waiting behind it.
        $refused = $this->refusal($job);
        if ($refused !== null) {
            $this->end($job, self::CANCELLED, $refused);

            return $refused;
        }
        if ($this->nudge !== null) {
            ($this->nudge)($tenantId, $printer['computer_id']);
        }

        return ['job' => $job, 'new' => true];
    }

    // ── The computer's side ──────────────────────────────────────────────

    /**
     * The computer takes its oldest waiting job. Each is given out once, and
     * only while the person who asked may still print there.
     *
     * A computer asks for the next job after it answered for the one before. So
     * one it took and still owes an answer for never reached it, or its answer
     * was lost: it hears of that job again. It keeps the numbers of the jobs it
     * had, and answers for one it printed instead of printing it twice.
     *
     * @return Job|null
     */
    public function take(int $tenantId, int $computerId): ?array
    {
        $this->settle($tenantId);
        while (true) {
            $stmt = $this->db->prepare(
                'SELECT ' . self::COLUMNS . ' ' . self::JOINS . "
                  WHERE j.tenant_id = :t AND j.computer_id = :c AND (j.state = 'waiting' OR (j.state = 'sending' AND j.expires_at > :now))
                  ORDER BY CASE WHEN j.state = 'sending' THEN 0 ELSE 1 END, j.id LIMIT 1"
            );
            $stmt->execute([':t' => $tenantId, ':c' => $computerId, ':now' => $this->at(0)]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row === false) {
                return null;
            }
            $job = self::row($row);
            $refused = $this->refusal($job);
            if ($refused !== null) {
                // One it took may be on paper already.
                if (!$this->end($job, $job['state'] === self::SENDING ? self::UNKNOWN : self::CANCELLED, $refused)) {
                    return null;
                }
                continue;
            }
            if ($job['state'] === self::SENDING) {
                return $job;
            }
            $take = $this->db->prepare(
                "UPDATE print_jobs SET state = 'sending', collected_at = :now WHERE id = :id AND tenant_id = :t AND state = 'waiting'"
            );
            $take->execute([':now' => $this->at(0), ':id' => $job['id'], ':t' => $tenantId]);
            if ($take->rowCount() !== 1) {
                continue;
            }
            $job = ['state' => self::SENDING, 'collected_at' => $this->at(0)] + $job;
            // Turned off or removed at the same moment: it was not handed out yet.
            $refused = $this->refusal($job);
            if ($refused === null) {
                return $job;
            }
            $this->end($job, self::CANCELLED, $refused);
        }
    }

    /**
     * The document of a job the computer took and hasn't answered for, while the
     * person who asked may still print there.
     *
     * @return array{type: string, sha256: string, bytes: string}|null
     */
    public function document(int $tenantId, int $computerId, int $id): ?array
    {
        $job = $this->find($tenantId, $id);
        if ($job === null || $job['computer_id'] !== $computerId || $this->refusal($job) !== null) {
            return null;
        }
        $stmt = $this->db->prepare(
            "SELECT document_type, document_sha256, document FROM print_jobs
              WHERE id = :id AND tenant_id = :t AND computer_id = :c AND state = 'sending' AND document IS NOT NULL"
        );
        $stmt->execute([':id' => $id, ':t' => $tenantId, ':c' => $computerId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : [
            'type' => (string) $row['document_type'],
            'sha256' => (string) $row['document_sha256'],
            'bytes' => (string) base64_decode((string) $row['document'], true),
        ];
    }

    /**
     * The computer says how a job it took went. Saying it twice changes nothing,
     * and a late answer still replaces "may have printed".
     *
     * @return bool false when it isn't this computer's to answer for
     */
    public function answer(int $tenantId, int $computerId, int $id, string $state, ?string $reason): bool
    {
        $job = $this->find($tenantId, $id);
        if ($job === null || $job['computer_id'] !== $computerId || !in_array($state, self::RESULTS, true)) {
            return false;
        }
        if ($job['state'] === $state) {
            return true;
        }
        if (!in_array($job['state'], [self::SENDING, self::UNKNOWN], true)) {
            return false;
        }

        return $this->end($job, $state, $state === self::SENT ? null : (in_array($reason, self::REASONS, true) ? $reason : 'other'));
    }

    // ── Ending ───────────────────────────────────────────────────────────

    /** Takes back a job the computer hasn't taken yet. */
    public function cancel(int $tenantId, int $id, string $reason = 'by_person'): bool
    {
        $job = $this->find($tenantId, $id);

        return $job !== null && $job['state'] === self::WAITING && $this->end($job, self::CANCELLED, $reason);
    }

    /** A removed computer: what waits is cancelled, what it took may have printed. */
    public function endForComputer(int $tenantId, int $computerId): void
    {
        $this->endAll($tenantId, 'j.computer_id = :value', $computerId, 'computer_removed');
    }

    /** A printer that was turned off: the same. */
    public function cancelForPrinter(int $tenantId, int $printerId): void
    {
        $this->endAll($tenantId, 'j.printer_id = :value', $printerId, PrintAccess::PRINTER_OFF);
    }

    /** Printing was turned off for the workspace: the same. */
    public function cancelForWorkspace(int $tenantId): void
    {
        $this->endAll($tenantId, 'j.tenant_id = :value', $tenantId, PrintAccess::OFF);
    }

    /** Ends what ran out of time: what nobody took, and what a computer never answered for. */
    public function settle(int $tenantId): int
    {
        $ended = 0;
        $answerBy = $this->at(-self::ANSWER_SECONDS);
        foreach ($this->open($tenantId, 'j.tenant_id = :value', $tenantId) as $job) {
            if ($job['state'] === self::WAITING && $job['expires_at'] <= $this->at(0)) {
                $ended += $this->end($job, self::EXPIRED, 'computer_offline') ? 1 : 0;
            } elseif ($job['state'] === self::SENDING && (string) $job['collected_at'] <= $answerBy) {
                $ended += $this->end($job, self::UNKNOWN, 'no_answer') ? 1 : 0;
            }
        }

        return $ended;
    }

    /** Every workspace's: run by {@see PrintSweepJob}, so a document never outlives its job because nobody looked. */
    public function sweep(): int
    {
        // @tenant-guard-ignore: the scheduled sweep looks for workspaces with open jobs, then works in each by its id.
        $stmt = $this->db->prepare("SELECT DISTINCT tenant_id FROM print_jobs WHERE state IN ('waiting', 'sending') AND expires_at <= :now");
        $stmt->execute([':now' => $this->at(0)]);
        $ended = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $tenantId) {
            $ended += $this->settle((int) $tenantId);
        }
        // @tenant-guard-ignore: retention, the same for every workspace; ended jobs hold no document.
        $this->db->prepare('DELETE FROM print_jobs WHERE ended_at IS NOT NULL AND ended_at <= :cut')
            ->execute([':cut' => $this->at(-self::KEEP_DAYS * 86400)]);

        return $ended;
    }

    // ── Reading ──────────────────────────────────────────────────────────

    /** @return Job|null */
    public function find(int $tenantId, int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT ' . self::COLUMNS . ' ' . self::JOINS . ' WHERE j.tenant_id = :t AND j.id = :id');
        $stmt->execute([':t' => $tenantId, ':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : self::row($row);
    }

    /** @return list<Job> the newest first */
    public function recent(int $tenantId, int $limit = 20): array
    {
        $stmt = $this->db->prepare(
            'SELECT ' . self::COLUMNS . ' ' . self::JOINS . ' WHERE j.tenant_id = :t ORDER BY j.id DESC LIMIT ' . max(1, min(100, $limit))
        );
        $stmt->execute([':t' => $tenantId]);

        return array_values(array_map(self::row(...), $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /** @return Job|null */
    private function byKey(int $tenantId, int $profileId, string $key): ?array
    {
        $stmt = $this->db->prepare('SELECT ' . self::COLUMNS . ' ' . self::JOINS . ' WHERE j.tenant_id = :t AND j.profile_id = :who AND j.request_key = :key');
        $stmt->execute([':t' => $tenantId, ':who' => $profileId, ':key' => $key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : self::row($row);
    }

    /** @return Job|null what this plugin printed with this key, whoever asked */
    public function ofPlugin(int $tenantId, string $plugin, string $key): ?array
    {
        $stmt = $this->db->prepare('SELECT ' . self::COLUMNS . ' ' . self::JOINS . ' WHERE j.tenant_id = :t AND j.plugin = :plugin AND j.request_key = :key');
        $stmt->execute([':t' => $tenantId, ':plugin' => $plugin, ':key' => self::pluginKey($plugin, $key)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : self::row($row);
    }

    /** As it is stored. The space keeps it apart from people's own keys, which have none, and the name from other plugins'. */
    private static function pluginKey(string $plugin, string $key): string
    {
        return 'plugin ' . hash('sha256', $plugin . "\0" . $key);
    }

    /** @return list<Job> what waits or is being sent */
    private function open(int $tenantId, string $where, int $value): array
    {
        $stmt = $this->db->prepare(
            'SELECT ' . self::COLUMNS . ' ' . self::JOINS . " WHERE j.tenant_id = :t AND {$where} AND j.state IN ('waiting', 'sending') ORDER BY j.id"
        );
        $stmt->execute([':t' => $tenantId, ':value' => $value]);

        return array_values(array_map(self::row(...), $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /**
     * Why this job may not go out any more: the access was taken away, or the
     * printer now prints something else or fewer copies than it was made for.
     *
     * @param Job $job
     */
    private function refusal(array $job): ?string
    {
        $printer = $this->printers->find($job['tenant_id'], $job['printer_id']);
        if ($printer === null) {
            return PrintAccess::PRINTER_OFF;
        }
        $refused = $this->access->refusal($job['tenant_id'], $job['profile_id'], $printer, $job['kind'], $job['plugin']);
        if ($refused !== null || $job['kind'] === self::TEST) {
            return $refused;
        }

        return $job['kind'] !== $printer['kind'] || $job['copies'] > Printers::maxCopies($printer) ? 'printer_changed' : null;
    }

    /**
     * Ends what is open: what waits is cancelled, what a computer took may have
     * printed. Looks again for a job that a computer took meanwhile.
     */
    private function endAll(int $tenantId, string $where, int $value, string $reason): void
    {
        for ($i = 0; $i < 5 && ($open = $this->open($tenantId, $where, $value)) !== []; $i++) {
            foreach ($open as $job) {
                $this->end($job, $job['state'] === self::WAITING ? self::CANCELLED : self::UNKNOWN, $reason);
            }
        }
    }

    /**
     * Only from the state it was read in, so two that end it at once leave one line in the log.
     *
     * @param Job $job
     */
    private function end(array $job, string $state, ?string $reason): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE print_jobs SET state = :state, reason = :reason, ended_at = :now, document = NULL
              WHERE id = :id AND tenant_id = :t AND state = :from'
        );
        $stmt->execute([':state' => $state, ':reason' => $reason, ':now' => $this->at(0), ':id' => $job['id'], ':t' => $job['tenant_id'], ':from' => $job['state']]);
        if ($stmt->rowCount() !== 1) {
            return false;
        }
        $this->audit?->record('printing.job_' . $state, [
            'tenant_id' => $job['tenant_id'],
            'actor_user_id' => $job['profile_id'],
            'target_type' => 'printer',
            'target_id' => $job['printer_id'],
            'metadata' => array_filter([
                'name' => $job['printer_name'],
                'computer' => $job['computer_name'],
                'job' => $job['id'],
                'kind' => $job['kind'],
                'copies' => $job['copies'],
                // Which one, never its title or what it says.
                'document' => $job['document_id'],
                'plugin' => $job['plugin'],
                'reason' => $reason,
            ], static fn (mixed $v): bool => $v !== null),
        ]);

        return true;
    }

    /**
     * @param array<string, mixed> $row
     * @return Job
     */
    private static function row(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'tenant_id' => (int) $row['tenant_id'],
            'computer_id' => (int) $row['computer_id'],
            'printer_id' => (int) $row['printer_id'],
            'profile_id' => (int) $row['profile_id'],
            'plugin' => $row['plugin'] === null ? null : (string) $row['plugin'],
            'kind' => (string) $row['kind'],
            'copies' => (int) $row['copies'],
            'document_id' => $row['document_id'] === null ? null : (int) $row['document_id'],
            'document_type' => $row['document_type'] === null ? null : (string) $row['document_type'],
            'document_sha256' => $row['document_sha256'] === null ? null : (string) $row['document_sha256'],
            'state' => (string) $row['state'],
            'reason' => $row['reason'] === null ? null : (string) $row['reason'],
            'expires_at' => substr((string) $row['expires_at'], 0, 19),
            'collected_at' => $row['collected_at'] === null ? null : substr((string) $row['collected_at'], 0, 19),
            'ended_at' => $row['ended_at'] === null ? null : substr((string) $row['ended_at'], 0, 19),
            'created_at' => substr((string) $row['created_at'], 0, 19),
            'request_key' => (string) $row['request_key'],
            'asked_sha256' => $row['asked_sha256'] === null ? null : (string) $row['asked_sha256'],
            'printer_name' => (string) $row['printer_name'],
            'computer_name' => (string) $row['computer_name'],
        ];
    }

    private function at(int $offset): string
    {
        return gmdate('Y-m-d H:i:s', ($this->clock)() + $offset);
    }
}
