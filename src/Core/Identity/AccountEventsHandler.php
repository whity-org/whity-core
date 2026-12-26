<?php

declare(strict_types=1);

namespace Whity\Core\Identity;

use PDO;
use Whity\Auth\Oidc\JwksProvider;
use Whity\Auth\SessionService;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Http\HttpClient;
use Whity\Core\Remote\RemoteRelay;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\WorkspaceOwnership;
use Whity\Mcp\Auth\OAuth\IssuerJwtVerifier;
use Whity\Mcp\Auth\OAuth\OAuthIssuer;
use Whity\Mcp\Auth\OAuth\ProtectedResource;
use Whity\Sdk\Hooks\Events;

/**
 * POST /api/v1/identity/account-events: Whity ID says a person closed, reopened
 * or deleted their account (WHIT-1635).
 *
 * Whity ID is where people sign in; this deployment keeps its own profile and
 * memberships for each of them, linked by `(iss, sub)` in `external_identities`.
 * Deleting a Whity ID closes it at once and deletes it 30 days later, and each
 * step is pushed here as a Security Event Token (RFC 8417) in the request body,
 * `Content-Type: application/secevent+jwt` (RFC 8935 push delivery).
 *
 * TRUST: the issuer's key alone, the one /mcp access tokens and the workspace
 * lookup already trust ({@see IssuerJwtVerifier}). The token must carry header
 * `typ` exactly `secevent+jwt` (so no access token or other assertion can be
 * replayed here), `iss` the configured issuer, `aud` exactly this endpoint's
 * URL, `exp` at most {@see self::MAX_LIFETIME_SECONDS} after `iat`, `client_id`
 * the issuer's own client (SERVICE_TOKEN_ACTING_CLIENT, default `whity-id`),
 * a `jti`, a `sub`, and exactly one event this handler knows.
 *
 * WHAT IT DOES, per event, to the profile linked to `(iss, sub)`:
 *   account.closed   ends every session and token of the profile here
 *                    (token_epoch + 1 and every session revoked, as
 *                    deactivating does), because a closed Whity ID cannot
 *                    sign in and should not stay signed in either.
 *   sessions.ended   ends what the person started here at or before the
 *                    event's `toe`: their password at Whity ID changed
 *                    (WHIT-2128). Sessions of that time are revoked, and the
 *                    moment is kept on the profile, so a token without a row (a
 *                    sign-in half done, an AI app's token from Whity ID) is
 *                    refused as well. A session begun after `toe` stays, however
 *                    late the event comes, which is why it isn't
 *                    token_epoch + 1. Paired devices and MCP tokens end up to
 *                    the event's ARRIVAL: until then an earlier session could
 *                    still make one, and it would outlive that session. API keys
 *                    and service keys stay: they run other systems.
 *   account.reopened nothing changes; they sign in again as before.
 *   account.deleted  (owner 2026-12-18, "Anonymise" and "Ask, then promote")
 *                    the profile stays, so what they did keeps its author,
 *                    but becomes "Deleted person": its email addresses, phone,
 *                    two-factor secret and the address each membership was
 *                    reached at are removed, it is switched off and signed out,
 *                    and the `(iss, sub)` link goes, so a new Whity ID with the
 *                    same address is a new person and is never linked to it.
 *                    Workspaces it owned are released
 *                    ({@see WorkspaceOwnership::releaseDeletedOwner()}): the
 *                    other owners carry on, or the longest-serving admin
 *                    becomes the owner and is told, or, with no admin, the
 *                    workspace waits for the operator.
 * Memberships stay (decided: until the person leaves). Issued documents such
 * as invoices keep the name they were issued with: they are not touched.
 * After the change commits, {@see Events::IDENTITY_ACCOUNT_CLOSED} or
 * {@see Events::IDENTITY_ACCOUNT_DELETED} fires, so plugins (Whity Pay) can
 * do their part.
 *
 * ANSWERS (RFC 8935): 202 when accepted, including an event already applied
 * and a subject nobody here is linked to (the same answer, so the issuer
 * cannot learn whether a person has an account on this deployment); 400 with
 * `{"err": ...}` when the token does not verify or the event is malformed,
 * which the issuer does not retry; 404 while no issuer is configured.
 *
 * A public route for the tenant middleware (no tenant: a person's events are
 * about every workspace they are in), covered by the pre-auth per-IP limit.
 */
