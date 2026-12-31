<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Auth\AuthHandler;
use Whity\Auth\EmailSignInCodes;
use Whity\Auth\ReturnedCodeEmails;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Branding\HostResolver;
use Whity\Core\Branding\TenantHostRepository;
use Whity\Core\Form\FormRepository;
use Whity\Core\Form\PublicFormLink;
use Whity\Core\Http\AfterResponse;
use Whity\Core\Http\RequestHost;
use Whity\Core\Identity\AuthMethod;
use Whity\Core\Identity\ProfileProvisioner;
use Whity\Core\Plugin\PublicForm\BotCheck;
use Whity\Core\RateLimit\ClientIp;
use Whity\Core\RateLimit\RateLimits;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Signup\CustomerSignupService;
use Whity\Core\Signup\EmailSignInCodeMailer;
use Whity\Core\Signup\SignInSignUpHint;
use Whity\Core\Signup\WorkspaceSignupSettings;
use Whity\Core\Store\SharedStoreInterface;
use Whity\Http\CredentialRefusal;
use Whity\Http\JsonBody;
use Whity\Http\Validation\Field;
use Whity\Http\Validation\FieldValidator;

/**
 * Signing in with an email address and a six-digit code (WHIT-1617).
 *
 *   POST /api/v1/auth/email-code         ask for a code
 *   POST /api/v1/auth/email-code/verify  use it
 *   POST /api/v1/auth/email-code/returned  whether its email came back (WHIT-2260)
 *
 * FROM A FORM (`form`, its public slug) anybody whose address the workspace's
 * sign-up accepts gets a code; the right code joins them as a customer, under
 * the same rules as its join page, and signs them in to that workspace. There
 * is no account to create first. FROM THE SIGN-IN PAGE a person who already has
 * an account gets one; so does a newcomer when the site stands for one
 * workspace (its host's, or the only one taking sign-ups) whose sign-up
 * accepts the address, and the code joins them there (WHIT-1687).
 *
 * NO ENUMERATION. Asking answers the same 202 whether or not a code was sent.
 * The one refusal names the form's accepted domains rule, which its page
 * already shows. Whether the address is new is told only to somebody holding a
 * right code.
 *
 * A code proves the mailbox, as a password reset link does, and nothing more:
 * two-step verification still follows, a deactivated account stays out, and an
 * account an identity provider governs alone gets no code (#917).
 */
final class EmailCodeSignInHandler
{
    private const WRONG = 'That code is not right, or has expired';

    public function __construct(
        private readonly \PDO $db,
        private readonly EmailSignInCodes $codes,
        private readonly EmailSignInCodeMailer $mailer,
        private readonly AuthHandler $auth,
        private readonly CustomerSignupService $signups,
        private readonly WorkspaceSignupSettings $signupSettings,
        private readonly FormRepository $forms,
        private readonly HostResolver $hosts,
        private readonly TenantHostRepository $tenants,
        private readonly BotCheck $bot,
        private readonly SharedStoreInterface $store,
        private readonly AuditLogger $audit,
        private readonly SettingsService $settings,
        private readonly ?SignInSignUpHint $signInPage = null,
        private readonly ?ReturnedCodeEmails $returned = null,
    ) {
    }

