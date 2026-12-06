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

    /** @return array{workspace: bool, join_slug: string|null} */
    public function forSignInPage(): array
    {
        $global = $this->settings->getGlobal();
        $workspace = ($global[SettingsRegistry::SELF_REGISTRATION_ENABLED] ?? 'false') === 'true';

        return ['workspace' => $workspace, 'join_slug' => $workspace ? null : $this->onlyOpenJoinSlug()];
    }

    private function onlyOpenJoinSlug(): ?string
    {
        // @tenant-guard-ignore: public, install-wide question ("which workspaces take customer sign-ups?"); reads only the sign-up mode key and the public slug
        $stmt = $this->db->prepare(
            "SELECT t.id, t.slug FROM tenant_settings s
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

        $tenantId = (int) $rows[0]['id'];
        $slug = is_string($rows[0]['slug'] ?? null) ? trim($rows[0]['slug']) : '';
        // Sign-up is refused while no role is chosen, so the link would not work.
        if ($slug === '' || (new WorkspaceSignupSettings($this->db))->get($tenantId)['role_id'] === null) {
            return null;
        }

        return $slug;
    }
}