final class AccountEventsHandler
{
    /** The route as registered; the Router serves it under /api/v1. */
    public const PATH = '/api/identity/account-events';

    /** The versioned path the token's `aud` names, after APP_URL. */
    public const VERSIONED_PATH = '/api/v1/identity/account-events';

    public const TOKEN_TYPE = 'secevent+jwt';

    public const MAX_LIFETIME_SECONDS = 600;

    public const DEFAULT_CLIENT = 'whity-id';

    public const CLOSED = 'account.closed';

    public const REOPENED = 'account.reopened';

    public const DELETED = 'account.deleted';

    public const SESSIONS_ENDED = 'sessions.ended';

    /**
     * How far Whity ID's clock may be from this server's. For this endpoint only:
     * a refused event isn't sent again, so the change would be lost.
     */
    public const CLOCK_SKEW_SECONDS = 300;

    /** The name a deleted person's profile keeps. */
    public const DELETED_NAME = 'Deleted person';

    private const EVENTS = [self::CLOSED, self::REOPENED, self::DELETED, self::SESSIONS_ENDED];

    public function __construct(
        private readonly ?IssuerJwtVerifier $verifier,
        private readonly ?string $audience,
        private readonly PDO $db,
        private readonly string $client = self::DEFAULT_CLIENT,
        private readonly ?AuditLoggerInterface $audit = null,
        private readonly ?WorkspaceOwnership $ownership = null,
        private readonly ?HookManager $hooks = null,
    ) {}

    public static function fromEnv(
        ProtectedResource $resource,
        string $appUrl,
        HttpClient $http,
        JwksProvider $jwks,
        PDO $db,
        ?OAuthIssuer $issuer = null,
        ?AuditLoggerInterface $audit = null,
        ?WorkspaceOwnership $ownership = null,
        ?HookManager $hooks = null,
    ): self {
        $verifier = IssuerJwtVerifier::fromEnv($resource, $http, $jwks, $issuer, self::CLOCK_SKEW_SECONDS);
        $client = $_ENV['SERVICE_TOKEN_ACTING_CLIENT'] ?? getenv('SERVICE_TOKEN_ACTING_CLIENT');
        $client = is_string($client) && trim($client) !== '' ? trim($client) : self::DEFAULT_CLIENT;

        return new self($verifier, $verifier === null ? null : self::audienceFor($appUrl), $db, $client, $audit, $ownership, $hooks);
    }

    /** The URL a token's `aud` must name, or null with no APP_URL. */
    public static function audienceFor(string $appUrl): ?string
    {
        $appUrl = rtrim(trim($appUrl), '/');

        return $appUrl === '' ? null : $appUrl . self::VERSIONED_PATH;
    }

