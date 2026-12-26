<?php

declare(strict_types=1);

namespace Whity\Cli\Commands;

use PDO;
use Psr\Log\NullLogger;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Audit\AuditOrigin;
use Whity\Core\Http\FrontendUrls;
use Whity\Core\Identity\EmailAddress;
use Whity\Core\Identity\InvitationMailer;
use Whity\Core\Identity\InvitationService;
use Whity\Core\Identity\ProfileProvisioner;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Mail\EmailGate;
use Whity\Core\Mail\EmailLayout;
use Whity\Core\Mail\LazyMailer;
use Whity\Core\Mail\Mailer;
use Whity\Core\Mail\MailerFactory;
use Whity\Core\Security\EncryptedSecretStore;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Tenant\WorkspaceOwnership;

/**
 * `whity-cli tenant invite-owner` and `tenant owner-invitation` (WHIT-2100):
 * how whoever sets up a Whity for somebody else hands it to them, without ever
 * knowing their password or having a place in the workspace.
 *
 * Only here: no route, API key or agent tool issues such an invitation. The link
 * is emailed and never shown, also not when the email fails.
 */
final class FirstOwnerInvitation
{
    private readonly WorkspaceOwnership $ownership;
    private readonly InvitationService $invitations;

    public function __construct(
        private readonly PDO $db,
        private readonly ?InvitationMailer $mailer,
    ) {
        $this->ownership = new WorkspaceOwnership($db);
        $this->invitations = new InvitationService($db, new ProfileProvisioner($db));
        $this->invitations->useOwnership($this->ownership);
    }

    /** With this server's own mail settings and web address. */
    public static function forServer(PDO $db): self
    {
        $globals = new GlobalSettingsRepository($db);
        $settings = new SettingsService($globals, new TenantSettingsRepository($db));
        $sender = new BrandedEmailSender(
            new LazyMailer(static fn (): Mailer => MailerFactory::fromSettings($settings, $globals, EncryptedSecretStore::fromEnv($_ENV), new NullLogger())),
            new EmailLayout(),
            $settings,
        );
        $sender->useGate(new EmailGate($settings, $db));
        $accept = FrontendUrls::fromEnv()->link(FrontendUrls::INVITATION_ACCEPT);

        return new self($db, $accept === '' ? null : new InvitationMailer($sender, $accept, $db));
    }

    /** @param list<string> $argv `<workspace> <email>` */
    public function invite(array $argv): int
    {
        [$args, $json] = self::split($argv);
        $email = EmailAddress::normalise($args[1] ?? '');
        if (count($args) !== 2) {
            return $this->fail($json, 'usage', 'Usage: whity-cli tenant invite-owner <workspace> <email> [--json]');
        }
        $tenantId = $this->workspace($args[0]);
        if ($tenantId === null) {
            return $this->fail($json, 'no_workspace', 'There is no such workspace. whity-cli tenant list shows them.');
        }
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return $this->fail($json, 'bad_email', 'That is not an email address.');
        }
        // Asked before the earlier invitation ends, so nothing is lost for an email that could not go.
        if ($this->mailer === null) {
            return $this->fail($json, 'no_address', 'Nothing sent. Set FRONTEND_URL or APP_URL first, so the email can link to this server.');
        }
        if (!$this->mailer->canSend()) {
            return $this->fail($json, 'mail_off', 'Nothing sent. This server sends no invitation emails: set up email first.');
        }

        $made = $this->invitations->inviteFirstOwner($tenantId, $email);
        if ($made['result'] === InvitationService::INVITE_HAS_OWNER) {
            return $this->fail($json, 'has_owner', 'Nothing sent. This workspace already has an owner: they hand it over themselves, in Settings.');
        }
        if ($made['result'] !== InvitationService::INVITE_CREATED) {
            return $this->fail($json, 'not_open', 'Nothing sent. This workspace is not open.');
        }

        try {
            $sent = $this->mailer->sendInvitation($email, $tenantId, $made['token'], InvitationService::FIRST_OWNER_DAYS, true) === InvitationMailer::SENT;
        } catch (\Throwable) {
            // Its words may quote the email, and the email holds the link.
            $sent = false;
        }
        if (!$sent) {
            $this->invitations->revoke($made['id'], $tenantId);
        }
        (new AuditLogger($this->db, null, AuditOrigin::cli('tenant invite-owner')))->record(WorkspaceOwnership::AUDIT_FIRST_INVITED, [
            'tenant_id' => $tenantId,
            'target_type' => 'invitation',
            'target_id' => $made['id'],
            'metadata' => ['email_sent' => $sent, 'replaced_earlier' => $made['replaced']],
        ]);
        if (!$sent) {
            return $this->fail($json, 'mail_failed', 'The email could not be sent, so no invitation is open now. Check the email settings and run this again.');
        }

