<?php

declare(strict_types=1);

namespace Whity\Api;

use PDO;
use Whity\Auth\LoginThrottleService;
use Whity\Auth\TokenValidator;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Db\DbBool;
use Whity\Core\Identity\AuthMethod;
use Whity\Core\Identity\EmailAddress;
use Whity\Core\Identity\EmailVerificationProvider;
use Whity\Core\Identity\ProfileEmailRepository;
use Whity\Core\Identity\WhityIdEmails;
use Whity\Core\Mail\AccountSecurityMailer;
use Whity\Core\RateLimit\ClientIp;
use Whity\Core\RateLimit\RateLimits;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Store\SharedStoreInterface;
use Whity\Http\CredentialRefusal;
use Whity\Http\JsonBody;

/**
 * Self-service multi-email management for the signed-in user:
 *   GET    /api/me/emails                       → list the caller's email addresses
 *   POST   /api/me/emails                        → add a new (unverified) address
 *   POST   /api/me/emails/{id}/resend-verification → resend the verification link
 *   POST   /api/me/emails/{id}/set-primary        → promote a verified address to primary
 *   DELETE /api/me/emails/{id}                    → remove an address
 *
 * Self-authenticating via the access token (cookie, or Bearer for token mode),
 * exactly like {@see MeIdentitiesApiHandler}. Every operation is scoped to the
 * caller's OWN profile_id — an id belonging to another profile is reported as a
 * plain 404 (never revealing that the row exists at all).
 *
 * A newly-added address is ALWAYS inserted unverified, regardless of whether
 * {@see \Whity\Core\Identity\EmailVerificationPolicy} enforces verification at
 * REGISTRATION time — that policy only governs the primary email at signup;
 * proving ownership of an additionally-added address is a separate, always-on
 * requirement here.
 *
 * Lockout guards: a caller can never remove their only email address, and
 * cannot remove their CURRENT primary address while any other address exists
 * (they must promote a different one to primary first) — so an account can
 * never end up with zero emails or an ambiguous primary.
 */
final class MeEmailsApiHandler
{
    /** Hard cap on addresses per profile — generous, but not unbounded. */
    public const MAX_EMAILS_PER_PROFILE = 10;

    private const MAX_EMAIL_LENGTH = 255;

    /** The workspace open in this request, for the look of an email about the account. */
    private int $workspace = 0;

    public function __construct(
        private readonly TokenValidator $tokenValidator,
        private readonly ProfileEmailRepository $emails,
        private readonly EmailVerificationProvider $verificationProvider,
        private readonly SharedStoreInterface $store,
        private readonly AuditLogger $audit,
        private readonly PDO $db,
        private readonly ?LoginThrottleService $proofThrottle = null,
        private readonly ?AccountSecurityMailer $mailer = null,
    ) {
    }

    public function list(Request $request): Response
    {
        $profileId = $this->resolveProfileId($request);
        if ($profileId === null) {
            return Response::error('Authentication required', 401);
        }

        $rows = array_map(
            self::toPublicEmail(...),
            $this->emails->findByProfileId($profileId),
        );

        return Response::json(['data' => $rows]);
    }

    public function add(Request $request): Response
    {
        $profileId = $this->resolveProfileId($request);
        if ($profileId === null) {
            return Response::error('Authentication required', 401);
        }

        // #2517: throttle add+delete email bombing and global email enumeration.
        if (($limited = RateLimits::meEmailsResend()->take($this->store, 'me-emails:add:profile:' . $profileId)) !== null) {
            return $limited;
        }

        $body = JsonBody::parsed($request);
        $email = strtolower(trim((string) ($body['email'] ?? '')));

        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false || strlen($email) > self::MAX_EMAIL_LENGTH) {
            return Response::error('A valid email address is required', 422, ['code' => 'email_invalid']);
        }

        if ($this->emails->countForProfile($profileId) >= self::MAX_EMAILS_PER_PROFILE) {
            return Response::error('You have reached the maximum number of email addresses', 422, ['code' => 'too_many_emails', 'limit' => self::MAX_EMAILS_PER_PROFILE]);
        }

