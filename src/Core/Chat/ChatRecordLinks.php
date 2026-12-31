<?php

declare(strict_types=1);

namespace Whity\Core\Chat;

use PDO;
use Whity\Core\Accounting\BranchedInvoices;
use Whity\Core\Crm\DealViewer;
use Whity\Core\Inventory\BranchedPlaces;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Settings\SettingsRegistry;

/**
 * Links to Whity's own records in team chat (design section 47 §6, WHIT-1502).
 * The message keeps the address alone; the card beside it is read each time,
 * for the person reading: the record as it is now when its own screen would
 * show it to them, and otherwise only what kind of thing it is. A record that
 * is gone and one they may not see answer the same.
 */
final class ChatRecordLinks
{
    /** Where each record's page is, by the part before its id. */
    private const PAGES = [
        '/admin/document-library/' => 'document',
        '/calendar/meetings/' => 'meeting',
        '/contacts/' => 'contact',
        '/sales/deals/' => 'deal',
        '/sales/leads/' => 'lead',
        '/sales/quotes/' => 'quote',
        '/sales/proposals/' => 'proposal',
        '/money/invoices/' => 'invoice',
        '/money/bills/' => 'bill',
        '/inventory/items/' => 'item',
        '/inventory/purchase-orders/' => 'purchase_order',
    ];

    public const KINDS = ['document', 'meeting', 'contact', 'deal', 'lead', 'quote', 'proposal', 'invoice', 'bill', 'item', 'purchase_order'];

    private const PERMISSIONS = [
        'contact' => CorePermissions::CONTACTS_READ,
        'deal' => CorePermissions::DEALS_READ,
        'lead' => CorePermissions::LEADS_READ,
        'quote' => CorePermissions::QUOTES_READ,
        'proposal' => CorePermissions::PROPOSALS_READ,
        'invoice' => CorePermissions::INVOICES_READ,
        'bill' => CorePermissions::BILLS_READ,
        'item' => CorePermissions::INVENTORY_READ,
        'purchase_order' => CorePermissions::PURCHASES_READ,
    ];

    /** @param string $base this Whity's own address; empty when nobody has set it, and then no link is one of its records */
    public function __construct(private readonly PDO $db, private readonly ChatRecordAccess $access, private readonly string $base, private readonly ?BranchedInvoices $invoices = null, private readonly ?BranchedPlaces $places = null)
    {
    }

    /** Whether the address is on this Whity: never looked at from outside. */
    public function ours(string $url): bool
    {
        return $this->base !== '' && self::place($url) !== null && self::place($url) === self::place($this->base);
    }

    /** @return array{kind: string, id: int, href: string}|null the record an address on this Whity opens */
    public function parse(string $url): ?array
    {
        if (!$this->ours($url)) {
            return null;
        }
        $path = (string) parse_url($url, PHP_URL_PATH);
        foreach (self::PAGES as $page => $kind) {
            if (preg_match('#^' . preg_quote($page, '#') . '([1-9]\d{0,17})/?$#', $path, $m) === 1) {
                return ['kind' => $kind, 'id' => (int) $m[1], 'href' => $page . $m[1]];
            }
        }

        return null;
    }

    /** @return array{kind: string, id: int, href: string}|null the record's own page */
    public static function link(string $kind, int $id): ?array
    {
        $page = array_search($kind, self::PAGES, true);

        return $page === false || $id <= 0 ? null : ['kind' => $kind, 'id' => $id, 'href' => $page . $id];
    }

    /**
     * The card for this person.
     *
     * @param array{kind: string, id: int, href: string} $link
     * @return array<string, mixed>
     */
    public function card(int $tenantId, int $profileId, array $link): array
    {
        $found = $this->find($tenantId, $profileId, $link['kind'], $link['id']);
        $card = ['type' => 'record', 'record' => $link['kind'], 'id' => $link['id'], 'href' => $link['href'], 'seen' => $found !== null];
        if ($found === null) {
            return $card;
        }

        return $card + [
            'title' => (string) ($found['title'] ?? ''),
            'number' => self::filled($found['number'] ?? null),
            'who' => self::filled($found['who'] ?? null),
            'status' => self::filled($found['status'] ?? null),
            'overdue' => ($found['overdue'] ?? '0') === '1' || ($found['overdue'] ?? 0) === 1,
            'amount_minor' => isset($found['amount']) && self::filled($found['currency'] ?? null) !== null ? (int) $found['amount'] : null,
            'currency' => self::filled($found['currency'] ?? null),
            'at' => self::when($link['kind'], $found['at'] ?? null),
        ];
    }

