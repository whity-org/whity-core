<?php

declare(strict_types=1);

namespace Whity\Core\Signup;

use PDO;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\TenantSettingsRepository;

/**
 * A workspace's customer sign-up settings (WHIT-915).
 *
 * Kept as the `signup.*` keys of the settings registry in `tenant_settings`
 * (WHIT-1035; until then the `workspace_signup_settings` table). A workspace
 * that never saved them is Off. Every statement binds tenant_id.
 */
final class WorkspaceSignupSettings
{
    public const MODE_OFF = 'off';
    public const MODE_APPROVAL = 'approval';
    public const MODE_OPEN = 'open';

    public const MODES = [self::MODE_OFF, self::MODE_APPROVAL, self::MODE_OPEN];

    /** How many allowed domains a workspace may list. */
    public const MAX_DOMAINS = 50;

    /** The registry keys this class reads and writes. */
    private const KEYS = [
        SettingsRegistry::SIGNUP_MODE,
        SettingsRegistry::SIGNUP_ROLE_ID,
        SettingsRegistry::SIGNUP_ALLOWED_DOMAINS,
        SettingsRegistry::SIGNUP_UNLISTED_DOMAINS,
        SettingsRegistry::SIGNUP_CUSTOMER_INVITES,
        SettingsRegistry::SIGNUP_INVITES_PER_CUSTOMER,
        SettingsRegistry::SIGNUP_ROUTE_TEMPLATE_ID,
    ];

    private readonly TenantSettingsRepository $store;

    public function __construct(private readonly PDO $db)
    {
        $this->store = new TenantSettingsRepository($db);
    }

    /**
     * `customer_invites` (#1872): whether this workspace's customers may invite
     * colleagues into their own role. Off unless an admin turned it on.
     *
     * Stored as the `signup.*` keys of the settings registry (WHIT-1035); a
     * workspace that never saved them reads the registry defaults: Off, no
     * role, every domain, no customer invites.
     *
     * `allowed_domains` is the public list. `unlisted_domains` (WHIT-1611) may
     * sign up too, but only this workspace's admins may see them: check an
     * address against {@see self::acceptedDomains()}, show `allowed_domains`.
     *
     * @return array{mode: string, role_id: int|null, allowed_domains: list<string>, unlisted_domains: list<string>, customer_invites: bool, invites_per_customer: int, route_template_id: int|null, updated_at: string|null}
     */
    public function get(int $tenantId): array
    {
        $stored = array_intersect_key($this->store->allForTenant($tenantId), array_flip(self::KEYS));
        $value = static fn (string $key): string => $stored[$key] ?? SettingsRegistry::defaultFor($key);

        $mode = $value(SettingsRegistry::SIGNUP_MODE);
        $roleId = (int) $value(SettingsRegistry::SIGNUP_ROLE_ID);
        $domains = static function (string $key) use ($value): array {
            $list = json_decode($value($key), true);

            return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
        };

        return [
            'mode' => in_array($mode, self::MODES, true) ? $mode : self::MODE_OFF,
            // A deleted role reads as "not chosen", as the old table's
            // ON DELETE SET NULL did, so sign-ups are refused until an admin
            // chooses again.
            'role_id' => $roleId > 0 && $this->roleExists($tenantId, $roleId) ? $roleId : null,
            'allowed_domains' => $domains(SettingsRegistry::SIGNUP_ALLOWED_DOMAINS),
            'unlisted_domains' => $domains(SettingsRegistry::SIGNUP_UNLISTED_DOMAINS),
            'customer_invites' => $value(SettingsRegistry::SIGNUP_CUSTOMER_INVITES) === 'true',
            'invites_per_customer' => max(0, (int) $value(SettingsRegistry::SIGNUP_INVITES_PER_CUSTOMER)),
            // Merge map A4: the route a join request travels on; null is the
            // default one-step route.
            'route_template_id' => (int) $value(SettingsRegistry::SIGNUP_ROUTE_TEMPLATE_ID) > 0 ? (int) $value(SettingsRegistry::SIGNUP_ROUTE_TEMPLATE_ID) : null,
            'updated_at' => $stored === [] ? null : $this->store->lastUpdatedAt($tenantId, self::KEYS),
        ];
    }