        // An address signs in and resets the password, so adding one asks for the
        // password first, as changing it on the profile does.
        if (($refused = $this->passwordNeeded($request, $profileId, $body)) !== null) {
            return $refused;
        }

        // profile_emails.email is globally unique (ADR 0005 §2) — this covers
        // both "already yours" and "belongs to another profile" without
        // distinguishing the two in the response (no enumeration of other
        // profiles' addresses).
        if ($this->emails->findByEmail($email) !== null) {
            return Response::error('This email address is already registered', 409, ['code' => 'email_taken']);
        }

        $id = $this->emails->insert($profileId, $email, verified: false, isPrimary: false);

        try {
            $this->verificationProvider->sendVerification($profileId, $email);
        } catch (\Throwable $e) {
            // Delivery failure must not fail the request — the row is created and
            // verification can be re-requested via resend-verification.
            error_log('[me-emails] verification dispatch failed: ' . $e->getMessage());
        }

        $this->audit->record('profile_email.added', [
            'target_type' => 'profile_email',
            'target_id' => $id,
            'ip_address' => ClientIp::fromRequest($request),
        ]);
        $this->mailer?->addressAdded($profileId, $this->workspace, $email);

        $row = $this->emails->findById($id);
        if ($row === null) {
            return Response::error('Failed to add email address', 500);
        }

