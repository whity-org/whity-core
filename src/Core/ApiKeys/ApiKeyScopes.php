<?php

declare(strict_types=1);

namespace Whity\Core\ApiKeys;

use Whity\Core\RBAC\CorePermissions;

/**
 * What an API key may be for (WHIT-1497, design section 46 §3.1).
 *
 * A scope is an AREA a person recognises (contacts, sales, money, stock,
 * calendar, documents) with `read`, or `write`, which is read and write. Each
 * area names the addresses it opens and the permissions it lets through:
 *
 *  - {@see allows()} is the first gate, before any handler: a key reaches an
 *    address only when one of its areas owns it. Everything no area owns
 *    (sign-in and security, members and roles, keys, billing, settings, the
 *    operator's pages) is out of reach of every key, including routes added
 *    later.
 *  - {@see covers()} is the second: whatever the person or service account may
 *    do, a permission outside the key's areas is not there while the key is
 *    answered ({@see ActiveApiKey}). A scope narrows; it never adds.
 */
final class ApiKeyScopes
{
    public const READ = 'read';
    public const WRITE = 'write';

    /** The address a key asks about itself; needs no area. */
    public const SELF_PATH = '/connections/this-key';

    /**
     * Area => title, the addresses it owns, those it leaves out, and the
     * permissions reading and writing let through. Closing the books, the
     * settings of each area, rates and commissions, visit notes, publishing
     * templates, signing and company stamps are a person's, so no area has them.
     *
     * @var array<string, array{en: string, ar: string, paths: string, except: string|null, read: list<string>, write: list<string>}>
     */
    private const AREAS = [
        'contacts' => [
            'en' => 'Contacts',
            'ar' => 'جهات الاتصال',
            'paths' => '#^/contacts(?:/|$)#',
            // Inviting a contact gives them a way to sign in.
            'except' => '#^/contacts/[^/]+/invite(?:/|$)#',
            'read' => [CorePermissions::CONTACTS_READ],
            'write' => [CorePermissions::CONTACTS_WRITE, CorePermissions::CONTACTS_IMPORT],
        ],
        'sales' => [
            'en' => 'Sales',
            'ar' => 'المبيعات',
            'paths' => '#^/(?:crm|sales|proposals|loyalty)(?:/|$)#',
            'except' => null,
            'read' => [
                CorePermissions::QUOTES_READ, CorePermissions::SALES_ORDERS_READ, CorePermissions::DEALS_READ, CorePermissions::DEALS_REPORTS,
                CorePermissions::LEADS_READ, CorePermissions::PROPOSALS_READ, CorePermissions::LOYALTY_READ,
                CorePermissions::LOYALTY_REFERRALS_VIEW,
            ],
            'write' => [
                CorePermissions::QUOTES_WRITE, CorePermissions::SALES_ORDERS_WRITE, CorePermissions::DEALS_WRITE, CorePermissions::DEALS_MANAGE,
                CorePermissions::LEADS_WRITE, CorePermissions::PROPOSALS_WRITE, CorePermissions::PROPOSALS_CATALOG,
                CorePermissions::LOYALTY_WRITE, CorePermissions::LOYALTY_MANAGE, CorePermissions::LOYALTY_REFERRALS_MANAGE,
            ],
        ],
        'money' => [
            'en' => 'Money',
            'ar' => 'المال',
            'paths' => '#^/accounting(?:/|$)#',
            'except' => null,
            'read' => [
                CorePermissions::ACCOUNTING_READ, CorePermissions::INVOICES_READ, CorePermissions::PAYMENTS_READ,
                CorePermissions::BILLS_READ, CorePermissions::EXPENSES_SUBMIT,
            ],
            'write' => [
                CorePermissions::ACCOUNTING_POST, CorePermissions::INVOICES_WRITE,
                CorePermissions::PAYMENTS_WRITE, CorePermissions::BILLS_WRITE,
            ],
        ],
        'stock' => [
            'en' => 'Stock',
            'ar' => 'المخزون',
            'paths' => '#^/inventory(?:/|$)#',
            'except' => null,
            'read' => [CorePermissions::INVENTORY_READ, CorePermissions::PURCHASES_READ],
            'write' => [
                CorePermissions::INVENTORY_WRITE, CorePermissions::STOCK_ADJUST, CorePermissions::STOCK_COUNT,
                CorePermissions::STOCK_TRANSFER, CorePermissions::PURCHASES_WRITE,
            ],
        ],
        'catalogue' => [
            'en' => 'Menu and opening hours',
            'ar' => 'القائمة وأوقات العمل',
            'paths' => '#^/(?:catalogue|opening-hours)(?:/|$)#',
            'except' => null,
            'read' => [CorePermissions::CATALOGUE_READ, CorePermissions::PROMOTIONS_READ, CorePermissions::PROMOTIONS_ISSUED_READ],
            'write' => [CorePermissions::CATALOGUE_WRITE, CorePermissions::PROMOTIONS_WRITE],
        ],
        'calendar' => [
            'en' => 'Calendar',
            'ar' => 'التقويم',
            'paths' => '#^/calendar(?:/|$)#',
            // A calendar feed address is a credential of its own.
            'except' => '#^/calendar/staff/[^/]+/feed(?:/|$)#',
            'read' => [CorePermissions::CALENDAR_READ, CorePermissions::CALENDAR_FRONT_DESK, CorePermissions::CALENDAR_REPORTS],
            'write' => [CorePermissions::CALENDAR_WRITE, CorePermissions::CALENDAR_SHARED_MANAGE, CorePermissions::CALENDAR_UNIT_POST],
        ],
        'goals' => [
            'en' => 'Goals and KPIs',
            'ar' => 'الأهداف ومؤشرات الأداء',
            // WHIT-1512: a key reads goals; changing one is a person's (goals:write is no key's).
            'paths' => '#^/(?:kpis|goals)(?:/|$)#',
            // Making KPIs and choosing their targets is a person's.
            'except' => '#^/kpis/(?:choices|[^/]+/targets)(?:/|$)#',
            'read' => [CorePermissions::GOALS_READ],
            'write' => [CorePermissions::KPIS_ENTER],
        ],
        'documents' => [
            'en' => 'Documents',
            'ar' => 'المستندات',
            'paths' => '#^/(?:documents|document-[a-z-]+)(?:/|$)#',
            // Deciding on a route, signing and stamping are a person's own acts;
            // the agents' requests are the agents'.
            'except' => '#^/(?:documents/[^/]+/routes/[^/]+/(?:actions|sign|signing|stamp|stamping)'
                . '|document-stamps|document-agent-requests|document-sources/[^/]+/agent-[a-z-]+)(?:/|$)#',
            'read' => [CorePermissions::DOCUMENTS_READ, CorePermissions::DOCUMENTS_READ_ALL],
            'write' => [
                CorePermissions::DOCUMENTS_WRITE, CorePermissions::DOCUMENTS_ISSUE, CorePermissions::DOCUMENTS_RENDER,
                CorePermissions::DOCUMENTS_WITHDRAW, CorePermissions::DOCUMENTS_ROUTE, CorePermissions::DOCUMENTS_COMMENT,
            ],
        ],
    ];

