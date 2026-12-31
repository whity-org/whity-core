<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Tenant;

use PHPUnit\Framework\TestCase;
use Whity\Core\Tenant\SanctionedGlobalTables;

/**
 * Tests for the SanctionedGlobalTables allowlist (WC-188).
 *
 * This is the single source of truth for tables that are intentionally NOT
 * tenant-scoped. The upcoming tenant-predicate static guard consumes it, so its
 * contract (membership, case-insensitivity, documented rationale, and the
 * fail-closed default for unknown tables) is pinned here.
 */
final class SanctionedGlobalTablesTest extends TestCase
{
    public function testRevokedTokensIsSanctionedGlobal(): void
    {
        self::assertTrue(
            SanctionedGlobalTables::isGlobal('revoked_tokens'),
            'revoked_tokens is global by design — a jti is platform-unique.'
        );
        self::assertContains('revoked_tokens', SanctionedGlobalTables::all());
        self::assertNotNull(
            SanctionedGlobalTables::reasonFor('revoked_tokens'),
            'Every sanctioned global table must carry a documented rationale.'
        );
    }

    public function testMembershipIsCaseInsensitive(): void
    {
        self::assertTrue(SanctionedGlobalTables::isGlobal('REVOKED_TOKENS'));
        self::assertSame(
            SanctionedGlobalTables::reasonFor('revoked_tokens'),
            SanctionedGlobalTables::reasonFor('Revoked_Tokens')
        );
    }

    public function testTenantScopedTablesAreNotGlobalAndHaveNoReason(): void
    {
        // A representative sample of tenant-owned tables must NOT be on the
        // allowlist — the guard must require a tenant predicate for them.
        foreach (['users', 'roles', 'audit_log', 'persons', 'relations', 'permission_delegations'] as $table) {
            self::assertFalse(
                SanctionedGlobalTables::isGlobal($table),
                "{$table} is tenant-scoped and must NOT be a sanctioned global table."
            );
            self::assertNull(SanctionedGlobalTables::reasonFor($table));
        }
    }

    public function testEverySanctionedTableHasANonEmptyRationale(): void
    {
        $tables = SanctionedGlobalTables::all();
        self::assertNotEmpty($tables);

        foreach ($tables as $table) {
            $reason = SanctionedGlobalTables::reasonFor($table);
            self::assertIsString($reason);
            self::assertNotSame('', trim($reason), "Sanctioned global table '{$table}' must document why it is global.");
        }
    }

    public function testListIsKeptMinimal(): void
    {
        // A guard against accidental scope creep: adding a table here removes it
        // from tenant-isolation enforcement, so the list must stay deliberate.
        // Bump this only alongside a documented decision.
        // 7 (WC-235): email_verifications — verification tokens for the globally-
        // unique profile_emails. 8 (WC-7ad4): external_identities — federated
        // (SSO/OIDC) account links to global profiles; identity is per-person,
        // not per-tenant. 9-10 (WC-password-reset-2fa-recovery): password_resets
        // and two_factor_recovery_requests — tokens/requests for the global
        // profiles identity; a password credential and a 2FA device belong to a
        // person, not a tenant (rows join only to profiles). The admin approval
        // QUEUE for both is tenant-scoped at query time via a JOIN to
        // memberships, not via a column on either table. All reviewed as
        // legitimately global (rows join only to global tables, no tenant_id).
        // 11 (WHIT-922): instance_signing_keys — the instance's own key pairs
        // that seal signature records; one set per instance, not per tenant.
        // 12 (WHIT-1617): email_sign_in_codes — one-time sign-in codes keyed by
        // an address that may have no account yet, as password_resets is by a
        // person; the form on a row only names where the person came from.
        // 13 (WHIT-1635): identity_account_events — the ids of account events the
        // trusted issuer pushed, so each applies once; an event is about a
        // person, not a workspace (rows hold only an id, a name and a time).
        // 14 (WHIT-2159): sign_in_limits — sign-ins refused by a limit, counted
        // beside shared_store until the limit ends; nobody is signed in yet, so
        // there is no workspace, and a row is gone minutes after its limit.
        // 15 (WHIT-2301): person_pictures — the pattern or photo a person chose,
        // theirs in every workspace as their name is; a read asks for a shared
        // workspace first.
        self::assertLessThanOrEqual(
            15,
            count(SanctionedGlobalTables::all()),
            'The sanctioned global-table allowlist should stay minimal; review any growth.'
        );
    }
}