        return $this->say($json, $this->state($tenantId), $made['replaced'] ? 'Sent. The earlier invitation no longer works.' : 'Sent.');
    }

    /** @param list<string> $argv `<workspace>` */
    public function status(array $argv): int
    {
        [$args, $json] = self::split($argv);
        if (count($args) !== 1) {
            return $this->fail($json, 'usage', 'Usage: whity-cli tenant owner-invitation <workspace> [--json]');
        }
        $tenantId = $this->workspace($args[0]);

        return $tenantId === null
            ? $this->fail($json, 'no_workspace', 'There is no such workspace. whity-cli tenant list shows them.')
            : $this->say($json, $this->state($tenantId), null);
    }

    /**
     * `state`: `none`, `waiting`, `accepted` or `ended`; `why` it ended:
     * `expired`, `replaced` or `cancelled`. `account_off`: it is waiting, but
     * for somebody whose account is switched off. Times are UTC.
     *
     * @return array{state: string, why: ?string, email: ?string, until: ?string, accepted_at: ?string, has_owner: bool, account_off: bool}
     */
    private function state(int $tenantId): array
    {
        $last = $this->invitations->lastFirstOwnerInvitation($tenantId);
        $owned = $this->ownership->owners()->hasOwners($tenantId);
        [$state, $why] = match ($last['status'] ?? null) {
            null => ['none', null],
            InvitationService::STATUS_PENDING => $owned ? ['ended', 'replaced'] : ['waiting', null],
            InvitationService::STATUS_ACCEPTED => ['accepted', null],
            'expired' => ['ended', 'expired'],
            InvitationService::STATUS_SUPERSEDED => ['ended', 'replaced'],
            default => ['ended', 'cancelled'],
        };

        return [
            'state' => $state,
            'why' => $why,
            'email' => $last['email'] ?? null,
            'until' => $last !== null && $state === 'waiting' ? substr($last['expires_at'], 0, 19) : null,
            'accepted_at' => $last !== null && $state === 'accepted' ? substr((string) $last['accepted_at'], 0, 19) : null,
            'has_owner' => $owned,
            'account_off' => $last !== null && $state === 'waiting' && $last['account_off'],
        ];
    }

    /** By number or by slug; never the System workspace. */
    private function workspace(string $which): ?int
    {
        // The tenants table is the tenant registry itself, not a tenant-scoped resource
        $stmt = $this->db->prepare('SELECT id FROM tenants WHERE ' . (ctype_digit($which) ? 'id' : 'slug') . ' = ? AND id <> 0');
        $stmt->execute([$which]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /** @param array{state: string, why: ?string, email: ?string, until: ?string, accepted_at: ?string, has_owner: bool, account_off: bool} $state */
    private function say(bool $json, array $state, ?string $first): int
    {
        if ($json) {
            echo json_encode(['ok' => true] + $state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";

            return 0;
        }
        echo ($first !== null ? $first . "\n" : '') . match ($state['state']) {
            'none' => $state['has_owner'] ? "Nobody was invited this way. The workspace has an owner.\n" : "Nobody was invited yet.\n",
            'waiting' => "Waiting: {$state['email']} can accept until {$state['until']} UTC.\n"
                . ($state['account_off'] ? "But the account with this address is switched off, so accepting is refused. A platform administrator switches it on in Users (Reactivate); the same link then works.\n" : ''),
            'accepted' => "Accepted on {$state['accepted_at']} UTC by {$state['email']}.\n",
            default => 'Ended: ' . match ($state['why']) {
                'expired' => 'it was not accepted in time.',
                'replaced' => 'something newer took its place.',
                default => 'it was cancelled or could not be sent.',
            } . ($state['has_owner'] ? " The workspace has an owner.\n" : " The workspace has no owner yet: invite them again.\n"),
        };

        return 0;
    }

    private function fail(bool $json, string $code, string $words): int
    {
        echo $json ? json_encode(['ok' => false, 'error' => $code, 'message' => $words], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n" : $words . "\n";

        return 1;
    }

    /**
     * @param list<string> $argv
     * @return array{list<string>, bool}
     */
    private static function split(array $argv): array
    {
        return [array_values(array_filter($argv, static fn (string $a): bool => $a !== '--json')), in_array('--json', $argv, true)];
    }
}