    public function request(Request $request): Response
    {
        if (!EmailSignInCodes::allowed($this->settings)) {
            return Response::error('Sign-in by emailed code is turned off on this server', 404);
        }
        $ip = ClientIp::fromRequest($request);
        if ($ip !== null && ($limited = RateLimits::emailCodePerAddress()->take($this->store, 'emailcode:ip:' . ClientIp::countingKey($ip))) !== null) {
            return $limited;
        }

        $body = JsonBody::parsed($request);
        $checked = FieldValidator::check($body, ['email' => Field::email()->required()->maxBytes(255)]);
        if ($checked->has('email')) {
            return $checked->refusal('Enter a valid email address', ['email' => 'invalid']);
        }
        $email = $checked->value('email');

        $form = null;
        if (isset($body['form'])) {
            $form = $this->form($request, $body['form']);
            if ($form === null) {
                return Response::error('This form is not available', 404);
            }
        }

        // The same bot-check rule as the join page: mail goes to an address a
        // stranger typed.
        if ($this->bot->isRequired() ? !$this->bot->isReady() : !$this->bot->allowsNoBotCheck()) {
            return Response::error('Sign-in by emailed code is not set up yet', 409, ['code' => 'bot_check_unavailable']);
        }
        if ($this->bot->isRequired()) {
            $verdict = $this->bot->verify((string) (is_string($body['bot_token'] ?? null) ? $body['bot_token'] : ''), $ip);
            if ($verdict === BotCheck::UNREACHABLE) {
                return Response::error('This is unavailable right now. Try again later.', 503);
            }
            if ($verdict !== BotCheck::PASSED) {
                return Response::error('We couldn\'t confirm you are a person. Try again.', 422, ['bot_token' => 'failed']);
            }
        }

        $joins = false;
        // WHIT-1686: from the sign-in page, whether the address is outside the
        // domains its workspace takes sign-ups from. It depends on the domain
        // alone, never on whether the address has an account, and a person
        // who has one still gets a code.
        $outsideDomains = false;
        // WHIT-1687: on a site that stands for one workspace, a newcomer whose
        // address its sign-up accepts joins it with the code, as from a form.
        $joinTenantId = null;
        if ($form === null && ($tenantId = $this->signInWorkspace($request)) !== null) {
            $signup = $this->signupSettings->get($tenantId);
            $open = $signup['mode'] !== WorkspaceSignupSettings::MODE_OFF && $signup['role_id'] !== null;
            $outsideDomains = $open && !WorkspaceSignupSettings::emailAllowed($email, WorkspaceSignupSettings::acceptedDomains($signup));
            if ($open && !$outsideDomains) {
                $joins = true;
                $joinTenantId = $tenantId;
                if (($limited = RateLimits::emailCodePerWorkspace()->take($this->store, 'emailcode:tenant:' . $tenantId)) !== null) {
                    return $limited;
                }
            }
        }
        if ($form !== null) {
            $signup = $this->signupSettings->get($form['tenant_id']);
            $joins = $signup['mode'] !== WorkspaceSignupSettings::MODE_OFF && $signup['role_id'] !== null;
            if ($joins && !WorkspaceSignupSettings::emailAllowed($email, WorkspaceSignupSettings::acceptedDomains($signup))) {
                return Response::error('This form only accepts some email addresses', 422, ['email' => 'domain']);
            }
            if (($limited = RateLimits::emailCodePerWorkspace()->take($this->store, 'emailcode:tenant:' . $form['tenant_id'])) !== null) {
                return $limited;
            }
        }

        // Counted for every address alike, so the limit says nothing either.
        if (($limited = RateLimits::emailCodePerEmail()->take($this->store, 'emailcode:email:' . hash('sha256', $email))) !== null) {
            return $limited;
        }

        try {
            $profileId = (new ProfileProvisioner($this->db))->verifiedOwner($email);
            $send = $profileId === null ? $joins : !(new AuthMethod($this->db))->refusesLocalPassword($profileId);
            $issued = $this->codes->issue($email, $form['id'] ?? null, $send);
            // A newcomer's mail names the workspace the code joins.
            $workspace = $form['tenant_id'] ?? ($profileId === null ? $joinTenantId : null);
            // WHIT-2260: heard only where every accepted address gets a code.
            // Elsewhere only an account does, and a report would tell of one.
            $hears = $joins ? ($form['tenant_id'] ?? $joinTenantId) : null;
            $watch = $hears !== null && $this->returned?->reach($hears) === true;
            $messageId = $watch ? $this->returned->messageId($hears, $issued['id']) : null;
            if ($send) {
                // Sent once the answer has gone out, so that neither how long
                // it took nor a failed send says anything about the address.
                $name = $workspace === null ? null : $this->tenants->findNameById($workspace);
                $language = ($body['language'] ?? null) === 'ar' ? 'ar' : 'en';
                AfterResponse::defer(function () use ($email, $issued, $name, $language, $messageId): void {
                    try {
                        $this->mailer->send($email, $issued['code'], $name, $language, $messageId);
                    } catch (\Throwable $e) {
                        \Whity\Core\Log\ScrubbedErrorLog::write('[email-code] sending failed: ' . $e->getMessage());
                    }
                });
            }
        } catch (\Throwable $e) {
            \Whity\Core\Log\ScrubbedErrorLog::write('[email-code] could not make a code: ' . $e->getMessage());

            return Response::error('We couldn\'t send the code. Try again later.', 503);
        }

        return Response::json(['data' => [
            'challenge' => $issued['id'],
            'expires_in' => EmailSignInCodes::TTL_SECONDS,
            'message' => 'If this address can be used here, we have sent it a code.',
            'outside_domains' => $outsideDomains,
            'watch' => $watch,
        ]], 202);
    }

    /**
     * Whether the email with a code came back, told only to the browser that
     * asked for the code. An unknown handle gets the same answer as an email
     * nothing is known about.
     */
    public function returned(Request $request): Response
    {
        if (!EmailSignInCodes::allowed($this->settings)) {
            return Response::error('Sign-in by emailed code is turned off on this server', 404);
        }
        $ip = ClientIp::fromRequest($request);
        if ($ip !== null && ($limited = RateLimits::emailCodeReturnedPerAddress()->take($this->store, 'emailcode:returned:ip:' . ClientIp::countingKey($ip))) !== null) {
            return $limited;
        }
        $body = JsonBody::parsed($request);
        $id = is_string($body['challenge'] ?? null) ? $body['challenge'] : '';

        return Response::json(['data' => ['returned' => $id === '' ? null : $this->returned?->why($id)]], 200);
    }