    /**
     * Saves all the values at once, so a reader never sees a new mode with an
     * old role.
     *
     * @param list<string> $allowedDomains Already normalised by {@see self::normaliseDomains()}.
     * @param int|null     $actorId        Recorded by the caller's audit entry; kept for callers.
     * @param bool|null    $customerInvites Null keeps what is saved (off for a new workspace).
     * @param int|null     $invitesPerCustomer How many people one customer may invite, 0 for no limit; null keeps what is saved.
     * @param list<string>|null $unlistedDomains Accepted but never shown (WHIT-1611), already normalised; null keeps what is saved.
     */
    public function save(int $tenantId, string $mode, ?int $roleId, array $allowedDomains, ?int $actorId, ?bool $customerInvites = null, ?int $invitesPerCustomer = null, ?array $unlistedDomains = null): void
    {
        $saved = $this->get($tenantId);
        $customerInvites ??= $saved['customer_invites'];
        $invitesPerCustomer ??= $saved['invites_per_customer'];
        $unlistedDomains ??= $saved['unlisted_domains'];
        $values = [
            SettingsRegistry::SIGNUP_MODE => $mode,
            SettingsRegistry::SIGNUP_ROLE_ID => (string) ($roleId ?? 0),
            SettingsRegistry::SIGNUP_ALLOWED_DOMAINS => (string) json_encode($allowedDomains),
            SettingsRegistry::SIGNUP_UNLISTED_DOMAINS => (string) json_encode($unlistedDomains),
            SettingsRegistry::SIGNUP_CUSTOMER_INVITES => $customerInvites ? 'true' : 'false',
            SettingsRegistry::SIGNUP_INVITES_PER_CUSTOMER => (string) $invitesPerCustomer,
        ];
        foreach ($values as $key => $text) {
            $problem = SettingsRegistry::validate($key, $text);
            if ($problem !== null) {
                throw new \InvalidArgumentException($problem);
            }
        }

        $own = !$this->db->inTransaction();
        if ($own) {
            $this->db->beginTransaction();
        }
        try {
            foreach ($values as $key => $text) {
                $this->store->set($tenantId, $key, $text);
            }
            if ($own) {
                $this->db->commit();
            }
        } catch (\Throwable $e) {
            if ($own && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /** Merge map A4: the route template join requests travel on, or null for the default. */
    public function saveRouteTemplate(int $tenantId, ?int $templateId): void
    {
        $this->store->set($tenantId, SettingsRegistry::SIGNUP_ROUTE_TEMPLATE_ID, (string) ($templateId ?? 0));
    }

    /** The role still exists and this workspace can use it: its own, or one shared by every workspace. */
    private function roleExists(int $tenantId, int $roleId): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM roles WHERE id = :id AND (tenant_id = :tenant_id OR tenant_id IS NULL)');
        $stmt->execute([':id' => $roleId, ':tenant_id' => $tenantId]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Lowercase, strip a leading "@", drop duplicates. Null when any entry is
     * not a plain domain name, so the caller can refuse the whole save.
     *
     * The rule is the email-domain policy's: letters, digits and hyphens in
     * dot-separated labels, at least one dot, no IP addresses or wildcards.
     *
     * @param mixed $input
     * @return list<string>|null
     */
    public static function normaliseDomains(mixed $input): ?array
    {
        if ($input === null) {
            return [];
        }
        if (!is_array($input)) {
            return null;
        }

        $out = [];
        foreach ($input as $entry) {
            if (!is_string($entry)) {
                return null;
            }
            $domain = strtolower(trim($entry));
            $domain = ltrim($domain, '@');
            if ($domain === '') {
                continue;
            }
            if (!self::isDomain($domain)) {
                return null;
            }
            $out[$domain] = true;
        }

        if (count($out) > self::MAX_DOMAINS) {
            return null;
        }

        return array_keys($out);
    }

    /**
     * The first entry {@see self::normaliseDomains()} refuses as a domain, so
     * the admin can be told which line to fix. Null when every entry is a
     * domain and the refusal was the count or the shape instead.
     */
    public static function firstInvalidDomain(mixed $input): ?string
    {
        if (!is_array($input)) {
            return null;
        }

        foreach ($input as $entry) {
            if (!is_string($entry)) {
                return '';
            }
            $domain = ltrim(strtolower(trim($entry)), '@');
            if ($domain !== '' && !self::isDomain($domain)) {
                return trim($entry);
            }
        }

        return null;
    }

    /**
     * The workspace's slug when its join page takes sign-ups, else null. A
     * workspace with no role chosen refuses every sign-up, so its link would
     * not work (WHIT-1616).
     */
    public function openJoinSlug(int $tenantId): ?string
    {
        $settings = $this->get($tenantId);
        if ($settings['mode'] === self::MODE_OFF || $settings['role_id'] === null) {
            return null;
        }
        $stmt = $this->db->prepare('SELECT slug FROM tenants WHERE id = :tenant_id');
        $stmt->execute([':tenant_id' => $tenantId]);
        $slug = $stmt->fetchColumn();

        return is_string($slug) && trim($slug) !== '' ? trim($slug) : null;
    }

    /**
     * Every domain that may sign up: the public list and the unlisted ones
     * (WHIT-1611). Empty means any address, which is what an empty public list
     * says, so unlisted domains mean nothing then. For checking an address
     * only; never send this list to the public.
     *
     * @param array{allowed_domains: list<string>, unlisted_domains: list<string>, ...} $settings From {@see self::get()}.
     * @return list<string>
     */
    public static function acceptedDomains(array $settings): array
    {
        return $settings['allowed_domains'] === []
            ? []
            : array_values(array_unique([...$settings['allowed_domains'], ...$settings['unlisted_domains']]));
    }

    /**
     * Whether an address may sign up under a domain list, normally the one
     * {@see self::acceptedDomains()} gives. An empty list allows every address.
     *
     * @param list<string> $allowedDomains
     */
    public static function emailAllowed(string $email, array $allowedDomains): bool
    {
        if ($allowedDomains === []) {
            return true;
        }

        $at = strrpos($email, '@');
        if ($at === false) {
            return false;
        }

        return in_array(strtolower(substr($email, $at + 1)), $allowedDomains, true);
    }

    private static function isDomain(string $domain): bool
    {
        if (strlen($domain) > 253 || !str_contains($domain, '.')) {
            return false;
        }

        return preg_match('/^(?!-)[a-z0-9-]{1,63}(?<!-)(\.(?!-)[a-z0-9-]{1,63}(?<!-))+$/', $domain) === 1
            && preg_match('/^[0-9.]+$/', $domain) !== 1;
    }
}
