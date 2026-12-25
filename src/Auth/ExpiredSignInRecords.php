<?php

declare(strict_types=1);

namespace Whity\Auth;

use PDO;

/**
 * Deletes sign-in records that no longer decide anything: revocations of tokens
 * that have expired, and native apps' one-time codes past their minute.
 *
 * `revoked_tokens` is a sanctioned GLOBAL table (a jti is unique across the
 * installation), so the delete carries no tenant predicate on purpose. See
 * {@see \Whity\Core\Tenant\SanctionedGlobalTables}.
 */
final class ExpiredSignInRecords
{
    /**
     * A revocation is kept this long past its token's end (WHIT-1913). The end is
     * written without a time zone by several callers, some in PHP's zone and some
     * copied from the database. A revocation deleted hours early would make a
     * signed-out token work again; one kept a day longer costs a row.
     */
    public const KEEP_SECONDS = 86400;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return array{revocations: int, codes: int} How many of each were deleted. */
    public function prune(): array
    {
        $stmt = $this->pdo->prepare('DELETE FROM revoked_tokens WHERE expires_at < :cutoff');
        $stmt->execute([':cutoff' => gmdate('Y-m-d H:i:s', time() - self::KEEP_SECONDS)]);

        return [
            'revocations' => $stmt->rowCount(),
            // WHIT-1406: swept on every issue and exchange too; this catches the
            // rest on an instance nobody has signed in to since.
            'codes' => (new NativeSignInCodes($this->pdo))->pruneExpired(),
        ];
    }
}
