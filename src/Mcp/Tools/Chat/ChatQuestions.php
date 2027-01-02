<?php

declare(strict_types=1);

namespace Whity\Mcp\Tools\Chat;

use PDO;

/**
 * The questions Whity asked in an AI app's chat (WHIT-2352, migration 539).
 *
 * The app gets a random code to send back with the person's answer. Only its hash
 * is kept, with the hash of what was asked for, so a code says nothing by itself
 * and can't be made up. It works once, for ten minutes, and only for the same
 * person, app, workspace, operation, arguments and version of the record.
 *
 * Worker-safe: holds only the PDO.
 */
final class ChatQuestions
{
    public const LIFETIME_SECONDS = 600;

    /** So an app that answers by itself, or floods its person, soon ends up in Whity. */
    public const MOST_AN_HOUR = 30;

    /** Kept this long, for the limit and for a code that comes back late. */
    private const KEPT_SECONDS = 24 * 3600;

    private const ASKED    = 'asked';
    private const APPROVED = 'approved';
    private const DECLINED = 'declined';
    private const CHANGED  = 'changed';

    /** Answers of {@see self::accept()}. */
    public const OK      = 'ok';
    public const USED    = 'used';
    public const LATE    = 'late';
    public const OUTDATED = 'outdated';
    public const UNKNOWN = 'unknown';

    public function __construct(private readonly PDO $db)
    {
    }

    /** Whether another question may be asked in this app's chat now. */
    public function mayAsk(int $tenantId, int $profileId, string $app): bool
    {
        $count = $this->db->prepare('SELECT COUNT(*) FROM mcp_chat_questions WHERE tenant_id = ? AND profile_id = ? AND app = ? AND created_at > ?');
        $count->execute([$tenantId, $profileId, $app, self::at(-3600)]);

        return (int) $count->fetchColumn() < self::MOST_AN_HOUR;
    }

    /** Stores a question and answers its code, which is kept nowhere. */
    public function ask(int $tenantId, int $profileId, string $app, string $tool, string $argumentsHash, ?string $version): string
    {
        $code = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $this->db->prepare(
            'INSERT INTO mcp_chat_questions (tenant_id, profile_id, app, tool, arguments_hash, item_version, code_hash, status, created_at, expires_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$tenantId, $profileId, $app, $tool, $argumentsHash, $version, hash('sha256', $code), self::ASKED, self::at(0), self::at(self::LIFETIME_SECONDS)]);

        return $code;
    }

    /**
     * Takes the person's yes, once. `ok` is the only answer that lets the call
     * run, and of two that arrive together one gets it.
     *
     * @return self::OK|self::USED|self::LATE|self::OUTDATED|self::UNKNOWN
     */
    public function accept(string $code, int $tenantId, int $profileId, string $app, string $tool, string $argumentsHash, ?string $version): string
    {
        $row = $this->find($code, $tenantId, $profileId, $app, $tool, $argumentsHash);
        if ($row === null) {
            return self::UNKNOWN;
        }
        if ($row['status'] !== self::ASKED) {
            return self::USED;
        }
        if ((string) $row['expires_at'] <= self::at(0)) {
            return self::LATE;
        }
        if ($row['item_version'] !== $version) {
            $this->end((int) $row['id'], $tenantId, self::CHANGED);

            return self::OUTDATED;
        }

        return $this->end((int) $row['id'], $tenantId, self::APPROVED) ? self::OK : self::USED;
    }

    /** The person said no, or closed the question: the code is of no use any more. */
    public function decline(string $code, int $tenantId, int $profileId, string $app, string $tool, string $argumentsHash): void
    {
        $row = $this->find($code, $tenantId, $profileId, $app, $tool, $argumentsHash);
        if ($row !== null) {
            $this->end((int) $row['id'], $tenantId, self::DECLINED);
        }
    }

    /** @return int how many were deleted */
    public function prune(): int
    {
        // @tenant-guard-ignore: retention, every workspace's old rows.
        $old = $this->db->prepare('DELETE FROM mcp_chat_questions WHERE created_at < ?');
        $old->execute([self::at(-self::KEPT_SECONDS)]);

        return $old->rowCount();
    }

    private function end(int $id, int $tenantId, string $status): bool
    {
        $end = $this->db->prepare('UPDATE mcp_chat_questions SET status = ?, answered_at = ? WHERE id = ? AND tenant_id = ? AND status = ? AND expires_at > ?');
        $end->execute([$status, self::at(0), $id, $tenantId, self::ASKED, self::at(0)]);

        return $end->rowCount() === 1;
    }

    /** @return array<string, mixed>|null */
    private function find(string $code, int $tenantId, int $profileId, string $app, string $tool, string $argumentsHash): ?array
    {
        $find = $this->db->prepare(
            'SELECT id, status, item_version, expires_at FROM mcp_chat_questions
              WHERE code_hash = ? AND tenant_id = ? AND profile_id = ? AND app = ? AND tool = ? AND arguments_hash = ?'
        );
        $find->execute([hash('sha256', $code), $tenantId, $profileId, $app, $tool, $argumentsHash]);
        $row = $find->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    private static function at(int $seconds): string
    {
        return gmdate('Y-m-d H:i:s', time() + $seconds);
    }
}