    /**
     * POST /api/v1/identity/account-events
     *
     * @param array<string, mixed> $params
     */
    public function receive(Request $request, array $params = []): Response
    {
        $issuer = $this->verifier?->issuer();
        if ($this->verifier === null || $this->audience === null || $issuer === null) {
            return Response::error('Not found', 404);
        }

        $claims = $this->verifier->verify(trim($request->getBody()), $this->audience, self::TOKEN_TYPE);
        if ($claims === null) {
            return self::refused('authentication_failed');
        }

        $iat = $claims['iat'] ?? null;
        $exp = $claims['exp'] ?? null;
        $client = $claims['client_id'] ?? null;
        if (!is_int($iat) || !is_int($exp) || $exp - $iat > self::MAX_LIFETIME_SECONDS || $client !== $this->client) {
            return self::refused('authentication_failed');
        }

        $jti = $claims['jti'] ?? null;
        $sub = $claims['sub'] ?? null;
        $event = self::eventOf($claims, $issuer);
        if (!is_string($jti) || $jti === '' || strlen($jti) > 64 || !is_string($sub) || $sub === '' || $event === null) {
            return self::refused('invalid_request');
        }

        $moment = 0;
        if ($event === self::SESSIONS_ENDED) {
            $moment = $claims['toe'] ?? null;
            if (!is_int($moment) || $moment <= 0 || $moment > time() + self::CLOCK_SKEW_SECONDS) {
                return self::refused('invalid_request');
            }
        }

        $applied = null;
        $this->db->beginTransaction();
        try {
            $insert = $this->db->prepare(
                'INSERT INTO identity_account_events (jti, event, received_at) VALUES (?, ?, CURRENT_TIMESTAMP)
                 ON CONFLICT (jti) DO NOTHING'
            );
            $insert->execute([$jti, $event]);

            if ($insert->rowCount() === 1) {
                $applied = $this->apply($event, $issuer, $sub, $moment);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            \Whity\Core\Log\ScrubbedErrorLog::write('[identity] an account event could not be applied: ' . $e::class);

            // Not the issuer's fault: it tries again.
            return Response::error('Service unavailable', 503)->withHeaders(['Cache-Control' => 'no-store']);
        }

        if ($applied !== null) {
            $this->afterCommit($event, $applied);
        }

        return new Response(202, '', ['Cache-Control' => 'no-store']);
    }

    /**
     * Changes the profile linked to `(iss, sub)`, in the caller's transaction.
     *
     * @return array{profile_id: int, tenant_ids: list<int>, owners: list<array{tenant_id: int, promoted: ?int, waiting: bool}>}|null
     *         what {@see self::afterCommit()} announces, or null when nobody here is linked
     */
    private function apply(string $event, string $issuer, string $sub, int $moment): ?array
    {
        $link = (new ExternalIdentityRepository($this->db))->findGlobalByIssuerSubject($issuer, $sub);
        if ($link === null) {
            return null;
        }
        $profileId = (int) $link['profile_id'];

        // the person's OWN memberships across every workspace, for the hook payload (a Whity ID is global, ADR 0005 §1).
        $stmt = $this->db->prepare('SELECT DISTINCT tenant_id FROM memberships WHERE profile_id = ? AND tenant_id <> 0 ORDER BY tenant_id');
        $stmt->execute([$profileId]);
        $tenantIds = array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
        $owners = [];

        if ($event === self::CLOSED) {
            // As deactivating does (UsersApiHandler): every access token is
            // refused from now (epoch), and every session's refresh ends.
            // a Whity ID is a person's GLOBAL sign-in (ADR 0005 §1); it closes for every workspace at once.
            $this->db->prepare('UPDATE profiles SET token_epoch = token_epoch + 1, updated_at = NOW() WHERE id = ?')
                ->execute([$profileId]);
            (new SessionService($this->db))->revokeAllForProfile($profileId);
        }

        if ($event === self::SESSIONS_ENDED) {
            $this->endStartedBy($profileId, $moment);
        }

        if ($event === self::DELETED) {
            $owners = $this->ownership?->releaseDeletedOwner($profileId) ?? [];
            $this->anonymise($profileId);
            // external_identities is a sanctioned GLOBAL table (ADR 0005 §2).
            $this->db->prepare(
                'DELETE FROM external_identities WHERE provider_id IS NULL AND issuer = ? AND subject = ?'
            )->execute([$issuer, $sub]);
        }

        $this->audit?->record('identity.' . str_replace('.', '_', $event), [
            'tenant_id'     => 0,
            'actor_user_id' => null,
            'target_type'   => 'profile',
            'target_id'     => $profileId,
            'metadata'      => ['source' => 'whity_id'],
        ]);

        return ['profile_id' => $profileId, 'tenant_ids' => $tenantIds, 'owners' => $owners];
    }

    /**
     * Ends the profile's sign-ins from $moment (Unix seconds, by Whity ID's clock) or
     * earlier, and every device and personal token it has now.
     */
    private function endStartedBy(int $profileId, int $moment): void
    {
        // Never ahead of this server's clock, or a new sign-in here is refused until it catches up.
        $here = min($moment, time());
        // profiles is a sanctioned GLOBAL table (ADR 0005 §1).
        $forward = $this->db->prepare(
            'UPDATE profiles SET signed_out_before = ?, signed_out_before_issuer = ?, updated_at = NOW()
              WHERE id = ? AND (signed_out_before_issuer IS NULL OR signed_out_before_issuer < ?)'
        );
        $forward->execute([$here, $moment, $profileId, $moment]);
        if ($forward->rowCount() === 0) {
            // Out of order: a later change already ended all this one would, and what was made since is good.
            return;
        }

        (new SessionService($this->db))->revokeStartedBy($profileId, $here);

        // @tenant-guard-ignore: a Whity ID is a person's GLOBAL sign-in (ADR 0005 §1); this ONE profile's own devices, whatever workspace each is in.
        $devices = $this->db->prepare('SELECT id, tenant_id, jti, expires_at FROM devices WHERE profile_id = ?');
        $devices->execute([$profileId]);
        // @tenant-guard-ignore: the same, for this ONE profile's own MCP tokens.
        $tokens = $this->db->prepare('SELECT jti, expires_at FROM mcp_tokens WHERE profile_id = ?');
        $tokens->execute([$profileId]);
        $revoke = $this->db->prepare('INSERT INTO revoked_tokens (jti, expires_at) VALUES (?, ?) ON CONFLICT (jti) DO NOTHING');
        foreach ($devices->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $revoke->execute([(string) $row['jti'], (string) $row['expires_at']]);
            RemoteRelay::forgetDevice($this->db, (int) $row['tenant_id'], (int) $row['id']);
        }
        foreach ($tokens->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $revoke->execute([(string) $row['jti'], (string) $row['expires_at']]);
        }
    }

    /**
     * "Deleted person": the row stays so what they did keeps an author, and
     * nothing that names or reaches them does. Signed out and switched off.
     */
    private function anonymise(int $profileId): void
    {
        // profiles is a sanctioned GLOBAL table (ADR 0005 §1); a deleted Whity ID is deleted for every workspace.
        $this->db->prepare(
            "UPDATE profiles
                SET display_name = ?, phone = NULL, phone_source = NULL, status = 'inactive',
                    two_factor_enabled = FALSE, two_factor_secret = NULL,
                    token_epoch = token_epoch + 1, updated_at = NOW()
              WHERE id = ?"
        )->execute([self::DELETED_NAME, $profileId]);
        // profile_emails is the person's GLOBAL address book (ADR 0005 §1).
        $this->db->prepare('DELETE FROM profile_emails WHERE profile_id = ?')->execute([$profileId]);
        // @tenant-guard-ignore: the person's OWN memberships across every workspace; each keeps its row, only the address goes.
        $this->db->prepare('UPDATE memberships SET contact_email = NULL WHERE profile_id = ?')->execute([$profileId]);
        (new SessionService($this->db))->revokeAllForProfile($profileId);
    }

    /**
     * Notices and hooks, once the change is committed. Fail-soft: the change
     * stands whatever a listener does.
     *
     * @param array{profile_id: int, tenant_ids: list<int>, owners: list<array{tenant_id: int, promoted: ?int, waiting: bool}>} $applied
     */
    private function afterCommit(string $event, array $applied): void
    {
        if ($event === self::DELETED) {
            $this->ownership?->announceReleased($applied['profile_id'], $applied['owners']);
        }
        $hook = match ($event) {
            self::CLOSED  => Events::IDENTITY_ACCOUNT_CLOSED,
            self::DELETED => Events::IDENTITY_ACCOUNT_DELETED,
            default       => null,
        };
        if ($hook === null || $this->hooks === null) {
            return;
        }
        try {
            $this->hooks->dispatch($hook, ['profile_id' => $applied['profile_id'], 'tenant_ids' => $applied['tenant_ids']]);
        } catch (\Throwable $e) {
            \Whity\Core\Log\ScrubbedErrorLog::write('[identity] ' . $hook . ' listeners failed: ' . $e::class);
        }
    }

    /**
     * The one event the token carries, by its URI `<iss>/events/<name>`, or
     * null when it carries none, several, or one this handler does not know.
     *
     * @param array<string, mixed> $claims
     */
    private static function eventOf(array $claims, string $issuer): ?string
    {
        $events = $claims['events'] ?? null;
        if (!is_array($events) || count($events) !== 1) {
            return null;
        }
        $uri = (string) array_key_first($events);
        $prefix = rtrim($issuer, '/') . '/events/';
        if (!str_starts_with($uri, $prefix)) {
            return null;
        }
        $name = substr($uri, strlen($prefix));

        return in_array($name, self::EVENTS, true) ? $name : null;
    }

    private static function refused(string $err): Response
    {
        return Response::json(['err' => $err, 'description' => 'The event was not accepted.'], 400)
            ->withHeaders(['Cache-Control' => 'no-store']);
    }
}
