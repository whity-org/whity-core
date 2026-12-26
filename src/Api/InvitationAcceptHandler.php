<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Audit\AuditLogger;
use Whity\Core\Identity\ChosenName;
use Whity\Core\Identity\InvitationService;
use Whity\Core\Identity\PasswordSignIn;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\PasswordPolicy;
use Whity\Core\RateLimit\ClientIp;
use Whity\Core\RateLimit\RateLimits;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Store\SharedStoreInterface;
use Whity\Core\Tenant\WorkspaceOwnership;
use Whity\Http\JsonBody;

/**
 * The public end of the invitation flow (WHIT-417 / #797 item 3):
 *   GET  /api/v1/invitations/accept?token=… — what the link leads to
 *   POST /api/v1/invitations/accept         — turn the token into access
 *
 * PUBLIC + UNAUTHENTICATED by design, like the password-reset pair: an invitee
 * has no session, and in the case that matters most may have no account at all.
 * They resolve no tenant of their own — the invitation names its tenant — so
 * they sit on the tenant-isolation public-route allowlist, with the token
 * lifecycle and the IP throttle as the safeguards.
 *
 * WHAT THE TOKEN HOLDER IS ALLOWED TO LEARN. The GET answers whether a password
 * is needed, which is the same as saying whether this address already has an
 * account. That is deliberate and it is safe HERE and nowhere else: the caller
 * holds a valid, unexpired, single-use 256-bit token that was mailed to that
 * address, which is exactly the proof of mailbox control a password-reset link
 * demands before it will do considerably more.
 *
 * A LINK THAT DOESN'T WORK SAYS WHY (WHIT-1749): used, expired, replaced by a
 * newer one, withdrawn, or not a link we know. Only somebody holding a real
 * token learns any of the first four, and nobody finds one by trying, so a
 * prober still gets one answer. It used to be one sentence for all of them, and
 * people wrote to their administrator about a link they had already used.
 *
 * WHO ACCEPTING SIGNS IN (WHIT-1980). Only the person whose account this very
 * link has just made, when the link was emailed to them: they chose the password
 * a moment ago, so typing it again proves nothing more. Everybody whose account
 * was there before finishes at the sign-in page, where their own password, 2FA
 * and tenant-selection prompt all still apply; a link may have been forwarded.
 */
final class InvitationAcceptHandler
{
    private const SYSTEM_TENANT_ID = 0;

    /** What to say about a link that doesn't work, by {@see InvitationService::whyNot()}. */
    private const LINK = [
        InvitationService::LINK_UNKNOWN => 'This is not an invitation link we know. Check that you copied all of it',
        InvitationService::LINK_USED => 'This invitation has already been accepted. Sign in to continue',
        InvitationService::LINK_EXPIRED => 'This invitation has expired. Ask whoever invited you for a new one',
        InvitationService::LINK_REPLACED => 'There is a newer invitation than this one. Use the link in the latest email',
        InvitationService::LINK_WITHDRAWN => 'This invitation was withdrawn or declined. Ask whoever invited you for a new one',
        InvitationService::LINK_CLOSED => 'This invitation can\'t be used now. Ask whoever invited you',
    ];

    /** One answer for gone, and for somebody else's (WHIT-1365). */
    private const NOT_WAITING = 'That invitation is no longer waiting for you';

    public function __construct(
        private readonly InvitationService $service,
        private readonly SharedStoreInterface $store,
        private readonly AuditLogger $audit,
        private readonly ?SettingsService $settings = null,
    ) {}

    /** @var (\Closure(int, int, string, Request): Response)|null {@see \Whity\Auth\AuthHandler::completeInvitationEntry()} */
    private ?\Closure $enter = null;

    /** @param \Closure(int, int, string, Request): Response $enter */
    public function useEntry(\Closure $enter): void
    {
        $this->enter = $enter;
    }

    /** @var (\Closure(Request): ?int)|null {@see \Whity\Auth\AuthHandler::signedInProfile()} */
    private ?\Closure $reader = null;

    /** @param \Closure(Request): ?int $reader */
    public function useReader(\Closure $reader): void
    {
        $this->reader = $reader;
    }

    /**
     * GET /api/v1/invitations/accept?token=… — describe the invitation without
     * consuming it, so the page can render the right form on first paint.
     */
    public function preview(Request $request): Response
    {
        // It depends on who is signed in, so nobody keeps it, and nobody else gets it.
        return $this->describe($request)->withHeaders(['Cache-Control' => 'private, no-store', 'Vary' => 'Cookie, Authorization']);
    }