    /** @return array<string, mixed>|null */
    private function find(int $tenantId, int $profileId, string $kind, int $id): ?array
    {
        $allowed = isset(self::PERMISSIONS[$kind])
            ? $this->access->can($tenantId, $profileId, self::PERMISSIONS[$kind])
            : $this->access->canSee($tenantId, $profileId, $kind, $id);
        if (!$allowed) {
            return null;
        }
        $params = [':tid' => $tenantId, ':id' => $id];
        $own = '';
        if ($kind === 'deal' || $kind === 'lead') {
            $viewer = DealViewer::person($profileId, $this->ownDealsOnly($tenantId), $this->access->can($tenantId, $profileId, CorePermissions::DEALS_MANAGE));
            if ($kind === 'deal') {
                [$own, $more] = $viewer->where();
                $params += $more;
            } elseif (!$viewer->seesAll) {
                $own = ' AND l.owner_profile_id = :viewer';
                $params[':viewer'] = $profileId;
            }
        }
        $sql = match ($kind) {
            'document' => "SELECT d.title, d.number, d.template_name AS who, CASE WHEN d.withdrawn_at IS NULL THEN 'issued' ELSE 'withdrawn' END AS status, d.created_at AS at
                  FROM documents d WHERE d.tenant_id = :tid AND d.id = :id",
            'meeting' => "SELECT COALESCE(NULLIF(m.title, ''), b.name || ' ' || m.meeting_number) AS title, m.status, m.scheduled_at AS at
                  FROM meetings m JOIN convening_bodies b ON b.tenant_id = m.tenant_id AND b.id = m.body_id WHERE m.tenant_id = :tid AND m.id = :id",
            'contact' => 'SELECT c.name AS title, c.contact_person AS who FROM contacts c WHERE c.tenant_id = :tid AND c.id = :id',
            'deal' => 'SELECT d.title, d.number, COALESCE(co.name, c.name) AS who, d.status, d.value_minor AS amount, d.currency
                  FROM crm_deals d
                  LEFT JOIN contacts c ON c.tenant_id = d.tenant_id AND c.id = d.contact_id
                  LEFT JOIN contacts co ON co.tenant_id = d.tenant_id AND co.id = d.company_id
                 WHERE d.tenant_id = :tid AND d.id = :id' . $own,
            'lead' => 'SELECT l.name AS title, l.company_name AS who, l.status FROM crm_leads l WHERE l.tenant_id = :tid AND l.id = :id' . $own,
            'quote' => 'SELECT c.name AS title, q.number, q.status, q.total_minor AS amount, q.currency
                  FROM sales_quotes q LEFT JOIN contacts c ON c.tenant_id = q.tenant_id AND c.id = q.contact_id
                 WHERE q.tenant_id = :tid AND q.id = :id',
            'proposal' => 'SELECT p.title, p.number, COALESCE(co.name, c.name) AS who, p.status, p.total_minor AS amount, p.currency
                  FROM prop_proposals p
                  LEFT JOIN contacts c ON c.tenant_id = p.tenant_id AND c.id = p.contact_id
                  LEFT JOIN contacts co ON co.tenant_id = p.tenant_id AND co.id = p.company_id
                 WHERE p.tenant_id = :tid AND p.id = :id',
            'invoice', 'bill' => "SELECT c.name AS title, COALESCE(i.number, i.supplier_number) AS number, i.status, i.total_minor AS amount, i.currency, i.due_date AS at,
                       CASE WHEN i.status IN ('issued', 'partly_paid') AND i.due_date < CURRENT_DATE THEN 1 ELSE 0 END AS overdue
                  FROM acc_invoices i LEFT JOIN contacts c ON c.tenant_id = i.tenant_id AND c.id = i.contact_id
                 WHERE i.tenant_id = :tid AND i.id = :id AND i.kind LIKE " . ($kind === 'bill' ? "'purchase%'" : "'sale%'")
                 . ($this->invoices?->readable($tenantId, $profileId, 'i', $kind === 'bill') ?? ''),
            'item' => 'SELECT i.name AS title FROM inv_items i WHERE i.tenant_id = :tid AND i.id = :id',
            'purchase_order' => "SELECT c.name AS title, o.number, o.status, o.total_minor AS amount, o.currency, o.expected_on AS at
                  FROM inv_orders o LEFT JOIN contacts c ON c.tenant_id = o.tenant_id AND c.id = o.contact_id
                 WHERE o.tenant_id = :tid AND o.id = :id AND o.kind = 'purchase'"
                 . ($this->places?->scope($tenantId, $profileId, CorePermissions::PURCHASES_READ)->sql('o.location_id') ?? ''),
            default => null,
        };
        if ($sql === null) {
            return null;
        }
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    private function ownDealsOnly(int $tenantId): bool
    {
        $stmt = $this->db->prepare('SELECT value FROM tenant_settings WHERE tenant_id = :tid AND setting_key = :key');
        $stmt->execute([':tid' => $tenantId, ':key' => SettingsRegistry::CRM_OWN_DEALS_ONLY]);

        return $stmt->fetchColumn() === 'true';
    }

    /** Host and port, in one spelling; www. or not is another address. */
    private static function place(string $url): ?string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['host'])) {
            return null;
        }
        $scheme = strtolower($parts['scheme'] ?? '');

        return in_array($scheme, ['http', 'https'], true) ? strtolower($parts['host']) . ':' . ($parts['port'] ?? ($scheme === 'https' ? 443 : 80)) : null;
    }

    private static function filled(mixed $value): ?string
    {
        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }

    /** A day as it is; a moment in UTC, except a meeting's, which is kept as the clock in the workspace shows it. */
    private static function when(string $kind, mixed $at): ?string
    {
        if (!is_string($at) || $at === '') {
            return null;
        }

        return strlen($at) === 10 ? $at : str_replace(' ', 'T', substr($at, 0, 19)) . ($kind === 'meeting' ? '' : 'Z');
    }
}
