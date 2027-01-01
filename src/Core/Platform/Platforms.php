<?php

declare(strict_types=1);

namespace Whity\Core\Platform;

use Whity\Core\Inventory\InventoryDb;
use Whity\Core\i18n\LocalizedText;

/**
 * Platforms themselves: a workspace starts one, opens it and pauses it
 * (WHIT-1519, design section 45 §4.1, register MK.2).
 *
 * A workspace owns at most one, and starting one changes nothing else about it:
 * it is not tenant 0 and gets no reach into any vendor beyond the platform's own
 * tables. A platform has no handle of its own. It is found at its owner's
 * `@handle`, so a renamed workspace keeps its links and nobody can take a
 * handle by starting a platform under it.
 *
 * @phpstan-type Platform array{id: int, handle: string, name: array<string, string>, status: string, join_mode: string, currency: string, about: array<string, string>, signup_form_id: ?int, created_at: string}
 * @phpstan-type LivePlatform array{id: int, owner_tenant_id: int, handle: string, name: array<string, string>, about: array<string, string>, join_mode: string, signup_form_id: ?int}
 */
final class Platforms
{
    public const DRAFT = 'draft';
    public const LIVE = 'live';
    public const PAUSED = 'paused';

    public const JOIN_MODES = ['closed', 'approval', 'open'];

    private const ABOUT_MAX = 2000;

    /**
     * @param \Closure(int): string    $defaultCurrency the workspace's `billing.default_currency`
     * @param \Closure(int, int): bool $formIsOpen      whether this form of this workspace is published
     */
    public function __construct(
        private readonly InventoryDb $db,
        private readonly \Closure $defaultCurrency,
        private readonly \Closure $formIsOpen,
    ) {
    }

    /** The platform this workspace owns, which everything that reads across vendors asks for. */
    public function owned(int $tenantId): ?OwnedPlatform
    {
        return OwnedPlatform::of($this->db, $tenantId);
    }

    /** @return Platform|null */
    public function get(int $ownerTenantId): ?array
    {
        $row = $this->row($ownerTenantId);
        if ($row === null) {
            return null;
        }
        $settings = PlatformInput::json($row['settings']);

        return [
            'id' => (int) $row['id'],
            'handle' => (string) $row['handle'],
            'name' => LocalizedText::decode($row['name']),
            'status' => (string) $row['status'],
            'join_mode' => (string) $row['join_mode'],
            'currency' => (string) $row['currency'],
            'about' => self::about($settings),
            'signup_form_id' => is_int($settings['signup_form_id'] ?? null) ? $settings['signup_form_id'] : null,
            'created_at' => (string) $row['created_at'],
        ];
    }

    /**
     * @param array<string, mixed> $data `name` (text or {en, ar}), `currency`, `join_mode`, `about`, `signup_form_id`
     * @return Platform
     */
    public function create(int $tenantId, array $data, ?int $actor): array
    {
        if ($tenantId <= 0) {
            throw new PlatformRejectedException('A platform belongs to a workspace, not to the installation.', 409);
        }
        if ($this->owned($tenantId) !== null) {
            throw PlatformRejectedException::conflict('exists', 'This workspace already has a platform.');
        }
        $name = self::name($data['name'] ?? null);
        $currency = self::currency($data['currency'] ?? ($this->defaultCurrency)($tenantId));
        $mode = self::joinMode($data['join_mode'] ?? 'approval');
        $settings = $this->settings($tenantId, $data, []);
        try {
            $this->db->insert(
                'INSERT INTO platforms (owner_tenant_id, name, status, join_mode, currency, settings, created_by_profile_id)
                 VALUES (:tenant_id, :name, :status, :mode, :currency, :settings, :actor)',
                [
                    ':tenant_id' => $tenantId, ':name' => LocalizedText::encode($name), ':status' => self::DRAFT, ':mode' => $mode,
                    ':currency' => $currency, ':settings' => PlatformInput::encode($settings), ':actor' => $actor,
                ]
            );
        } catch (\PDOException $e) {
            throw InventoryDb::isUniqueViolation($e) ? PlatformRejectedException::conflict('exists', 'This workspace already has a platform.') : $e;
        }

        return $this->get($tenantId) ?? throw PlatformRejectedException::notFound('Platform');
    }