    private function describe(Request $request): Response
    {
        $throttled = $this->throttle($request);
        if ($throttled instanceof Response) {
            return $throttled;
        }

        $token = $this->tokenFromQuery($request);

        try {
            $preview = $this->service->preview($token);
            $off = $preview === null ? $this->service->accountOff($token) : null;
        } catch (\Throwable $e) {
            error_log('[invitations] preview failed: ' . $e->getMessage());

            return Response::error('Failed to read the invitation', 500);
        }

        if ($preview === null) {
            return $off !== null ? $this->accountOff($request, $off['tenant_id'], $off['profile_id']) : $this->linkError($token, 404);
        }

        $signedIn = $this->reader === null ? null : ($this->reader)($request);
        $isInvitee = $signedIn !== null && $signedIn === $preview['invitee_id'];
        // Their account, but nobody has shown the address is theirs: neither the
        // invitee nor somebody else, so the page says nothing about it.
        $unproven = $signedIn !== null && !$isInvitee && $signedIn === $preview['profile_id'];

        return Response::json(['data' => [
            'email' => $preview['email'],
            'tenant_name' => $preview['tenant_name'],
            'tenant_names' => $preview['tenant_names'] === [] ? new \stdClass() : $preview['tenant_names'],
            'requires_password' => $preview['requires_password'],
            'existing_account' => $preview['existing_account'],
            // Whether whoever is signed in on this browser is the person invited.
            // Only they learn which workspace to open, and see their own role there.
            'reader' => $signedIn === null || $unproven ? null : ($isInvitee ? 'invitee' : 'other'),
            'tenant_id' => $isInvitee ? $preview['tenant_id'] : null,
            // WHIT-1168: off means a new invitee accepts by signing in with the
            // identity provider, never by choosing a password.
            'password_sign_in' => PasswordSignIn::allowed($this->settings),
            'suggested_name' => $preview['suggested_name'],
            'inviter_name' => $preview['inviter_name'],
            'role_name' => $preview['role_name'],
            // WHIT-1428: an invitation to a customer's account, and where it lands.
            'customer_account' => $preview['customer_account'],
            'customer_area_path' => $preview['customer_area_path'],
            'for_chats' => $preview['for_chats'],
            // WHIT-2100: whoever accepts it owns the workspace.
            'makes_owner' => $preview['makes_owner'],
        ]], 200);
    }

    /**
     * POST /api/v1/invitations/accept — consume the token.
     *
     * A password is required only when the address has no profile yet; one sent
     * alongside an address that already has an account is ignored rather than
     * applied, because joining a workspace is not a credential change. `language`
     * is the one the page was read in, and only a new account starts with it.
     * `name` is what the person wants to be called; it is used wherever the
     * password is, and the inviter's suggestion only when it is absent.
     */
    public function accept(Request $request): Response
    {
        $throttled = $this->throttle($request);
        if ($throttled instanceof Response) {
            return $throttled;
        }

        $body = JsonBody::parsed($request);
        $token = (string) ($body['token'] ?? '');
        $password = (string) ($body['password'] ?? '');

        if (trim($token) === '') {
            return Response::error('An invitation token is required', 422);
        }

        $name = null;
        if (($body['name'] ?? null) !== null) {
            $name = ChosenName::clean($body['name']);
            if ($name === null) {
                return Response::error('Enter a name of up to ' . ChosenName::MAX_LENGTH . ' characters', 422, ['field' => 'name']);
            }
        }

        $passwordAllowed = PasswordSignIn::allowed($this->settings);
        $passwordHash = null;
        if ($password !== '' && $passwordAllowed) {
            try {
                PasswordPolicy::validate($password);
            } catch (\InvalidArgumentException $e) {
                // The policy's own sentence: too short, too long, or breached
                // (CE-7). Bound to a local first, as UsersApiHandler does: it is
                // written by the policy for the person typing, not driver text.
                $validationError = $e->getMessage();
                return Response::error($validationError, 422);
            }
            $passwordHash = password_hash($password, PASSWORD_BCRYPT);
        }

        try {
            $result = $this->service->accept($token, $passwordHash, is_string($body['language'] ?? null) ? $body['language'] : null, $name);
        } catch (\Throwable $e) {
            error_log('[invitations] accept failed: ' . $e->getMessage());

            return Response::error('Failed to accept the invitation', 500);
        }

        return $this->outcome($request, $result, $passwordAllowed, $token);
    }

