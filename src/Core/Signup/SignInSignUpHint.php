<?php

declare(strict_types=1);

namespace Whity\Core\Signup;

use PDO;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;

/**
 * What the sign-in page offers somebody who has no account yet.
 *
 * The page used to say "New here? Create a workspace" on every install, while
 * the server refuses POST /api/register unless the operator opened workspace
 * sign-up (`auth.self_registration_enabled`, closed by default). A self-hosted
 * install for one organisation then pointed every newcomer at a page that
 * cannot work.
 *
 * - `workspace`: workspace sign-up is open, so "Create a workspace" works.
 * - `join_slug`: the install has exactly one workspace whose customer sign-up
 *   is on (WHIT-915), so a newcomer is sent to that workspace's join link
 *   instead. With two or more, picking one for them would be a guess, so none.
 *
 * Public and read on every sign-in page load, so it says nothing more than the
 * join page itself already does: a slug that is public by design.
 */
final class SignInSignUpHint
{
    public function __construct(
        private readonly PDO $db,
        private readonly SettingsService $settings,
    ) {
    }

    /**
     * `domains` is the sign-in page's workspace's public `allowed_domains`
     * (never the unlisted ones, WHIT-1611), so the page can say which address
     * to use, as the join and form pages already do (WHIT-1686).
     *
     * `email_code`: a newcomer's emailed code from this page creates their
     * account in that workspace (WHIT-1687), so the page can say so instead
     * of sending them to a password sign-up.
     *
     * @param int|null $hostTenantId The workspace the request's host belongs to, if any.
     * @return array{workspace: bool, join_slug: string|null, domains: list<string>, email_code: bool}
     */
    public function forSignInPage(?int $hostTenantId = null): array
    {
        $workspace = $this->workspaceSignUpOpen();
        $tenantId = $this->signInWorkspace($hostTenantId);
        $signups = new WorkspaceSignupSettings($this->db);
        $domains = [];
        $open = false;
        if ($tenantId !== null) {
            $settings = $signups->get($tenantId);
            $open = $settings['mode'] !== WorkspaceSignupSettings::MODE_OFF && $settings['role_id'] !== null;
            if ($open) {
                $domains = $settings['allowed_domains'];
            }
        }

        return [
            'workspace' => $workspace,
            'join_slug' => $workspace || $tenantId === null ? null : $signups->openJoinSlug($tenantId),
            'domains' => $domains,
            'email_code' => $open && \Whity\Auth\EmailSignInCodes::allowed($this->settings),
        ];
    }

    /**
     * The one workspace a sign-in page stands for: the one its host belongs
     * to, else, while workspace sign-up is closed, the only workspace taking
     * sign-ups. Null when that would be a guess.
     */
    public function signInWorkspace(?int $hostTenantId): ?int
    {
        if ($hostTenantId !== null && $hostTenantId > 0) {
            return $hostTenantId;
        }

        return $this->workspaceSignUpOpen() ? null : $this->onlyOpenWorkspace();
    }

    private function workspaceSignUpOpen(): bool
    {
        return ($this->settings->getGlobal()[SettingsRegistry::SELF_REGISTRATION_ENABLED] ?? 'false') === 'true';
    }

    private function onlyOpenWorkspace(): ?int
    {
        // @tenant-guard-ignore: public, install-wide question ("which workspaces take customer sign-ups?"); reads only the sign-up mode key and the public slug
        $stmt = $this->db->prepare(
            "SELECT t.id FROM tenant_settings s
               JOIN tenants t ON t.id = s.tenant_id
              WHERE s.setting_key = :key AND s.value <> :off AND t.id > 0
              ORDER BY t.id ASC
              LIMIT 2"
        );
        $stmt->execute([':key' => SettingsRegistry::SIGNUP_MODE, ':off' => WorkspaceSignupSettings::MODE_OFF]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) !== 1) {
            return null;
        }

        return (int) $rows[0]['id'];
    }
}
