<?php

declare(strict_types=1);

namespace Whity\Api;

use PDO;
use Whity\Auth\TokenValidator;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Identity\AiAppMatch;
use Whity\Core\Identity\AuthMethod;
use Whity\Core\Identity\ExternalIdentityRepository;
use Whity\Core\Identity\IdentityProviderRepository;
use Whity\Core\Request;
use Whity\Core\Response;

/**
 * "Connected accounts" management for the signed-in user (WC-f3b17bd2):
 *   GET    /api/v1/me/identities        → list the caller's linked SSO identities
 *   DELETE /api/v1/me/identities/{id}   → unlink one of the caller's identities
 *
 * Self-authenticating via the access token (cookie, or Bearer for token mode),
 * exactly like {@see DeviceApiHandler}. Every operation is scoped to the caller's
 * OWN profile_id — the repository's profile-scoped queries mean an id belonging to
 * another profile simply matches nothing.
 *
 * Lockout guard: unlinking is refused (409) when it would remove the caller's ONLY
 * sign-in method — i.e. the profile has no password (a passwordless, SSO-provisioned
 * account) and this is its last linked identity — so a user cannot strand themselves.
 */
final class MeIdentitiesApiHandler
{
    public function __construct(
        private readonly TokenValidator $tokenValidator,
        private readonly ExternalIdentityRepository $identities,
        private readonly PDO $db,
        // WHIT-1350: read to keep the last provider link while password sign-in is off.
        private readonly ?\Whity\Core\Settings\SettingsService $settings = null,
        // WHIT-357: unlinking a sign-in account is on the trail. Null in tests.
        private readonly ?AuditLoggerInterface $audit = null,
        // WHIT-2340: says which links AI apps can't use any more.
        private readonly ?AiAppMatch $match = null,
    ) {
    }

    public function list(Request $request): Response
    {
        $profileId = $this->resolveProfileId($request);
        if ($profileId === null) {
            return Response::error('Authentication required', 401);
        }

        $rows = array_map(
            fn(array $r): array => [
                'id'            => $r['id'],
                'provider_key'  => $r['provider_key'],
                'email'         => $r['email'],
                'linked_at'     => $r['linked_at'],
                'last_login_at' => $r['last_login_at'],
                // A workspace's own provider may share its key with the
                // server's; only the server's can be linked from settings.
                'from_workspace' => $r['provider_id'] !== null,
                // Made because an address matched, and its person must link by hand now.
                'stopped'        => $this->match !== null && !$this->match->holds($r),
            ],
            $this->identities->findByProfileId($profileId),
        );

        return Response::json(['data' => $rows]);
    }

    /**
     * @param array<string, string> $params
     */
    public function unlink(Request $request, array $params): Response
    {
        $profileId = $this->resolveProfileId($request);
        if ($profileId === null) {
            return Response::error('Authentication required', 401);
        }

        $id = (int) ($params['id'] ?? 0);
        if ($id <= 0) {
            return Response::error('Invalid id', 400);
        }

        // WHIT-2344: with several services, a link whose service the operator
        // switched off or removed is no way in, so it doesn't count as the other one.
        $links = $this->identities->findByProfileId($profileId);

        // Lockout guard: don't let a passwordless account remove its last identity.
        if (($this->identities->countForProfile($profileId) <= 1 || $this->isLastThatOpens($id, $links)) && $this->isPasswordless($profileId)) {
            return Response::error(
                'Cannot remove your only sign-in method. This account holds no local password; '
                . 'ask an administrator to set one before unlinking.',
                409,
                ['code' => 'sign_in_only']
            );
        }

        // WHIT-1350: with password sign-in off, the server's own provider is
        // the only way in; removing the last link to it locks the person out
        // whatever password they hold.
        if ($this->settings !== null && !\Whity\Core\Identity\PasswordSignIn::allowed($this->settings)) {
            $global = array_filter(
                $links,
                static fn (array $r): bool => $r['provider_id'] === null,
            );
            if ((count($global) === 1 && (int) array_values($global)[0]['id'] === $id) || $this->isLastThatOpens($id, $global)) {
                return Response::error(
                    'This is your only way to sign in to this server. Link another account at the provider before removing this one.',
                    409,
                    ['code' => 'sign_in_last_link']
                );
            }
        }

        // Read the provider before the row goes, for the trail.
        $providerKey = null;
        foreach ($links as $row) {
            if ((int) $row['id'] === $id) {
                $providerKey = (string) $row['provider_key'];
            }
        }

        if ($this->identities->unlink($id, $profileId) === 0) {
            return Response::error('Identity not found', 404, ['code' => 'sign_in_gone']);
        }
        // Same shape as auth.identity.linked: the provider, never the subject or email.
        $this->audit?->record('auth.identity.unlinked', [
            'tenant_id'     => 0,
            'actor_user_id' => $profileId,
            'target_type'   => 'external_identity',
            'target_id'     => $id,
            'metadata'      => ['provider_key' => $providerKey],
        ]);
        return Response::json([], 204);
    }

    /**
     * Whether `$id` can sign the person in and none of their other links can:
     * a link at the server's own provider works only while that provider is on.
     *
     * @param array<int, array<string, mixed>> $links
     */
    private function isLastThatOpens(int $id, array $links): bool
    {
        $on = [];
        foreach ((new IdentityProviderRepository($this->db))->listForTenant(0) as $provider) {
            if (($provider['enabled'] ?? false) === true) {
                $on[] = (string) $provider['provider_key'];
            }
        }
        $open = array_filter(
            $links,
            static fn (array $r): bool => $r['provider_id'] !== null || in_array((string) $r['provider_key'], $on, true),
        );

        return count($open) === 1 && (int) array_values($open)[0]['id'] === $id;
    }

    /**
     * True when the profile has no usable password (SSO-only account).
     *
     * Reads `profiles.auth_method` — the fact the platform HOLDS (#917, migration
     * 104) — rather than testing `password_hash` for the empty string, which is
     * what this method used to do and was, until 104, the only place in the
     * codebase where "is this account IdP-backed?" was answered at all. It was
     * answered by inference, in one place, while every password-write path
     * skipped the question entirely; that asymmetry is what let an IdP-backed
     * account be handed a local credential.
     */
    private function isPasswordless(int $profileId): bool
    {
        $authMethod = (new AuthMethod($this->db))->of($profileId);

        // No such profile: the caller's token names a profile that is gone.
        // Treated as passwordless so the guard errs towards refusing.
        return $authMethod === null || !AuthMethod::holdsLocalCredential($authMethod);
    }

    /** Resolve the caller's profile id from a valid access token (cookie or Bearer). */
    private function resolveProfileId(Request $request): ?int
    {
        $claims = $this->tokenValidator->validateAccessToken();
        if ($claims === null) {
            $header = $request->getHeader('Authorization') ?? '';
            if (stripos($header, 'Bearer ') === 0) {
                $claims = $this->tokenValidator->validateAccessTokenFromBearer(substr($header, 7));
            }
        }
        if ($claims === null) {
            return null;
        }
        $profileId = $claims['profile_id'] ?? null;
        return is_int($profileId) && $profileId > 0 ? $profileId : null;
    }
}
