<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Audit\AuditLogger;
use Whity\Core\Http\AfterResponse;
use Whity\Core\Identity\ProfileEmailRepository;
use Whity\Core\Identity\RequestReason;
use Whity\Core\Identity\TwoFactorRecoveryMailer;
use Whity\Core\Identity\TwoFactorRecoveryService;
use Whity\Core\RateLimit\ClientIp;
use Whity\Core\RateLimit\RateLimited;
use Whity\Core\RateLimit\RateLimits;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Store\SharedStoreInterface;
use Whity\Http\JsonBody;
use Whity\Http\Validation\Field;
use Whity\Http\Validation\FieldValidator;

/**
 * Public "I lost my 2FA device" recovery-request endpoints
 * (WC-password-reset-2fa-recovery):
 *   POST /api/v1/auth/2fa-recovery/request — submit an email, get a confirmation link
 *   POST /api/v1/auth/2fa-recovery/confirm — confirm the token; CREATES the pending admin request
 *
 * Both are PUBLIC + UNAUTHENTICATED by design: a user who lost both their
 * password AND their 2FA device has no session at all. Mirrors
 * {@see EmailVerificationHandler}'s request+confirm shape.
 *
 * This is a REQUEST, never an instant self-service action — `confirm` only
 * creates a PENDING entry in the admin approval queue; it never clears 2FA or
 * touches the target profile. An admin must explicitly approve
 * (see {@see TwoFactorRecoveryApprovalsApiHandler}) before anything changes.
 *
 * NO ENUMERATION: `request` returns the SAME 202 whether or not the address
 * exists AND regardless of whether the flow is even enabled
 * (`auth.self_2fa_recovery_enabled`). `confirm` returns a generic 400 for any
 * bad/expired/replayed token — token possession there already proves mailbox
 * ownership, so revealing "request submitted" on success is safe.
 *
 * Audited as system-level (tenant 0) identity events.
 */
final class TwoFactorRecoveryHandler
{
    private const SYSTEM_TENANT_ID = 0;

    public function __construct(
        private readonly TwoFactorRecoveryService $service,
        private readonly ProfileEmailRepository $emails,
        private readonly TwoFactorRecoveryMailer $mailer,
        private readonly SharedStoreInterface $store,
        private readonly AuditLogger $audit,
        private readonly SettingsService $settings,
    ) {}

    /**
     * POST /api/v1/auth/2fa-recovery/request — (re)issue a confirmation link.
     *
     * Rate-limited per-email and per-IP. Always answers 202 with a generic
     * message; dispatch happens only for a known address AND when
     * `auth.self_2fa_recovery_enabled` is on.
     */
    public function request(Request $request): Response
    {
        // #2174: the shared field validator; the sentence and status are unchanged.
        $checked = FieldValidator::check(JsonBody::parsed($request), [
            'email' => Field::email()->required()->maxBytes(255),
        ]);
        if (!$checked->ok()) {
            return $checked->refusal('A valid email address is required');
        }
        $email = $checked->value('email');

        $ip       = ClientIp::fromRequest($request);
        $emailKey = '2farecovery:req:email:' . hash('sha256', $email);
        $ipKey    = $ip !== null ? '2farecovery:req:ip:' . ClientIp::countingKey($ip) : null;

        $emailRule = RateLimits::twoFactorRecoveryPerEmail();
        $ipRule    = RateLimits::twoFactorRecoveryPerAddress();
        if ($emailRule->blocked($this->store, $emailKey) !== null
            || ($ipKey !== null && $ipRule->blocked($this->store, $ipKey) !== null)
        ) {
            return RateLimited::response(max(
                $this->store->ttl($emailKey),
                $ipKey !== null ? $this->store->ttl($ipKey) : 0
            ));
        }

        $emailRule->record($this->store, $emailKey);
        if ($ipKey !== null) {
            $ipRule->record($this->store, $ipKey);
        }

        if ($this->selfServiceEnabled()) {
            $row = $this->emails->findByEmail($email);
            // #2245: only a CONFIRMED address may receive a credential link. An
            // unconfirmed one may be a typo or somebody else's address, and the
            // link would hand them this account. The answer stays the same.
            if ($row !== null && ($row['verified'] ?? false) === true) {
                // Sent once the answer has gone out, so that how long it took says
                // nothing about the address.
                $device = \Whity\Core\Http\DeviceLabel::fromUserAgent($request->getHeader('User-Agent'));
                AfterResponse::defer(function () use ($row, $email, $ip, $device): void {
                    try {
                        $profileId = (int) $row['profile_id'];
                        // AG.1: the admins see where the request came from.
                        $token = $this->service->issue(
                            $profileId,
                            TwoFactorRecoveryService::DEFAULT_TTL_SECONDS,
                            $device,
                        );
                        $this->mailer->sendConfirmationLink($email, $token);
                        $this->audit->record('auth.2fa_recovery.requested', [
                            'tenant_id'   => self::SYSTEM_TENANT_ID,
                            'target_type' => 'profile',
                            'target_id'   => $profileId,
                            'ip_address'  => $ip,
                        ]);
                    } catch (\Throwable $e) {
                        error_log('[2fa-recovery] request dispatch failed: ' . $e->getMessage());
                    }
                });
            }
        }

        return Response::json([
            'data' => ['message' => 'If that address has an account, a confirmation link has been sent.'],
        ], 202);
    }