    /**
     * POST /api/v1/me/workspaces/invitations/{id}/accept (WHIT-1365): the
     * signed-in person accepts an invitation sent to an address their account
     * has confirmed, without the emailed link. Anybody else's answers 404.
     *
     * @param array<string, string> $params
     */
    public function acceptMine(Request $request, array $params = []): Response
    {
        $profileId = self::person($request);
        if ($profileId === null) {
            return Response::error('Authentication required', 401);
        }
        $throttled = $this->throttle($request);
        if ($throttled instanceof Response) {
            return $throttled;
        }

        try {
            $result = $this->service->acceptAsPerson((int) ($params['id'] ?? 0), $profileId);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[invitations] accept failed', $e);

            return Response::error('Failed to accept the invitation', 500);
        }
        if ($result['result'] === InvitationService::ACCEPT_INVALID) {
            return Response::error(self::NOT_WAITING, 404, ['code' => 'invitation_gone']);
        }

        return $this->outcome($request, $result, true, '');
    }

    /**
     * POST /api/v1/me/workspaces/invitations/{id}/decline (WHIT-1365).
     *
     * @param array<string, string> $params
     */
    public function declineMine(Request $request, array $params = []): Response
    {
        $profileId = self::person($request);
        if ($profileId === null) {
            return Response::error('Authentication required', 401);
        }
        $throttled = $this->throttle($request);
        if ($throttled instanceof Response) {
            return $throttled;
        }

        $id = (int) ($params['id'] ?? 0);
        $tenantId = $this->service->declineAsPerson($id, $profileId);
        if ($tenantId === null) {
            return Response::error(self::NOT_WAITING, 404, ['code' => 'invitation_gone']);
        }
        $this->audit->record('tenant.invitation.declined', [
            'tenant_id' => $tenantId,
            'actor_user_id' => $profileId,
            'target_type' => 'invitation',
            'target_id' => $id,
            'ip_address' => ClientIp::fromRequest($request),
        ]);

        return Response::json([], 204);
    }

    private static function person(Request $request): ?int
    {
        $actor = $request->user;

        return is_object($actor) && isset($actor->profile_id) && is_int($actor->profile_id) && $actor->profile_id > 0
            ? $actor->profile_id
            : null;
    }

    /**
     * @param array{result: string, tenant_id: int|null, profile_id: int|null, enter_as?: string, password_kept?: true} $result
     */
    private function outcome(Request $request, array $result, bool $passwordAllowed, string $token): Response
    {
        return match ($result['result']) {
            InvitationService::ACCEPT_JOINED,
            InvitationService::ACCEPT_ALREADY_MEMBER => $this->accepted($request, $result),

            // The token is still good — the invitee simply has to pick a
            // password. Safe to say plainly: they already hold a valid token.
            InvitationService::ACCEPT_PASSWORD_REQUIRED => $passwordAllowed
                ? Response::error('Choose a password to finish setting up your account', 422)
                // No account yet and no passwords here: the invitee signs in
                // with the identity provider, which brings them back to accept.
                : PasswordSignIn::refusal(),

            // An administrator suspended this account. Say so rather than
            // pretending the link is broken, so the invitee knows who to ask.
            InvitationService::ACCEPT_SUSPENDED => Response::error(
                'Your access to this workspace has been suspended. Contact an administrator.',
                409,
                ['code' => 'suspended']
            ),

            // #2663: plan seat limit reached while accepting a staff invitation.
            InvitationService::ACCEPT_SEAT_LIMIT => Response::error(
                'This workspace has reached its staff limit. Contact an administrator to upgrade the plan.',
                409,
                ['code' => 'seat_limit']
            ),

            InvitationService::ACCEPT_ACCOUNT_OFF => $this->accountOff($request, (int) $result['tenant_id'], (int) $result['profile_id']),

            default => $this->invalid($request, $token),
        };
    }

    // ── internals ────────────────────────────────────────────────────────────