    /**
     * @param array<string, mixed> $changes what `create()` takes, and `status`: live or paused
     * @return Platform
     */
    public function update(OwnedPlatform $platform, array $changes): array
    {
        $this->db->transaction(function () use ($platform, $changes): void {
            $row = $this->row($platform->ownerTenantId, true) ?? throw PlatformRejectedException::notFound('Platform');
            $name = LocalizedText::decode($row['name']);
            if (array_key_exists('name', $changes)) {
                $name = self::name($changes['name'], $name);
            }
            $this->db->run(
                'UPDATE platforms SET name = :name, status = :status, join_mode = :mode, currency = :currency, settings = :settings, updated_at = CURRENT_TIMESTAMP
                  WHERE owner_tenant_id = :tenant_id',
                [
                    ':name' => LocalizedText::encode($name),
                    ':status' => array_key_exists('status', $changes) ? self::status($changes['status'], (string) $row['status']) : (string) $row['status'],
                    ':mode' => array_key_exists('join_mode', $changes) ? self::joinMode($changes['join_mode']) : (string) $row['join_mode'],
                    ':currency' => array_key_exists('currency', $changes) ? $this->newCurrency($platform, $changes['currency'], (string) $row['currency']) : (string) $row['currency'],
                    ':settings' => PlatformInput::encode($this->settings($platform->ownerTenantId, $changes, PlatformInput::json($row['settings']))),
                    ':tenant_id' => $platform->ownerTenantId,
                ]
            );
        });

        return $this->get($platform->ownerTenantId) ?? throw PlatformRejectedException::notFound('Platform');
    }

    /**
     * Vendors get emails that start with it, so it is never a link.
     *
     * @param array<string, string> $existing
     * @return array<string, string>
     */
    private static function name(mixed $raw, array $existing = []): array
    {
        $name = PlatformInput::name($raw, 'name', $existing);

        return preg_match('~://|www\.~i', implode(' ', $name)) === 1 ? throw PlatformRejectedException::field('name', 'A name has no web address in it', code: 'name_link') : $name;
    }

    /**
     * A platform as anyone may see it, for the workspace its handle named; null
     * unless it is live.
     *
     * @return LivePlatform|null
     */
    public function live(int $ownerTenantId): ?array
    {
        $p = $this->get($ownerTenantId);

        return $p === null || $p['status'] !== self::LIVE ? null : [
            'id' => $p['id'], 'owner_tenant_id' => $ownerTenantId, 'handle' => $p['handle'], 'name' => $p['name'],
            'about' => $p['about'], 'join_mode' => $p['join_mode'], 'signup_form_id' => $p['signup_form_id'],
        ];
    }

    // ---- helpers ----

    /** @return array<string, mixed>|null */
    private function row(int $ownerTenantId, bool $lock = false): ?array
    {
        return $this->db->one(
            'SELECT p.*, t.slug AS handle FROM platforms p JOIN tenants t ON t.id = p.owner_tenant_id WHERE p.owner_tenant_id = :tenant_id'
            . ($lock && $this->db->isPostgres() ? ' FOR UPDATE OF p' : ''),
            [':tenant_id' => $ownerTenantId]
        );
    }

    /**
     * @param array<string, mixed> $changes
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    private function settings(int $tenantId, array $changes, array $settings): array
    {
        if (array_key_exists('about', $changes)) {
            $about = $changes['about'];
            $words = implode('', array_map(static fn (mixed $v): string => is_string($v) ? trim($v) : '', is_array($about) ? $about : [$about]));
            $settings['about'] = $words === '' ? [] : PlatformInput::name($about, 'about', self::about($settings), self::ABOUT_MAX);
        }
        if (array_key_exists('signup_form_id', $changes)) {
            $form = $changes['signup_form_id'];
            if ($form !== null && (!is_int($form) || !($this->formIsOpen)($tenantId, $form))) {
                throw PlatformRejectedException::field('signup_form_id', 'Choose one of this workspace\'s published forms', code: 'form_gone');
            }
            $settings['signup_form_id'] = $form;
        }

        return $settings;
    }

    /**
     * @param array<string, mixed> $settings
     * @return array<string, string>
     */
    private static function about(array $settings): array
    {
        return is_array($settings['about'] ?? null) ? array_filter($settings['about'], 'is_string') : [];
    }

    private static function status(mixed $wanted, string $now): string
    {
        if ($wanted !== $now && $wanted !== self::LIVE && ($wanted !== self::PAUSED || $now !== self::LIVE)) {
            throw PlatformRejectedException::field('status', 'A platform opens first, and can be paused and opened again after that');
        }

        return (string) $wanted;
    }

    private static function joinMode(mixed $value): string
    {
        if (!is_string($value) || !in_array($value, self::JOIN_MODES, true)) {
            throw PlatformRejectedException::field('join_mode', 'join_mode is closed, approval or open');
        }

        return $value;
    }

    private function newCurrency(OwnedPlatform $platform, mixed $value, string $now): string
    {
        $currency = self::currency($value);
        if ($currency !== $now && $this->db->one('SELECT id FROM platform_plans WHERE platform_id = :platform_id LIMIT 1', [':platform_id' => $platform->id]) !== null) {
            throw PlatformRejectedException::field('currency', 'The currency can\'t change once the platform has plans: their prices are in it.', 409, 'currency_fixed');
        }

        return $currency;
    }

    private static function currency(mixed $value): string
    {
        if (!is_string($value) || preg_match('/^[A-Z]{3}$/', $value) !== 1) {
            throw PlatformRejectedException::field('currency', 'currency is a three-letter code such as USD or JOD', code: 'currency_wrong');
        }

        return $value;
    }
}
