<?php

declare(strict_types=1);

namespace Whity\Mcp\Tools;

use PDO;
use Whity\Core\Sandbox\SideEffectBlockedException;
use Whity\Mcp\JsonRpc\ErrorCode;
use Whity\Mcp\JsonRpc\McpException;

/**
 * Holds a plugin's hand-authored tool to its read-only label (WHIT-1670).
 *
 * A tool derived from a route gets its labels from the HTTP method, so they are
 * always right. An authored tool declares its own, and an AI app trusts
 * `readOnlyHint: true` to run it without asking. On a directory-facing address
 * (a guided toolset) such a tool runs through {@see ReadOnlyRun}: what it
 * writes is rolled back (refused outright on PostgreSQL), mail, notifications,
 * jobs and hook events are refused, and on SQLite a write it made is detected,
 * so the call fails as mislabelled instead of quietly doing something its label
 * said it would not.
 *
 * Worker-safe: holds only the PDO.
 */
final class ReadLabelGuard
{
    /** A read gets longer than a proposal preview. */
    public const LIMIT_MS = 30000;

    public const MISLABELLED = 'This tool is labelled read-only but tried to change data, so it was refused. The plugin needs to label it as a write.';

    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * @param callable(): array<string, mixed> $run
     * @return array<string, mixed>
     * @throws McpException when the tool tried to write
     */
    public function run(callable $run): array
    {
        $sqlite = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $before = $sqlite ? $this->totalChanges() : 0;
        try {
            $result = (new ReadOnlyRun($this->db, self::LIMIT_MS))($run);
        } catch (SideEffectBlockedException) {
            throw new McpException(ErrorCode::FORBIDDEN, self::MISLABELLED);
        } catch (\PDOException $e) {
            // PostgreSQL: "cannot execute ... in a read-only transaction" (25006).
            if ((string) $e->getCode() === '25006' || str_contains($e->getMessage(), 'read-only transaction')) {
                throw new McpException(ErrorCode::FORBIDDEN, self::MISLABELLED);
            }
            throw $e;
        }
        if ($sqlite && $this->totalChanges() !== $before) {
            throw new McpException(ErrorCode::FORBIDDEN, self::MISLABELLED);
        }
        return $result;
    }

    private function totalChanges(): int
    {
        $value = $this->db->query('SELECT total_changes()');
        return $value === false ? 0 : (int) $value->fetchColumn();
    }
}