        return Response::json(['data' => self::toPublicEmail($row)], 201);
    }

    /**
     * @param array<string, string> $params
     */
    public function resendVerification(Request $request, array $params): Response
    {
        $profileId = $this->resolveProfileId($request);
        if ($profileId === null) {
            return Response::error('Authentication required', 401);
        }

        $row = $this->findOwn($profileId, $params);
        if ($row === null) {
            return Response::error('Email address not found', 404, ['code' => 'email_gone']);
        }

        if ($row['verified'] === true) {
            return Response::error('This email address is already verified', 400, ['code' => 'email_confirmed']);
        }

        $limited = RateLimits::meEmailsResend()->take($this->store, 'me-emails:resend:' . $row['id']);
        if ($limited !== null) {
            return $limited;
        }

        try {
            $this->verificationProvider->sendVerification($profileId, (string) $row['email']);
        } catch (\Throwable $e) {
            error_log('[me-emails] resend dispatch failed: ' . $e->getMessage());
        }

        $this->audit->record('profile_email.verification_resent', [
            'target_type' => 'profile_email',
            'target_id' => $row['id'],
            'ip_address' => ClientIp::fromRequest($request),
        ]);

        return Response::json(['data' => ['message' => 'Verification email sent']], 202);
    }

    /**
     * @param array<string, string> $params
     */
    public function setPrimary(Request $request, array $params): Response
    {
        $profileId = $this->resolveProfileId($request);
        if ($profileId === null) {
            return Response::error('Authentication required', 401);
        }

        $row = $this->findOwn($profileId, $params);
        if ($row === null) {
            return Response::error('Email address not found', 404, ['code' => 'email_gone']);
        }

        if ($row['verified'] !== true) {
            return Response::error('Verify this email address before setting it as primary', 400, ['code' => 'email_unconfirmed']);
        }

        $before = (string) ($this->emails->findPrimaryForProfile($profileId)['email'] ?? '');
        $this->emails->setPrimary($profileId, (int) $row['id']);
        if ($before !== '' && EmailAddress::normalise($before) !== EmailAddress::normalise((string) $row['email'])) {
            $this->mailer?->mainAddressChanged($profileId, $this->workspace, $before, (string) $row['email']);
        }

        $this->audit->record('profile_email.primary_set', [
            'target_type' => 'profile_email',
            'target_id' => $row['id'],
        ]);

        $updated = $this->emails->findById((int) $row['id']);
        if ($updated === null) {
            return Response::error('Email address not found', 404, ['code' => 'email_gone']);
        }

        return Response::json(['data' => self::toPublicEmail($updated)]);
    }

    /**
     * @param array<string, string> $params
     */
    public function remove(Request $request, array $params): Response
    {
        $profileId = $this->resolveProfileId($request);
        if ($profileId === null) {
            return Response::error('Authentication required', 401);
        }

        $row = $this->findOwn($profileId, $params);
        if ($row === null) {
            return Response::error('Email address not found', 404, ['code' => 'email_gone']);
        }

        // WHIT-1549: removed here it would be back on the next sign-in.
        if (self::managedBy($row) !== null) {
            return Response::error('This address comes from your Whity ID. Remove it there.', 409, ['code' => 'email_managed']);
        }

        if ($this->emails->countForProfile($profileId) <= 1) {
            return Response::error('Cannot remove your only email address', 409, ['code' => 'email_only']);
        }

        if ($row['is_primary'] === true) {
            return Response::error(
                'Cannot remove your primary email address. Set a different address as primary first.',
                409,
                ['code' => 'email_primary']
            );
        }

        if ($this->emails->delete((int) $row['id']) === 0) {
            return Response::error('Email address not found', 404, ['code' => 'email_gone']);
        }
        // A reset link that went to it, or to an address not noted, stops working.
        // Password_resets is a sanctioned GLOBAL identity table (ADR 0005 §2)
        $this->db->prepare('DELETE FROM password_resets WHERE profile_id = ? AND consumed_at IS NULL AND (email IS NULL OR ' . EmailAddress::MATCH . ')')
            ->execute([$profileId, EmailAddress::normalise((string) $row['email'])]);

        $this->audit->record('profile_email.removed', [
            'target_type' => 'profile_email',
            'target_id' => $row['id'],
        ]);

        return Response::json([], 204);
    }

    /**
     * Resolve a profile_emails row from the `id` route param, scoped to the
     * caller's own profile — a foreign or unknown id resolves to null (404),
     * never revealing which case it was.
     *
     * @param array<string, string> $params
     * @return array<string, mixed>|null
     */
    private function findOwn(int $profileId, array $params): ?array
    {
        $id = (int) ($params['id'] ?? 0);
        if ($id <= 0) {
            return null;
        }

        $row = $this->emails->findById($id);
        if ($row === null || (int) $row['profile_id'] !== $profileId) {
            return null;
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function toPublicEmail(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'email' => (string) $row['email'],
            'verified' => DbBool::of($row['verified']),
            'isPrimary' => DbBool::of($row['is_primary']),
            'createdAt' => (string) $row['created_at'],
            'managedBy' => self::managedBy($row),
        ];
    }

    /**
     * Who keeps this address: `whity_id` when the person's Whity ID sends it on
     * every sign-in (WHIT-1549), null when it was added here.
     *
     * @param array<string, mixed> $row
     */
    private static function managedBy(array $row): ?string
    {
        return ($row['source'] ?? null) === WhityIdEmails::SOURCE ? WhityIdEmails::SOURCE : null;
    }

    /**
     * The refusal when the current password is missing or wrong; null when it is
     * right, or the account has none (it signs in with a provider or a code).
     *
     * @param array<string, mixed> $body
     */
    private function passwordNeeded(Request $request, int $profileId, array $body): ?Response
    {
        $password = is_string($body['current_password'] ?? null) ? $body['current_password'] : '';
        $ip = ClientIp::fromRequest($request);
        if ($password !== '' && $this->proofThrottle?->isThrottled($profileId, $ip) === true) {
            return Response::error('Too many attempts', 429, ['reason' => 'throttled']);
        }
        $right = (new AuthMethod($this->db))->passwordMatches($profileId, $password);
        if ($right === null) {
            return null;
        }
        if ($password === '') {
            return CredentialRefusal::error('Enter your current password to add an address', ['reason' => 'password_needed']);
        }
        if (!$right) {
            $this->proofThrottle?->recordFailure($profileId, $ip);

            return CredentialRefusal::error('Current password is incorrect', ['reason' => 'password_wrong']);
        }
        $this->proofThrottle?->clearUser($profileId);

        return null;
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
        $this->workspace = (int) ($claims['active_tenant_id'] ?? 0);
        $profileId = $claims['profile_id'] ?? null;
        return is_int($profileId) && $profileId > 0 ? $profileId : null;
    }
}