    /**
     * @param array{result: string, tenant_id: int|null, profile_id: int|null, enter_as?: string, password_kept?: true} $result
     */
    private function accepted(Request $request, array $result): Response
    {
        $this->audit->record('tenant.invitation.accepted', [
            'tenant_id' => $result['tenant_id'] ?? self::SYSTEM_TENANT_ID,
            'actor_user_id' => $result['profile_id'],
            'target_type' => 'profile',
            'target_id' => $result['profile_id'],
            'ip_address' => ClientIp::fromRequest($request),
        ]);

        return Response::json(['data' => [
            'status' => $result['result'],
            'message' => $result['result'] === InvitationService::ACCEPT_ALREADY_MEMBER
                ? 'You already have access to this workspace. Sign in to continue.'
                : 'Your invitation has been accepted. Sign in to continue.',
        ] + $this->entry($request, $result) + (isset($result['password_kept']) ? ['password_kept' => true] : [])], 200);
    }

    /**
     * Sign in the person this link has just made an account for, or say they
     * sign in themselves. The invitation is already accepted, so nothing that
     * goes wrong here may look like a failure of it.
     *
     * @param array{result: string, tenant_id: int|null, profile_id: int|null, enter_as?: string, password_kept?: true} $result
     * @return array{signed_in: bool, enrollment_token?: string}
     */
    private function entry(Request $request, array $result): array
    {
        if ($this->enter === null || !isset($result['enter_as'], $result['profile_id'], $result['tenant_id'])) {
            return ['signed_in' => false];
        }
        try {
            $answer = ($this->enter)($result['profile_id'], $result['tenant_id'], $result['enter_as'], $request);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[invitations] entry failed', $e);

            return ['signed_in' => false];
        }
        if ($answer->getStatusCode() === 200) {
            return ['signed_in' => true];
        }
        // The workspace wants a second step before anything is shown (WC-525).
        $token = json_decode($answer->getBody(), true)['enrollment_token'] ?? null;

        return ['signed_in' => false] + (is_string($token) ? ['enrollment_token' => $token] : []);
    }

    /**
     * The first owner's account is switched off (WHIT-2100). Said when the link
     * is opened too, so nobody chooses a password first, and written in the
     * workspace's log each time: it is waiting for an owner who can't come in.
     */
    private function accountOff(Request $request, int $tenantId, int $profileId): Response
    {
        $this->audit->record(WorkspaceOwnership::AUDIT_FIRST_REFUSED, [
            'tenant_id' => $tenantId,
            'actor_user_id' => null,
            'target_type' => 'profile',
            'target_id' => $profileId,
            'metadata' => ['reason' => InvitationService::ACCEPT_ACCOUNT_OFF],
            'ip_address' => ClientIp::fromRequest($request),
        ]);

        return Response::error(
            'The account with this address is switched off, so it can\'t become the owner. Ask whoever set up this workspace to switch it on, then open the same link again.',
            409,
            ['code' => InvitationService::ACCEPT_ACCOUNT_OFF]
        );
    }

    private function invalid(Request $request, string $token): Response
    {
        $this->audit->record('tenant.invitation.accept_failed', [
            'tenant_id' => self::SYSTEM_TENANT_ID,
            'ip_address' => ClientIp::fromRequest($request),
        ]);

        return $this->linkError($token, 400);
    }

    private function linkError(string $token, int $status): Response
    {
        $why = $this->service->whyNot($token);

        return Response::error(self::LINK[$why], $status, ['code' => $why]);
    }

    /**
     * Per-IP ceiling shared by preview and accept.
     *
     * Counted before the token is looked at, so the boundary carries no
     * information about whether a token was real.
     */
    private function throttle(Request $request): ?Response
    {
        $ip = ClientIp::fromRequest($request);
        if ($ip === null) {
            return null;
        }

        return RateLimits::invitationAcceptPerAddress()->take($this->store, 'invite:accept:ip:' . ClientIp::countingKey($ip));
    }

    /**
     * The token from `?token=…`.
     *
     * Both sources, as everywhere else in src/Api: the request path carries the
     * query under the test harness and under some SAPI configurations, $_GET
     * under others. `parse_str` can yield arrays for `?token[]=x`, so anything
     * that is not a plain string is treated as absent.
     */
    private function tokenFromQuery(Request $request): string
    {
        $query = parse_url($request->getPath(), PHP_URL_QUERY);
        if (is_string($query) && $query !== '') {
            $params = [];
            parse_str($query, $params);
            if (is_string($params['token'] ?? null)) {
                return $params['token'];
            }
        }

        return is_string($_GET['token'] ?? null) ? $_GET['token'] : '';
    }
}
