<?php

declare(strict_types=1);

namespace Whity\Commands;

use PDO;

/**
 * Cron Command: Cleanup Revoked Tokens
 *
 * Deletes expired revocation entries from the revoked_tokens table.
 * `schedule:run` does the same every hour (WHIT-1913); this runs it by hand, or
 * from cron where no scheduler and queue worker run.
 *
 * Retention policy: a revocation row only needs to outlive the token it
 * revokes. Once expires_at is in the past the underlying token is dead anyway
 * (the epoch/exp checks reject it without consulting this table), so the row is
 * safe to delete a day later. See {@see \Whity\Auth\ExpiredSignInRecords} and
 * docs/wiki/Cron-Operations.md.
 *
 * revoked_tokens is a sanctioned GLOBAL (non-tenant-scoped) table — a jti is
 * unique platform-wide, so this DELETE intentionally carries no tenant_id
 * predicate. See {@see \Whity\Core\Tenant\SanctionedGlobalTables}.
 *
 * Usage:
 *   php public/index.php revoked-tokens:cleanup
 *
 * Cron Schedule:
 *   0 2 * * * php /var/www/whity/public/index.php revoked-tokens:cleanup
 *   (Runs daily at 2:00 AM UTC, off-peak time)
 */
class RevokedTokensCleanupCommand
{
    private PDO $db;

    /**
     * Constructor
     *
     * @param PDO $db Database connection
     */
    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    /**
     * Execute the cleanup command
     *
     * Deletes all revoked token entries whose token ended over a day ago.
     * Outputs the count of deleted entries.
     */
    public function execute(): void
    {
        try {
            $deleted = (new \Whity\Auth\ExpiredSignInRecords($this->db))->prune();
            echo "Cleaned {$deleted['revocations']} expired revocation entries\n";
            echo "Cleaned {$deleted['codes']} expired native sign-in codes\n";
        } catch (\Exception $e) {
            echo "Error cleaning expired revoked tokens: " . $e->getMessage() . "\n";
            exit(1);
        }
    }
}