    /**
     * POST /api/v1/auth/2fa-recovery/confirm — consume the confirmation token.
     *
     * On success this CREATES the pending admin-queue entry; it does NOT touch
     * 2FA or any other profile field. Generic 400 for any unknown/expired/
     * replayed token.
     */
    public function confirm(Request $request): Response
    {
        // #2190: every failed try writes an audit row, so each address gets a
        // limit of its own before the token is looked at.
        $ip = ClientIp::fromRequest($request);
        if ($ip !== null
            && ($limited = RateLimits::twoFactorRecoveryConfirmPerAddress()->take($this->store, '2farecovery:confirm:ip:' . ClientIp::countingKey($ip))) !== null
        ) {
            return $limited;
        }

        // #2174: the token is read exactly as sent; the sentence and status are unchanged.
        $body    = JsonBody::parsed($request);
        $checked = FieldValidator::check($body, ['token' => Field::secret()->required()]);
        if (!$checked->ok()) {
            return $checked->refusal('A confirmation token is required');
        }
        $token = $checked->value('token');

        $result = $this->service->confirm($token, RequestReason::from($body['reason'] ?? null));

        if ($result === null) {
            $this->audit->record('auth.2fa_recovery.confirm_failed', [
                'tenant_id'  => self::SYSTEM_TENANT_ID,
                'ip_address' => ClientIp::fromRequest($request),
            ]);

            return Response::error('This confirmation link is invalid or has expired', 400);
        }

        $this->audit->record('auth.2fa_recovery.submitted', [
            'tenant_id'     => self::SYSTEM_TENANT_ID,
            'actor_user_id' => $result['profile_id'],
            'target_type'   => 'profile',
            'target_id'     => $result['profile_id'],
            'ip_address'    => ClientIp::fromRequest($request),
        ]);

        // Best-effort courtesy notice; must never fail the confirm response.
        try {
            $emailRow = $this->emails->findPrimaryForProfile($result['profile_id']);
        } catch (\Throwable) {
            $emailRow = null;
        }
        if (is_array($emailRow) && ($emailRow['email'] ?? '') !== '') {
            try {
                $this->mailer->sendSubmittedNotice((string) $emailRow['email']);
            } catch (\Throwable $e) {
                error_log('[2fa-recovery] submitted-notice dispatch failed: ' . $e->getMessage());
            }
        }

        return Response::json([
            'data' => [
                'status'  => 'pending',
                'message' => 'Your account-recovery request has been submitted for administrator review.',
            ],
        ], 200);
    }

    private function selfServiceEnabled(): bool
    {
        try {
            $global = $this->settings->getGlobal();
        } catch (\Throwable) {
            return false;
        }

        return (string) ($global[SettingsRegistry::SELF_2FA_RECOVERY_ENABLED] ?? 'false') === 'true';
    }
}
