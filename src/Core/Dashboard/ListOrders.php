<?php

declare(strict_types=1);

namespace Whity\Core\Dashboard;

use PDO;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;

/**
 * Whether a person's list of work starts with the newest or the oldest
 * (WHIT-2151): the Inbox's To do, and a form's responses.
 *
 * What the person chose wins, per list and per workspace. Until they choose, the
 * workspace's `lists.start_order` decides, which is the newest unless an
 * administrator changed it (M.43).
 *
 * The choice is kept with the rest of how the person arranged this workspace, in
 * `dashboard_layout`, under a key no app can have: an app's keys start with its
 * own name, and `core` is no app's. `size` holds the order.
 */
final class ListOrders
{
    public const NEWEST = 'newest';
    public const OLDEST = 'oldest';
    public const ORDERS = [self::NEWEST, self::OLDEST];

    public const INBOX = 'inbox';
    public const RESPONSES = 'responses';

    /** What a request says to get the person's own order rather than name one. */
    public const CHOSEN = 'chosen';

    private const KEY = 'core:order.';

    public function __construct(
        private readonly PDO $db,
        private readonly SettingsService $settings,
    ) {
    }

    /** The order this person's list has now. */
    public function of(int $tenantId, int $profileId, string $list): string
    {
        return $this->chosen($tenantId, $profileId, $list) ?? $this->start($tenantId);
    }

    /** What the person chose, null while they haven't. */
    public function chosen(int $tenantId, int $profileId, string $list): ?string
    {
        $stmt = $this->db->prepare(
            'SELECT size FROM dashboard_layout
              WHERE tenant_id = :tenant_id AND profile_id = :profile_id AND item_key = :item_key'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':profile_id' => $profileId, ':item_key' => self::KEY . $list]);
        $order = $stmt->fetchColumn();
        $stmt->closeCursor();

        return in_array($order, self::ORDERS, true) ? $order : null;
    }

    public function choose(int $tenantId, int $profileId, string $list, string $order): void
    {
        $this->db->prepare(
            'INSERT INTO dashboard_layout (tenant_id, profile_id, item_key, size)
             VALUES (:tenant_id, :profile_id, :item_key, :size)
             ON CONFLICT (tenant_id, profile_id, item_key) DO UPDATE SET size = excluded.size'
        )->execute([':tenant_id' => $tenantId, ':profile_id' => $profileId, ':item_key' => self::KEY . $list, ':size' => $order]);
    }

    private function start(int $tenantId): string
    {
        $value = $this->settings->effective($tenantId)[SettingsRegistry::LISTS_START_ORDER] ?? null;

        return $value === self::OLDEST ? self::OLDEST : self::NEWEST;
    }
}
