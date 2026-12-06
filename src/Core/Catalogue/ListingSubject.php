<?php

declare(strict_types=1);

namespace Whity\Core\Catalogue;

use Whity\Core\Inventory\InventoryDb;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\States\StateActor;
use Whity\Core\States\StateSubject;
use Whity\Sdk\Catalogue\Listing;
use Whity\Sdk\Hooks\Events;
use Whity\Sdk\States\Machine;
use Whity\Sdk\States\State;
use Whity\Sdk\States\Step;

/**
 * The states of a listing (WHIT-1520, register MK.9, MK.10), the first subject
 * of {@see \Whity\Core\States\StateMachines}:
 *
 *     draft → live ⇄ sold out
 *               ⇅        ↓
 *             hidden ←───┘
 *
 * Sold out is still on the menu, saying so; hidden is not. Sold out and back
 * are automatic too, for a job that watches stock. TENANT-OWNED.
 */
final class ListingSubject implements StateSubject
{
    public const SUBJECT = 'listing';

    public function __construct(private readonly InventoryDb $db)
    {
    }

    /** Its event name gives {@see Events::CATALOGUE_LISTING_TRANSITIONING} and {@see Events::CATALOGUE_LISTING_TRANSITIONED}. */
    public function machine(): Machine
    {
        $step = static fn (string $from, string $to, string $en, string $ar, bool $automatic = false): Step => new Step($from, $to, ['en' => $en, 'ar' => $ar], CorePermissions::CATALOGUE_WRITE, automatic: $automatic);

        return new Machine(self::SUBJECT, 'catalogue.listing', [
            new State(Listing::DRAFT, ['en' => 'Draft', 'ar' => 'مسودة']),
            new State(Listing::LIVE, ['en' => 'On sale', 'ar' => 'معروض للبيع']),
            new State(Listing::SOLD_OUT, ['en' => 'Sold out', 'ar' => 'نفدت الكمية']),
            new State(Listing::HIDDEN, ['en' => 'Hidden', 'ar' => 'مخفي']),
        ], [
            $step(Listing::DRAFT, Listing::LIVE, 'Put on sale', 'اعرضه للبيع'),
            $step(Listing::LIVE, Listing::SOLD_OUT, 'Mark as sold out', 'ضع علامة نفدت الكمية', true),
            $step(Listing::LIVE, Listing::HIDDEN, 'Hide', 'إخفاء'),
            $step(Listing::SOLD_OUT, Listing::LIVE, 'Back on sale', 'أعده للبيع', true),
            $step(Listing::SOLD_OUT, Listing::HIDDEN, 'Hide', 'إخفاء'),
            $step(Listing::HIDDEN, Listing::LIVE, 'Put on sale', 'اعرضه للبيع'),
        ]);
    }

    public function state(int $tenantId, int $id, bool $lock = false): ?string
    {
        $row = $this->db->one(
            'SELECT status FROM cat_listings WHERE tenant_id = :tenant_id AND id = :id AND archived_at IS NULL' . ($lock && $this->db->isPostgres() ? ' FOR UPDATE' : ''),
            [':tenant_id' => $tenantId, ':id' => $id]
        );

        return $row === null ? null : (string) $row['status'];
    }

    public function guard(int $tenantId, int $id, string $from, string $to, StateActor $actor): ?string
    {
        if ($to !== Listing::LIVE) {
            return null;
        }
        $gone = $this->db->one(
            'SELECT l.id FROM cat_listings l
               JOIN inv_items i ON i.tenant_id = l.tenant_id AND i.id = l.item_id
              WHERE l.tenant_id = :tenant_id AND l.id = :id
                AND (i.archived_at IS NOT NULL OR NOT EXISTS (
                    SELECT 1 FROM inv_variants v WHERE v.tenant_id = l.tenant_id AND v.item_id = l.item_id AND v.archived_at IS NULL
                       AND (l.variant_id IS NULL OR v.id = l.variant_id)))',
            [':tenant_id' => $tenantId, ':id' => $id]
        ) !== null;

        return $gone ? 'Its item is archived in Inventory. Bring it back there first.' : null;
    }

    public function write(int $tenantId, int $id, string $from, string $to, StateActor $actor): void
    {
        $this->db->run(
            'UPDATE cat_listings SET status = :to, updated_at = CURRENT_TIMESTAMP' . ($to === Listing::LIVE ? ', published_at = COALESCE(published_at, CURRENT_TIMESTAMP)' : '') . '
              WHERE tenant_id = :tenant_id AND id = :id',
            [':to' => $to, ':tenant_id' => $tenantId, ':id' => $id]
        );
    }

    public function facts(int $tenantId, int $id): array
    {
        $row = $this->db->one('SELECT item_id, platform_id FROM cat_listings WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $id]);

        return ['item_id' => InventoryDb::int($row['item_id'] ?? null), 'platform_id' => InventoryDb::int($row['platform_id'] ?? null)];
    }
}
