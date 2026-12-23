<?php

declare(strict_types=1);

namespace Whity\Core\Chat\PrivateChats;

use PDO;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Chat\ChatException;
use Whity\Core\Chat\Lists\PrivateChatRule;
use Whity\Core\Db\DbBool;
use Whity\Core\Tenant\WorkspaceOwners;

/**
 * Reported messages (WHIT-1744, design section 51 §8).
 *
 * WHO GETS ONE. In a group its managers, and those with `chat:moderate`. When
 * it is about a manager, or in a one to one chat, only `chat:moderate`. Never
 * the person it is about, nor the one who reported it, whatever they may do.
 * The person it is about is not told, and can't find out who reported them.
 *
 * `chat:moderate` is for reports alone. It opens no chat, closed or not, and
 * nobody reads what was not reported: reading with a reason (§10) isn't built.
 *
 * WHEN NOBODY CAN. The people above change, so an open report can have nobody
 * left who isn't named in it. The workspace's owners then hear that a report
 * needs someone else, and nothing of the report ({@see needsSomebodyElse()}).
 * Whoever reports is told before they send it ({@see whoHandles()}). The report
 * is kept, and whoever is given the task later finds it waiting.
 *
 * WHAT IT KEEPS: a copy of the message and the five before it, so deleting it
 * afterwards doesn't hide it. Of the message itself, also the wordings it had
 * in the last 30 days, so that changing it or taking it back first doesn't
 * hide it either. This is the only way words of a private chat reach somebody
 * who isn't in it. The copy goes when the report is decided.
 */
final class PrivateChatReports
{
    public const REASONS = ['unkind', 'threat', 'sexual', 'spam', 'private_details', 'other'];
    public const ACTIONS = ['remove', 'stop', 'close'];

    private const LINES_BEFORE = 5;

    /** Reports one person has waiting at once, so nobody can bury the others. */
    private const MAX_OPEN = 10;

    public function __construct(
        private readonly PDO $db,
        private readonly PrivateChatRule $rule,
        private readonly PrivateGroups $groups,
        private readonly PrivateDirects $directs,
        private readonly PrivateChatLines $lines,
        private readonly PrivateChatModerators $moderators,
        private readonly WorkspaceOwners $owners,
        private readonly PrivateChatSettings $settings,
        private readonly ?AuditLogger $audit = null,
    ) {
    }

