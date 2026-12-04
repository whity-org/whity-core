<?php

declare(strict_types=1);

namespace Tests\Unit\Sdk\Tenant;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Whity\Sdk\Tenant\TenantPredicateScanner;
use Whity\Sdk\Tenant\TenantTableRegistry;

/**
 * The second form of the tenant predicate (WHIT-1519, design section 45 §4.1):
 * `platform_id = :platform_id`, on a platform's tables only. `platform_id` opens
 * many workspaces at once, so most of this is what must be REFUSED.
 */
final class PlatformPredicateTest extends TestCase
{
    private static function registry(): TenantTableRegistry
    {
        return new TenantTableRegistry(
            ['platform_vendors' => 'vendor rows', 'ord_orders' => 'vendor rows', 'acc_invoices' => 'a vendor\'s books', 'contacts' => 'a vendor\'s customers'],
            ['profiles' => 'people'],
            [
                'platforms' => TenantTableRegistry::PLATFORM_ROOT,
                'platform_rules' => TenantTableRegistry::PLATFORM_ROWS,
                'platform_plans' => TenantTableRegistry::PLATFORM_ROWS,
                'platform_vendors' => TenantTableRegistry::VENDOR_ROWS,
                'ord_orders' => TenantTableRegistry::VENDOR_ROWS,
            ]
        );
    }

    /** @return list<string>|null the refused tables, or null when the statement passes */
    private static function refused(string $sql): ?array
    {
        $source = "<?php\nfunction probe(\$db): void\n{\n    \$db->run(" . var_export($sql, true) . ", [':platform_id' => 1]);\n}\n";
        $violations = (new TenantPredicateScanner(self::registry()))->scanSource($source, 'Probe.php');

        return $violations === [] ? null : $violations[0]['tables'];
    }

    #[DataProvider('allowed')]
    public function testScopedStatementsPass(string $sql): void
    {
        self::assertNull(self::refused($sql), $sql);
    }

    /** @return iterable<string, array{string}> */
    public static function allowed(): iterable
    {
        yield 'the owner, one table' => ['SELECT * FROM platform_vendors WHERE platform_id = :platform_id'];
        yield 'with an alias and more' => ["SELECT v.* FROM platform_vendors v WHERE v.status = 'applied' AND v.platform_id = :platform_id ORDER BY v.id LIMIT 5"];
        yield 'positional' => ['SELECT * FROM platform_vendors WHERE id = ? AND platform_id = ?'];
        yield 'a cast' => ['SELECT * FROM platform_vendors WHERE platform_id = :platform_id::int AND id = :id'];
        yield 'the value first' => ['SELECT * FROM platform_vendors WHERE :platform_id = platform_id'];
        yield 'an OR in brackets beside it' => ["SELECT * FROM platform_vendors WHERE platform_id = :platform_id AND (status = 'left' OR status = 'refused')"];
        yield 'in brackets' => ['SELECT * FROM platform_vendors v WHERE (v.id = :id AND (v.platform_id = :platform_id))'];
        yield 'the vendor, its own row' => ['SELECT * FROM platform_vendors WHERE tenant_id = :tenant_id'];
        yield 'names from the tenants registry and profiles' => ['SELECT t.name, p.display_name FROM platform_vendors v JOIN tenants t ON t.id = v.tenant_id LEFT JOIN profiles p ON p.id = v.decided_by_profile_id WHERE v.platform_id = :platform_id'];
        yield 'the plan of each vendor' => ['SELECT pl.name FROM platform_vendors v LEFT JOIN platform_plans pl ON pl.id = v.plan_id AND pl.platform_id = v.platform_id WHERE v.platform_id = :platform_id'];
        yield 'orders beside their vendor' => ['SELECT o.id FROM platform_vendors v JOIN ord_orders o ON o.platform_id = v.platform_id AND o.tenant_id = v.tenant_id WHERE v.platform_id = :platform_id'];
        yield 'from the platform the workspace owns' => ['SELECT v.id FROM platforms p JOIN platform_vendors v ON v.platform_id = p.id WHERE p.owner_tenant_id = :tenant_id'];
        yield 'a vendor reads its platform and its rules' => ['SELECT p.name, r.value FROM platform_vendors v JOIN platforms p ON p.id = v.platform_id JOIN platform_rules r ON r.platform_id = p.id WHERE v.tenant_id = :tenant_id'];
        yield 'a vendor reads its own order' => ['SELECT o.id FROM platform_vendors v JOIN ord_orders o ON o.tenant_id = v.tenant_id WHERE v.tenant_id = :tenant_id'];
        yield 'a vendor reads its own invoice beside its row' => ['SELECT i.id FROM platform_vendors v JOIN acc_invoices i ON i.tenant_id = v.tenant_id WHERE v.tenant_id = :tenant_id'];
        yield 'update' => ['UPDATE platform_vendors SET plan_id = :plan WHERE id = :id AND platform_id = :platform_id'];
        yield 'delete' => ['DELETE FROM platform_vendors WHERE id = :id AND platform_id = :platform_id'];
        yield 'a row lock' => ['SELECT id FROM platform_vendors v WHERE v.platform_id = :platform_id FOR UPDATE OF v'];
        yield 'insert and upsert' => ['INSERT INTO platform_vendors (platform_id, tenant_id) VALUES (:p, :t) ON CONFLICT (platform_id, tenant_id) DO UPDATE SET status = :s'];
        yield 'a sub-select scoped by itself' => ['SELECT pl.id, (SELECT COUNT(*) FROM platform_vendors v WHERE v.plan_id = pl.id AND v.platform_id = pl.platform_id) AS n FROM platform_plans pl WHERE pl.platform_id = :platform_id'];
    }