    private function __construct()
    {
    }

    /** @return list<string> */
    public static function areas(): array
    {
        return array_keys(self::AREAS);
    }

    /** @return array{en: string, ar: string} */
    public static function title(string $area): array
    {
        return ['en' => self::AREAS[$area]['en'], 'ar' => self::AREAS[$area]['ar']];
    }

    /**
     * The scopes a request body asks for, or null when they are not a map of
     * areas to `read` or `write` with at least one area in it.
     *
     * @return array<string, string>|null
     */
    public static function parse(mixed $value): ?array
    {
        if (!is_array($value) || $value === []) {
            return null;
        }
        $out = [];
        foreach ($value as $area => $level) {
            if (!is_string($area) || !isset(self::AREAS[$area]) || !in_array($level, [self::READ, self::WRITE], true)) {
                return null;
            }
            $out[$area] = $level;
        }
        // Kept in the catalogue's order, whatever order they were sent in.
        return array_intersect_key(array_merge(array_fill_keys(self::areas(), ''), $out), $out);
    }

    /**
     * The permissions an area lets through at a level.
     *
     * @return list<string>
     */
    public static function permissions(string $area, string $level): array
    {
        $spec = self::AREAS[$area] ?? null;
        if ($spec === null) {
            return [];
        }

        return $level === self::WRITE ? [...$spec['read'], ...$spec['write']] : $spec['read'];
    }

    /** Which area owns an address, or null when no key may reach it. */
    public static function areaOf(string $path): ?string
    {
        $path = self::resource($path);
        if ($path === null) {
            return null;
        }
        foreach (self::AREAS as $area => $spec) {
            if (preg_match($spec['paths'], $path) === 1) {
                return $spec['except'] !== null && preg_match($spec['except'], $path) === 1 ? null : $area;
            }
        }

        return null;
    }

    /**
     * Whether a key with these scopes may send this method to this address.
     *
     * @param array<string, string> $scopes
     */
    public static function allows(array $scopes, string $method, string $path): bool
    {
        if (self::isSelf($method, $path)) {
            return true;
        }
        $area = self::areaOf($path);
        $level = $area === null ? null : ($scopes[$area] ?? null);
        if ($level === null) {
            return false;
        }

        return $level === self::WRITE || self::isRead($method);
    }

    /**
     * Whether these scopes let a permission through.
     *
     * @param array<string, string> $scopes
     */
    public static function covers(array $scopes, string $permission): bool
    {
        foreach ($scopes as $area => $level) {
            if (in_array($permission, self::permissions($area, $level), true)) {
                return true;
            }
        }

        return false;
    }

    public static function isRead(string $method): bool
    {
        return in_array(strtoupper($method), ['GET', 'HEAD'], true);
    }

    public static function isSelf(string $method, string $path): bool
    {
        return strtoupper($method) === 'GET' && self::resource($path) === self::SELF_PATH;
    }

    /** The address after `/api` or `/api/v1`, without its query; null when it is not one. */
    private static function resource(string $path): ?string
    {
        $path = explode('?', $path, 2)[0];

        return preg_match('#^/api(?:/v1)?(/.*)$#', $path, $m) === 1 ? $m[1] : null;
    }
}