    /**
     * Report a message in a chat this person can read. Again is the same
     * report, unless that one was decided and the words were changed since.
     *
     * @return array{id: int}
     */
    public function report(int $tenantId, int $me, int $id, int $messageId, mixed $reason, mixed $note): array
    {
        $listId = $this->listOf($tenantId, $me, $id);
        if (!is_string($reason) || !in_array($reason, self::REASONS, true)) {
            throw new ChatException('Say why: ' . implode(', ', self::REASONS) . '.');
        }
        $note = is_string($note) ? trim($note) : '';
        if (mb_strlen($note) > 500) {
            throw new ChatException('What you wrote is too long (500 characters at most).', reason: 'note_too_long', values: ['max' => 500]);
        }
        $had = $this->reportOf($tenantId, $me, $messageId, $id);
        if ($had !== null && $had['decided_at'] === null) {
            return ['id' => $had['id']];
        }
        ['line' => $line, 'earlier' => $earlier] = $this->lines->reportable($tenantId, $id, $messageId);
        if ($had !== null && max([(string) ($line['edited_at'] ?? $line['created_at']), ...array_column($earlier, 'written_at')]) <= $had['decided_at']) {
            return ['id' => $had['id']];
        }
        $about = (int) ($line['author_profile_id'] ?? 0);
        if ($about === $me) {
            throw new ChatException('This message is yours. You can delete it instead.', reason: 'your_message');
        }
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM private_chat_reports WHERE tenant_id = :tid AND reporter_profile_id = :me AND decided_at IS NULL');
        $stmt->execute([':tid' => $tenantId, ':me' => $me]);
        if ((int) $stmt->fetchColumn() >= self::MAX_OPEN) {
            throw new ChatException('Your other reports are waiting for an answer. Please try again when some are handled.', 429, 'too_many_reports');
        }
        $forModerators = $this->forModerators($tenantId, $listId, $line);

        $report = $this->lines->inOneGo(function () use ($tenantId, $id, $messageId, $about, $me, $reason, $note, $forModerators, $line, $earlier): ?int {
            // Before the report, whose foreign key takes a weaker lock on the same row: two reports at once and the nightly deletion would wait for each other.
            PrivateChatKeeping::reported($this->db, $tenantId, $id);
            $stmt = $this->db->prepare(
                'INSERT INTO private_chat_reports (tenant_id, conversation_id, message_id, reported_profile_id, reporter_profile_id, reason, note, for_moderators)
                 VALUES (:tid, :id, :mid, :about, :me, :reason, :note, :mods) ON CONFLICT DO NOTHING RETURNING id'
            );
            foreach ([':tid' => $tenantId, ':id' => $id, ':mid' => $messageId, ':me' => $me] as $key => $value) {
                $stmt->bindValue($key, $value, PDO::PARAM_INT);
            }
            $stmt->bindValue(':about', $about > 0 ? $about : null, $about > 0 ? PDO::PARAM_INT : PDO::PARAM_NULL);
            $stmt->bindValue(':reason', $reason);
            $stmt->bindValue(':note', $note === '' ? null : $note, $note === '' ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $stmt->bindValue(':mods', $forModerators, PDO::PARAM_BOOL);
            $stmt->execute();
            $report = $stmt->fetchColumn();
            if ($report === false) {
                return null;
            }
            $kept = array_filter(
                $this->lines->page($tenantId, $id, null, $messageId, self::LINES_BEFORE),
                static fn (array $l): bool => $l['source'] === PrivateChatLines::WRITTEN && $l['deleted_at'] === null
            );
            $copy = $this->db->prepare(
                'INSERT INTO private_chat_report_lines (report_id, message_id, tenant_id, author_profile_id, author_name, body, sent_at, was, until)
                 VALUES (:report, :mid, :tid, :author, :name, :body, :sent, :was, :until)'
            );
            // The message in every wording it had, the one it has now last, if it is still there.
            $wordings = array_map(static fn (array $was): array => ['body_text' => $was['body'], 'created_at' => $was['written_at'], 'was' => $was['was'], 'until' => $was['gone_at']] + $line, $earlier);
            if ($line['deleted_at'] === null) {
                $wordings[] = ['created_at' => $line['edited_at'] ?? $line['created_at']] + $line;
            }
            foreach ([...$kept, ...$wordings] as $one) {
                $copy->execute([
                    ':report' => $report, ':mid' => (int) $one['id'], ':tid' => $tenantId, ':author' => $one['author_profile_id'],
                    ':name' => mb_substr((string) ($one['author_name'] ?? ''), 0, 255), ':body' => (string) $one['body_text'], ':sent' => (string) $one['created_at'],
                    ':was' => $one['was'] ?? null, ':until' => $one['until'] ?? null,
                ]);
            }

            return (int) $report;
        });
        if ($report !== null) {
            // The record says that something was reported: not by whom, and not in which chat, which in one to one says the same.
            $this->audit?->record('private_chat.reported', [
                'tenant_id' => $tenantId, 'actor_user_id' => null, 'ip_address' => null,
                'target_type' => 'private_chat_report', 'target_id' => $report, 'metadata' => ['reason' => $reason],
            ]);
        }

        return ['id' => $report ?? $this->reportOf($tenantId, $me, $messageId, $id)['id'] ?? 0];
    }

    /**
     * Before somebody reports a message: whether anybody here could handle it,
     * apart from the two it names, and who outside to turn to if not.
     *
     * @return array{somebody: bool, outside_contact: string|null}
     */
    public function whoHandles(int $tenantId, int $me, int $id, int $messageId): array
    {
        $listId = $this->listOf($tenantId, $me, $id);
        $line = $this->lines->reportable($tenantId, $id, $messageId)['line'];
        $named = [$me, (int) ($line['author_profile_id'] ?? 0)];
        $can = $this->moderators->all($tenantId);
        if (!$this->forModerators($tenantId, $listId, $line)) {
            $can = [...$can, ...$this->managers($tenantId, (int) $listId)];
        }
        $somebody = array_diff($can, $named) !== [];

        return ['somebody' => $somebody, 'outside_contact' => $somebody ? null : $this->settings->outsideContact($tenantId)];
    }

    /**
     * How many handle reports, for the owners and those who do, while private
     * chats are on and there are fewer than two. Null when there is nothing to
     * tell this person.
     */
    public function tooFew(int $tenantId, int $me): ?int
    {
        if (!$this->groups->on($tenantId) || !$this->rule->isStaff($tenantId, $me) || (!$this->owners->isOwner($tenantId, $me) && !$this->moderators->has($tenantId, $me))) {
            return null;
        }
        if ($this->moderators->atLeast($tenantId, PrivateChatModerators::NEEDED)) {
            return null;
        }

        return count($this->moderators->all($tenantId));
    }

    public function isOwner(int $tenantId, int $me): bool
    {
        return $this->owners->isOwner($tenantId, $me);
    }

    /**
     * What this person reported: whether it was handled, and no more than that.
     *
     * @return list<array{id: int, chat_id: int, message_id: int, reason: string, handled: bool, created_at: string}>
     */
    public function mine(int $tenantId, int $me): array
    {
        $this->mustBeHere($tenantId, $me);
        $stmt = $this->db->prepare('SELECT * FROM private_chat_reports WHERE tenant_id = :tid AND reporter_profile_id = :me ORDER BY id DESC LIMIT 100');
        $stmt->execute([':tid' => $tenantId, ':me' => $me]);

        return array_values(array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'chat_id' => (int) $row['conversation_id'],
            'message_id' => (int) $row['message_id'],
            'reason' => (string) $row['reason'],
            'handled' => $row['decided_at'] !== null,
            'created_at' => PrivateChatLines::iso((string) $row['created_at']),
        ], $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /** Whether reports are anything to do with this person: they handle reports, or manage a group. */
    public function decides(int $tenantId, int $me): bool
    {
        return $this->groups->on($tenantId) && $this->rule->isStaff($tenantId, $me)
            && ($this->moderators->has($tenantId, $me) || $this->managedBy($tenantId, $me) !== []);
    }

    /**
     * The reports this person decides, the longest waiting first. With
     * `$openOnly` false the last ones decided follow, the newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function toDecide(int $tenantId, int $me, bool $openOnly = true): array
    {
        if (!$this->decides($tenantId, $me)) {
            return [];
        }
        $managed = $this->managedBy($tenantId, $me);
        $moderates = $this->moderators->has($tenantId, $me);
        $out = [];
        foreach ([...$this->rows($tenantId, true), ...($openOnly ? [] : $this->rows($tenantId, false))] as $row) {
            if ($this->isFor($row, $me, $moderates, $managed)) {
                $out[] = $this->summary($row);
            }
        }

        return $out;
    }

    /**
     * For an owner: the open reports nobody here can handle, because everybody
     * who could is named in them. When it came, and nothing else of it. An
     * owner it is about isn't told, as nobody is.
     *
     * @return list<array{id: int, created_at: string}>
     */
    public function needsSomebodyElse(int $tenantId, int $me): array
    {
        if (!$this->groups->on($tenantId) || !$this->rule->isStaff($tenantId, $me) || !$this->owners->isOwner($tenantId, $me)) {
            return [];
        }
        $rows = $this->rows($tenantId, true);
        $moderators = $rows === [] ? [] : $this->moderators->all($tenantId);
        $managers = [];
        $out = [];
        foreach ($rows as $row) {
            $can = $moderators;
            if (!DbBool::of($row['for_moderators'])) {
                $list = (int) $row['chat_list_id'];
                $managers[$list] ??= $this->managers($tenantId, $list);
                $can = [...$can, ...$managers[$list]];
            }
            if (array_diff($can, self::namedIn($row)) === [] && (int) ($row['reported_profile_id'] ?? 0) !== $me) {
                $out[] = ['id' => (int) $row['id'], 'created_at' => PrivateChatLines::iso((string) $row['created_at'])];
            }
        }

        return $out;
    }

    /** @return array<string, mixed> with the copy, while it is open */
    public function show(int $tenantId, int $me, int $reportId): array
    {
        return $this->withLines($tenantId, $this->reach($tenantId, $me, $reportId));
    }

    /** @return array{bytes: string, content_type: string, filename: string, inline: bool} a file on one of the kept lines */
    public function file(int $tenantId, int $me, int $reportId, int $fileId): array
    {
        $report = $this->reach($tenantId, $me, $reportId);
        $row = $this->lines->fileRow($tenantId, $fileId);
        if ($row === null || !in_array((int) ($row['message_id'] ?? 0), array_column($this->kept($tenantId, (int) $report['id']), 'message_id'), true)) {
            throw new ChatException('File not found', 404, 'file_gone');
        }

        return $this->lines->open($row);
    }

    /**
     * Decide a report: take the message away, stop the person writing in the
     * group, close the one to one chat, or none of these, which dismisses it.
     *
     * @param array<mixed> $actions any of {@see self::ACTIONS}
     * @param mixed        $stopFor {@see PrivateChatStops::check()}, with `stop`
     * @return array<string, mixed>
     */
    public function decide(int $tenantId, int $me, int $reportId, array $actions, mixed $stopFor): array
    {
        $report = $this->reach($tenantId, $me, $reportId);
        if ($report['decided_at'] !== null) {
            throw new ChatException('This report has been decided.', 409, 'report_decided');
        }
        foreach ($actions as $action) {
            if (!in_array($action, self::ACTIONS, true)) {
                throw new ChatException('What can be done: ' . implode(', ', self::ACTIONS) . '. None of them dismisses the report.');
            }
        }
        $id = (int) $report['conversation_id'];
        $group = $report['type'] === 'group';
        if (in_array($group ? 'close' : 'stop', $actions, true)) {
            throw new ChatException($group ? 'A group can\'t be closed here. Stop the person writing instead.' : 'One to one, close the chat instead.');
        }
        if (in_array('stop', $actions, true)) {
            $stopFor = PrivateChatStops::check($stopFor);
            $about = (int) ($report['reported_profile_id'] ?? 0);
            if (($this->rule->readable($tenantId, $about, (int) $report['chat_list_id'])[(int) $report['chat_list_id']] ?? null) === PrivateChatRule::MANAGER) {
                throw new ChatException('A manager can\'t be stopped. Take them off the list instead.', 409, 'manager_not_stopped');
            }
        }
        $actions = array_values(array_intersect(self::ACTIONS, $actions));
        $outcome = $actions === [] ? 'dismissed' : implode(',', $actions);
        $listId = (int) ($report['chat_list_id'] ?? 0);
        $manages = !DbBool::of($report['for_moderators']) && ($this->rule->readable($tenantId, $me, $listId)[$listId] ?? null) === PrivateChatRule::MANAGER;
        $by = $manages ? PrivateChatLines::BY_MANAGERS : PrivateChatLines::BY_MODERATORS;

        $this->lines->inOneGo(function () use ($tenantId, $me, $reportId, $report, $id, $actions, $stopFor, $outcome, $by): void {
            $stmt = $this->db->prepare(
                'UPDATE private_chat_reports SET outcome = :outcome, decided_by_profile_id = :me, decided_at = NOW() WHERE tenant_id = :tid AND id = :rid AND decided_at IS NULL'
            );
            $stmt->execute([':outcome' => $outcome, ':me' => $me, ':tid' => $tenantId, ':rid' => $reportId]);
            if ($stmt->rowCount() !== 1) {
                throw new ChatException('This report has been decided.', 409, 'report_decided');
            }
            $this->db->prepare('DELETE FROM private_chat_report_lines WHERE tenant_id = :tid AND report_id = :rid')->execute([':tid' => $tenantId, ':rid' => $reportId]);
            if (in_array('remove', $actions, true)) {
                try {
                    $this->lines->remove($tenantId, $this->lines->written($tenantId, $id, (int) $report['message_id']), $by);
                } catch (ChatException) {
                    // Its author has taken it back since.
                }
            }
            if (in_array('stop', $actions, true) && $report['reported_profile_id'] !== null) {
                $this->groups->stopFor($tenantId, $me, $id, (int) $report['reported_profile_id'], (string) $stopFor);
            }
            if (in_array('close', $actions, true)) {
                $this->directs->closeAs($tenantId, $me, $id, PrivateDirects::BY_MODERATORS);
            }
            $this->audit?->record('private_chat.report_decided', ['tenant_id' => $tenantId, 'actor_user_id' => $me, 'target_type' => 'private_chat_report', 'target_id' => $reportId, 'metadata' => ['outcome' => $outcome]]);
        });

        return $this->show($tenantId, $me, $reportId);
    }

    /**
     * Open the chat again that this report closed. It is for whoever may handle
     * the report, and it shows them nothing of the chat.
     *
     * @return array<string, mixed> the report
     */
    public function openAgain(int $tenantId, int $me, int $reportId): array
    {
        $report = $this->reach($tenantId, $me, $reportId);
        if (!self::closed($report) || !$this->directs->openAgain($tenantId, $me, (int) $report['conversation_id'], PrivateDirects::BY_MODERATORS)) {
            throw new ChatException('This report has no closed chat to open again.', 409, 'nothing_closed');
        }

        return $this->show($tenantId, $me, $reportId);
    }

    // ── Inside ───────────────────────────────────────────────────────────────

    /** @return int|null the list of the group; null for one to one. Not found for whoever can't read it. */
    private function listOf(int $tenantId, int $me, int $id): ?int
    {
        $listId = $this->groups->listOf($tenantId, $me, $id);
        if ($listId === null) {
            $this->directs->mustRead($tenantId, $me, $id);
        }

        return $listId;
    }

    /**
     * About a manager, or one to one: not for the managers.
     *
     * @param array<string, mixed> $line
     */
    private function forModerators(int $tenantId, ?int $listId, array $line): bool
    {
        $manager = PrivateChatRule::MANAGER;

        return $listId === null || (PrivateChatLines::meta($line)['role'] ?? null) === $manager
            || ($this->rule->readable($tenantId, (int) ($line['author_profile_id'] ?? 0), $listId)[$listId] ?? null) === $manager;
    }

    /** @return list<int> the lists this person manages */
    private function managedBy(int $tenantId, int $me): array
    {
        return array_keys(array_filter($this->rule->readable($tenantId, $me), static fn (string $role): bool => $role === PrivateChatRule::MANAGER));
    }

    /** @return list<int> */
    private function managers(int $tenantId, int $listId): array
    {
        return array_column(
            array_filter($this->rule->everybodyOn($tenantId, $listId), static fn (array $one): bool => $one['role'] === PrivateChatRule::MANAGER),
            'profile_id'
        );
    }

    private function mustBeHere(int $tenantId, int $me): void
    {
        if (!$this->groups->on($tenantId) || !$this->rule->isHere($tenantId, $me)) {
            throw ChatException::notFound();
        }
    }

    /**
     * @param array<string, mixed> $row
     * @param list<int>            $managed the lists they manage
     */
    private function isFor(array $row, int $me, bool $moderates, array $managed): bool
    {
        // Nobody named in a report handles it.
        if (in_array($me, self::namedIn($row), true)) {
            return false;
        }

        return $moderates || (!DbBool::of($row['for_moderators']) && in_array((int) $row['chat_list_id'], $managed, true));
    }

    /**
     * @param array<string, mixed> $row
     * @return list<int>
     */
    private static function namedIn(array $row): array
    {
        return [(int) ($row['reported_profile_id'] ?? 0), (int) ($row['reporter_profile_id'] ?? 0)];
    }

    /**
     * Whether this report closed its chat, and it is closed still.
     *
     * @param array<string, mixed> $row
     */
    private static function closed(array $row): bool
    {
        return $row['closed_as'] === PrivateDirects::BY_MODERATORS && in_array('close', explode(',', (string) $row['outcome']), true);
    }

    /** @return array<string, mixed> the report, when it is theirs to decide */
    private function reach(int $tenantId, int $me, int $reportId): array
    {
        if ($this->groups->on($tenantId) && $this->rule->isStaff($tenantId, $me)) {
            $managed = array_keys(array_filter($this->rule->readable($tenantId, $me), static fn (string $role): bool => $role === PrivateChatRule::MANAGER));
            $row = $this->rows($tenantId, null, $reportId)[0] ?? null;
            if ($row !== null && $this->isFor($row, $me, $this->moderators->has($tenantId, $me), $managed)) {
                return $row;
            }
        }

        throw new ChatException('Report not found', 404, 'report_gone');
    }

    /**
     * Every open report, the longest waiting first, or the last 500 decided.
     *
     * @param bool|null $open null for the one `$reportId`, open or not
     * @return list<array<string, mixed>>
     */
    private function rows(int $tenantId, ?bool $open, ?int $reportId = null): array
    {
        $stmt = $this->db->prepare(
            'SELECT r.*, g.type, g.chat_list_id, g.closed_as, l.name_en, l.name_ar, about.display_name AS about_name, teller.display_name AS reporter_name, judge.display_name AS decided_by
               FROM private_chat_reports r
               JOIN private_chats g ON g.conversation_id = r.conversation_id AND g.tenant_id = r.tenant_id
               LEFT JOIN chat_lists l ON l.id = g.chat_list_id AND l.tenant_id = g.tenant_id
               LEFT JOIN profiles about ON about.id = r.reported_profile_id
               LEFT JOIN profiles teller ON teller.id = r.reporter_profile_id
               LEFT JOIN profiles judge ON judge.id = r.decided_by_profile_id
              WHERE r.tenant_id = :tid' . match ($open) {
                  true => ' AND r.decided_at IS NULL ORDER BY r.id',
                  false => ' AND r.decided_at IS NOT NULL ORDER BY r.id DESC LIMIT 500',
                  null => ' AND r.id = :rid',
              }
        );
        $stmt->execute([':tid' => $tenantId] + ($open === null ? [':rid' => $reportId] : []));

        return array_values($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function summary(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'chat_id' => (int) $row['conversation_id'],
            'type' => (string) $row['type'],
            'group' => $row['name_en'] === null ? null : ['en' => (string) $row['name_en'], 'ar' => $row['name_ar'] === null ? null : (string) $row['name_ar']],
            'message_id' => (int) $row['message_id'],
            'about' => $row['reported_profile_id'] === null ? null : ['profile_id' => (int) $row['reported_profile_id'], 'name' => (string) $row['about_name']],
            'reported_by' => $row['reporter_profile_id'] === null ? null : ['profile_id' => (int) $row['reporter_profile_id'], 'name' => (string) $row['reporter_name']],
            'reason' => (string) $row['reason'],
            'note' => $row['note'] === null ? null : (string) $row['note'],
            'outcome' => $row['outcome'] === null ? null : explode(',', (string) $row['outcome']),
            'can_open_again' => self::closed($row),
            'decided_by' => $row['decided_by'] === null ? null : (string) $row['decided_by'],
            'decided_at' => $row['decided_at'] === null ? null : PrivateChatLines::iso((string) $row['decided_at']),
            'created_at' => PrivateChatLines::iso((string) $row['created_at']),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function withLines(int $tenantId, array $row): array
    {
        return $this->summary($row) + ['messages' => $this->kept($tenantId, (int) $row['id'])];
    }

    /** @return list<array{message_id: int, author: array{profile_id: int|null, name: string}, body: string, files: list<array<string, mixed>>, sent_at: string, was: string|null, until: string|null}> */
    private function kept(int $tenantId, int $reportId): array
    {
        $stmt = $this->db->prepare('SELECT * FROM private_chat_report_lines WHERE tenant_id = :tid AND report_id = :rid ORDER BY message_id, id');
        $stmt->execute([':tid' => $tenantId, ':rid' => $reportId]);
        $rows = array_values($stmt->fetchAll(PDO::FETCH_ASSOC));
        $files = $this->lines->filesOf($tenantId, array_map(static fn (array $row): int => (int) $row['message_id'], $rows));

        return array_map(static fn (array $row): array => [
            'message_id' => (int) $row['message_id'],
            'author' => ['profile_id' => $row['author_profile_id'] === null ? null : (int) $row['author_profile_id'], 'name' => (string) $row['author_name']],
            'body' => (string) $row['body'],
            'files' => $files[(int) $row['message_id']] ?? [],
            'sent_at' => PrivateChatLines::iso((string) $row['sent_at']),
            'was' => $row['was'] === null ? null : (string) $row['was'],
            'until' => $row['until'] === null ? null : PrivateChatLines::iso((string) $row['until']),
        ], $rows);
    }

    /** @return array{id: int, decided_at: string|null}|null their last report of this message */
    private function reportOf(int $tenantId, int $me, int $messageId, int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT id, decided_at FROM private_chat_reports WHERE tenant_id = :tid AND reporter_profile_id = :me AND message_id = :mid AND conversation_id = :id ORDER BY id DESC LIMIT 1');
        $stmt->execute([':tid' => $tenantId, ':me' => $me, ':mid' => $messageId, ':id' => $id]);
        $report = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($report) ? ['id' => (int) $report['id'], 'decided_at' => $report['decided_at'] === null ? null : (string) $report['decided_at']] : null;
    }
}