    /** @param list<string> $tables */
    #[DataProvider('refusals')]
    public function testEverythingElseIsRefused(string $sql, array $tables): void
    {
        self::assertSame($tables, self::refused($sql), $sql);
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function refusals(): iterable
    {
        $v = ['platform_vendors'];
        yield 'no predicate' => ['SELECT * FROM platform_vendors WHERE id = :id', $v];
        yield 'only in the column list' => ['SELECT platform_id, tenant_id FROM platform_vendors', $v];
        yield 'set, not chosen by' => ['UPDATE platform_vendors SET platform_id = :platform_id', $v];
        yield 'set to a case' => ['UPDATE platform_vendors SET plan_id = CASE WHEN id = :id AND platform_id = :platform_id THEN 1 END', $v];
        yield 'under an OR' => ['SELECT * FROM platform_vendors WHERE platform_id = :platform_id OR status = :s', $v];
        yield 'under a later OR' => ['SELECT * FROM platform_vendors WHERE platform_id = :platform_id AND a = :a OR 1 = 1', $v];
        yield 'an OR after a function called LEFT' => ["SELECT * FROM platform_vendors WHERE platform_id = :platform_id AND LEFT(reason, 1) = 'a' OR 1 = 1", $v];
        yield 'an OR after IS DISTINCT FROM' => ['SELECT * FROM platform_vendors WHERE platform_id = :platform_id AND a IS DISTINCT FROM :a OR 1 = 1', $v];
        yield 'under an OR around its brackets' => ['SELECT * FROM platform_vendors WHERE (platform_id = :platform_id AND a = :a) OR b = :b', $v];
        yield 'negated' => ['SELECT * FROM platform_vendors WHERE NOT (platform_id = :platform_id)', $v];
        yield 'negated without brackets' => ['SELECT * FROM platform_vendors WHERE NOT platform_id = :platform_id', $v];
        yield 'not equal' => ['SELECT * FROM platform_vendors WHERE platform_id <> :platform_id', $v];
        yield 'greater' => ['SELECT * FROM platform_vendors WHERE platform_id >= :platform_id', $v];
        yield 'a list' => ['SELECT * FROM platform_vendors WHERE platform_id IN (:a, :b)', $v];
        yield 'not null' => ['SELECT * FROM platform_vendors WHERE platform_id IS NOT NULL', $v];
        yield 'a literal' => ['SELECT * FROM platform_vendors WHERE platform_id = 1', $v];
        yield 'itself' => ['SELECT * FROM platform_vendors WHERE platform_id = platform_id', $v];
        yield 'an expression' => ['SELECT * FROM platform_vendors WHERE platform_id = :platform_id + id', $v];
        yield 'in a comment' => ["SELECT * FROM platform_vendors -- WHERE platform_id = :platform_id\n WHERE id = :id", $v];
        yield 'in text' => ["SELECT * FROM platform_vendors WHERE reason = ' AND platform_id = :platform_id'", $v];
        yield 'in another statement of a UNION' => ['SELECT id FROM platform_vendors WHERE platform_id = :platform_id UNION SELECT id FROM platform_vendors', $v];
        yield 'in a sub-select' => ['SELECT * FROM platform_vendors v WHERE NOT EXISTS (SELECT 1 FROM profiles p WHERE v.platform_id = :platform_id)', $v];
        yield 'in the ON of a left join, for the table it keeps' => ['SELECT * FROM platform_vendors v LEFT JOIN profiles p ON p.id = v.decided_by_profile_id AND v.platform_id = :platform_id', $v];
        yield 'a full join' => ['SELECT * FROM platform_plans pl FULL JOIN platform_vendors v ON v.platform_id = pl.platform_id WHERE pl.platform_id = :platform_id', ['platform_plans', 'platform_vendors']];
        yield 'one of two tables' => ['SELECT * FROM platform_vendors v, ord_orders o WHERE v.platform_id = :platform_id', ['ord_orders']];
        yield 'one of two, joined by something else' => ['SELECT * FROM platform_vendors v JOIN ord_orders o ON o.id = v.id WHERE v.platform_id = :platform_id', ['ord_orders']];
        yield 'another platform\'s plans' => ['SELECT * FROM platform_vendors v JOIN platform_plans pl ON pl.id = v.plan_id WHERE v.platform_id = :platform_id', ['platform_plans']];
        yield 'the platform by an id anyone can send' => ['UPDATE platforms SET status = :s WHERE id = :id', ['platforms']];
        yield 'an insert that reads them' => ['INSERT INTO contacts (tenant_id, name) SELECT v.tenant_id, v.reason FROM platform_vendors v', $v];

        // The one that matters most: an owner's query may not go on to a vendor's own data.
        yield 'a vendor\'s books through its workspace' => ['SELECT i.* FROM platform_vendors v JOIN acc_invoices i ON i.tenant_id = v.tenant_id WHERE v.platform_id = :platform_id', ['acc_invoices']];
        yield 'a chosen vendor\'s books' => ['SELECT i.* FROM platform_vendors v JOIN acc_invoices i ON i.tenant_id = v.tenant_id WHERE v.platform_id = :platform_id AND v.tenant_id = :vendor', ['acc_invoices']];
        yield 'a chosen vendor\'s books, bound' => ['SELECT i.* FROM platform_vendors v JOIN acc_invoices i ON i.tenant_id = :vendor WHERE v.platform_id = :platform_id', ['acc_invoices']];
        yield 'a vendor\'s customers from the platform itself' => ['SELECT c.* FROM platforms p JOIN platform_vendors v ON v.platform_id = p.id JOIN contacts c ON c.tenant_id = v.tenant_id WHERE p.owner_tenant_id = :tenant_id', ['contacts']];
        yield 'a vendor\'s customers in a sub-select' => ['SELECT v.id, (SELECT COUNT(*) FROM contacts c WHERE c.tenant_id = v.tenant_id) FROM platform_vendors v WHERE v.platform_id = :platform_id', ['contacts']];

        // And a vendor may not go on to the others.
        yield 'other vendors through the platform' => ['SELECT o.* FROM platform_vendors me JOIN platform_vendors o ON o.platform_id = me.platform_id WHERE me.tenant_id = :tenant_id', $v];
        yield 'other vendors through the platform row' => ['SELECT o.* FROM platform_vendors me JOIN platforms p ON p.id = me.platform_id JOIN platform_vendors o ON o.platform_id = p.id WHERE me.tenant_id = :tenant_id', $v];
    }

    public function testThePredicateScopesNothingOnAnyOtherTable(): void
    {
        self::assertSame(['acc_invoices'], self::refused('SELECT * FROM acc_invoices WHERE platform_id = :platform_id'));
        self::assertSame(['contacts'], self::refused('DELETE FROM contacts WHERE platform_id = :platform_id'));
    }

    public function testAReasonStillExemptsAStatementAndTheViolationSaysItIsAPlatformTable(): void
    {
        $sql = "SELECT * FROM platform_vendors WHERE status = \\'applied\\'";
        $scan = static fn (string $above): array => (new TenantPredicateScanner(self::registry()))
            ->scanSource("<?php\nfunction probe(\$db): void\n{\n{$above}\n    \$db->run('{$sql}');\n}\n", 'Probe.php');

        self::assertTrue($scan('')[0]['platform'] ?? false);
        self::assertSame([], $scan('    // ' . TenantPredicateScanner::IGNORE_TAG . ' a nightly job over every platform'));
    }

    public function testAPluginMayOpenItsOwnTableButNeverTheHosts(): void
    {
        $plugin = TenantTableRegistry::for(['deliveries' => 'the plugin\'s'])
            ->withPlatformTable('deliveries', TenantTableRegistry::VENDOR_ROWS)
            ->withPlatformTable('acc_invoices', TenantTableRegistry::VENDOR_ROWS)
            ->withPlatformTable('profiles', TenantTableRegistry::PLATFORM_ROWS)
            ->merge(self::registry());

        self::assertSame(TenantTableRegistry::VENDOR_ROWS, $plugin->platformKind('deliveries'));
        self::assertSame(TenantTableRegistry::VENDOR_ROWS, $plugin->platformKind('platform_vendors'));
        self::assertNull($plugin->platformKind('acc_invoices'));
        self::assertNull($plugin->platformKind('profiles'));
    }

    public function testAnUnknownKindIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        TenantTableRegistry::for([])->withPlatformTable('deliveries', 'everyone');
    }
}