    public function verify(Request $request): Response
    {
        if (!EmailSignInCodes::allowed($this->settings)) {
            return Response::error('Sign-in by emailed code is turned off on this server', 404);
        }
        $ip = ClientIp::fromRequest($request);
        if ($ip !== null && ($limited = RateLimits::emailCodeVerifyPerAddress()->take($this->store, 'emailcode:verify:ip:' . ClientIp::countingKey($ip))) !== null) {
            return $limited;
        }

        $body = JsonBody::parsed($request);
        $id = is_string($body['challenge'] ?? null) ? $body['challenge'] : '';
        $code = is_string($body['code'] ?? null) ? (string) preg_replace('/\D/', '', $body['code']) : '';
        $name = is_string($body['name'] ?? null) ? trim($body['name']) : '';
        $found = $id !== '' && strlen($code) === 6 ? $this->codes->check($id, $code) : null;
        if ($found === null) {
            $this->audit->record('auth.login.failure', [
                'tenant_id' => 0, 'ip_address' => $ip, 'metadata' => ['reason' => 'invalid_email_code', 'via' => 'email_code'],
            ]);

            return CredentialRefusal::error(self::WRONG, ['code' => 'invalid']);
        }

        $email = $found['email'];
        $provisioner = new ProfileProvisioner($this->db);
        $profileId = $provisioner->verifiedOwner($email);
        $tenantId = $found['tenant_id'];
        // WHIT-1687: a right code for an address with no account that names no
        // form was sent from the sign-in page because its workspace takes the
        // address, so it joins that workspace. Only a newcomer: somebody with
        // an account signs in as before, with no membership added behind their
        // back. joinByEmail applies the workspace's sign-up rules again.
        if ($profileId === null && $tenantId === null) {
            $tenantId = $this->signInWorkspace($request);
        }

        if ($profileId === null && $tenantId === null) {
            return CredentialRefusal::error(self::WRONG, ['code' => 'invalid']);
        }
        // New here: what they send goes under their name, so ask for it once.
        // The code stays good for the second try.
        if ($profileId === null && ($name === '' || mb_strlen($name) > 120)) {
            return Response::error('Enter your name', 422, ['name' => 'required']);
        }
        if (!$this->codes->spend($id)) {
            return CredentialRefusal::error(self::WRONG, ['code' => 'invalid']);
        }
        if ($profileId !== null) {
            $provisioner->addressShown($profileId, $email, ProfileProvisioner::SHOWN_BY_CODE);
        }

        if ($tenantId !== null) {
            $joined = $this->signups->joinByEmail($tenantId, $email, $name);
            $profileId = $joined['profile_id'];
            if ($profileId === null) {
                return Response::error('This workspace is not taking new people right now', 409, ['reason' => $joined['result']]);
            }
            if (in_array($joined['result'], [CustomerSignupService::CONFIRM_JOINED, CustomerSignupService::CONFIRM_PENDING], true)) {
                $this->audit->record('tenant.signup.confirmed', [
                    'tenant_id' => $tenantId, 'actor_user_id' => $profileId, 'target_type' => 'profile', 'target_id' => $profileId,
                    'ip_address' => $ip, 'metadata' => ['outcome' => $joined['result'], 'via' => 'email_code'],
                ]);
            }
            if ($joined['result'] === CustomerSignupService::CONFIRM_PENDING) {
                return Response::json(['data' => ['status' => 'pending_approval']], 200);
            }
            if (in_array($joined['result'], [CustomerSignupService::CONFIRM_REFUSED, CustomerSignupService::CONFIRM_DOMAIN], true)) {
                $paused = $this->auth->pausedAccess($profileId, $request, $tenantId, 'email_code');
                if ($paused !== null) {
                    return $paused;
                }

                return Response::error('You can\'t join this workspace. Contact it if you think this is wrong.', 409, ['reason' => 'refused']);
            }
        }

        return $this->auth->completeEmailCodeLogin((int) $profileId, $email, $request, $tenantId);
    }

    /** The workspace the sign-in page stands for, or null ({@see SignInSignUpHint::signInWorkspace()}). */
    private function signInWorkspace(Request $request): ?int
    {
        return $this->signInPage?->signInWorkspace($this->hosts->resolveTenantIdByHost(RequestHost::fromRequest($request)));
    }

    /** @return array{id: int, tenant_id: int}|null A form that asks for sign-in, on this host. */
    private function form(Request $request, mixed $slug): ?array
    {
        $slug = is_string($slug) ? PublicFormLink::address($slug) : null;
        if ($slug === null) {
            return null;
        }
        $form = $this->forms->findByPublicSlug($slug);
        if ($form === null || !PublicFormLink::servesPublicly($form) || ($form['public_requires_sign_in'] ?? false) !== true) {
            return null;
        }
        $host = $this->hosts->resolveTenantIdByHost(RequestHost::fromRequest($request));
        if ($host !== null && $host !== (int) $form['tenant_id']) {
            return null;
        }

        return ['id' => (int) $form['id'], 'tenant_id' => (int) $form['tenant_id']];
    }
}
