<?php

declare(strict_types=1);

namespace Whity\Core\Signup;

use Whity\Core\Identity\IdentityProviderRepository;
use Whity\Core\Identity\SignInServices;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;

/**
 * The sign-in providers a visitor may join a workspace with (WHIT-917): the
 * operator's enabled, global-trust providers (tenant 0), and none at all when
 * the operator has switched single sign-on off. Display fields only.
 *
 * A workspace's own (tenant-trust) provider is not offered: it signs in that
 * workspace's existing members and never creates a membership.
 */
final class JoinProviders
{
    private const SYSTEM_TENANT_ID = 0;

    public function __construct(
        private readonly IdentityProviderRepository $idps,
        private readonly SettingsService $settings,
    ) {
    }

    /** @return list<array{provider_key: string, display_name: string, display_names: object, icon_url: ?string}> */
    public function list(): array
    {
        try {
            $global = $this->settings->getGlobal();
            if (($global[SettingsRegistry::SSO_ENABLED] ?? 'true') !== 'true') {
                return [];
            }

            $out = [];
            foreach (SignInServices::inOrder($this->idps->listForTenant(self::SYSTEM_TENANT_ID), $this->settings) as $row) {
                if (($row['enabled'] ?? false) === true) {
                    $out[] = [
                        'provider_key' => (string) $row['provider_key'],
                        'display_name' => (string) $row['display_name'],
                        // WHIT-1595: the provider's own brand.
                        'display_names' => (object) ($row['display_names'] ?? []),
                        'icon_url' => is_string($row['icon_url'] ?? null) ? $row['icon_url'] : null,
                    ];
                }
            }

            return $out;
        } catch (\Throwable $e) {
            error_log('[customer-signup] provider list failed: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * The operator's line and link under these buttons (WHIT-2344), each null when there is none.
     *
     * @return array{sign_in_note: array<string, string>|null, sign_in_link: array{url: string, text: array<string, string>}|null}
     */
    public function beside(): array
    {
        try {
            return ['sign_in_note' => SignInServices::note($this->settings), 'sign_in_link' => SignInServices::link($this->settings)];
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[customer-signup] sign-in line failed', $e);

            return ['sign_in_note' => null, 'sign_in_link' => null];
        }
    }
}
