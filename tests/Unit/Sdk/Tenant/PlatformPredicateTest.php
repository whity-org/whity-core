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
        yield 'a cast elsewhere' => ['SELECT v.id::text FROM platform_vendors v WHERE v.platform_id = :platform_id AND v.reason = CAST(:r AS TEXT)'];
        yield 'between, beside it' => ['SELECT * FROM platform_vendors WHERE id BETWEEN :a AND :b AND platform_id = :platform_id'];
        yield 'distinct from, beside it' => ['SELECT * FROM platform_vendors WHERE platform_id = :platform_id AND reason IS DISTINCT FROM :r'];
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
        yield 'insert' => ['INSERT INTO platform_vendors (platform_id, tenant_id) VALUES (:p, :t) ON CONFLICT (platform_id, tenant_id) DO NOTHING RETURNING id'];
        yield 'both sides of a UNION' => ['SELECT id FROM platform_vendors WHERE platform_id = :platform_id UNION ALL SELECT id FROM platform_plans WHERE platform_id = :platform_id2 ORDER BY id'];
        yield 'a sub-select in FROM, scoped by itself' => ['SELECT x.n FROM (SELECT COUNT(*) AS n FROM platform_vendors v WHERE v.platform_id = :platform_id) x'];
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
        yield 'one of two tables' => ['SELECT * FROM platform_vendors v JOIN ord_orders o ON TRUE WHERE v.platform_id = :platform_id', ['ord_orders']];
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

    /** What the security review of WHIT-1519 got past a check that looked for what is wrong. */
    #[DataProvider('outsideTheGrammar')]
    public function testSqlOutsideThePlainFormsIsRefused(string $sql): void
    {
        self::assertNotNull(self::refused($sql), $sql);
    }

    /** @return iterable<string, array{string}> */
    public static function outsideTheGrammar(): iterable
    {
        $p = 'v.platform_id = :platform_id';
        $books = 'i.tenant_id = v.tenant_id';
        foreach ([
            // Tables named where a word after FROM or JOIN doesn't show them.
            'a comma after an ON' => "SELECT i.* FROM platform_vendors v JOIN tenants t ON t.id = v.tenant_id, acc_invoices i WHERE {$p} AND {$books}",
            'a comma after a sub-select' => "SELECT i.* FROM (SELECT tenant_id FROM platform_vendors WHERE platform_id = :platform_id) v, acc_invoices i WHERE {$books}",
            'a comma after a function' => "SELECT i.* FROM platform_vendors v, generate_series(1, 1) g, acc_invoices i WHERE {$p} AND {$books}",
            'a bracketed join' => "SELECT i.* FROM platform_vendors v JOIN (acc_invoices i JOIN tenants t ON t.id = i.tenant_id) ON {$books} WHERE {$p}",
            'ONLY in brackets' => "SELECT i.* FROM platform_vendors v JOIN ONLY (acc_invoices) i ON {$books} WHERE {$p}",
            'TABLE' => "SELECT v.* FROM platform_vendors v WHERE {$p} UNION ALL TABLE platform_vendors",
            'a nested join' => "SELECT v.* FROM platform_vendors v LEFT JOIN profiles p JOIN tenants t ON t.id = p.id ON {$p}",
            'lateral' => "SELECT * FROM platform_vendors v CROSS JOIN LATERAL (SELECT i.* FROM acc_invoices i WHERE {$books}) x WHERE {$p}",
            'natural' => "SELECT * FROM platform_vendors v NATURAL JOIN acc_invoices i WHERE {$p}",
            'using' => "SELECT * FROM platform_vendors v JOIN acc_invoices i USING (tenant_id) WHERE {$p}",
            'update from' => "UPDATE platform_vendors v SET reason = i.status FROM acc_invoices i WHERE {$p} AND {$books}",
            'delete using' => "DELETE FROM acc_invoices i USING platform_vendors v WHERE {$p} AND {$books}",
            'with' => "WITH v AS (SELECT tenant_id FROM platform_vendors WHERE platform_id = :platform_id) SELECT i.* FROM v JOIN acc_invoices i ON {$books}",
            'books whose workspace is in a list of vendors' => 'SELECT * FROM acc_invoices i WHERE i.tenant_id IN (SELECT v.tenant_id FROM platform_vendors v WHERE v.platform_id = :platform_id)',
            'books where a vendor exists' => "SELECT * FROM acc_invoices i WHERE EXISTS (SELECT 1 FROM platform_vendors v WHERE {$p} AND v.tenant_id = i.tenant_id)",
            'a sub-select in RETURNING' => 'UPDATE platform_vendors SET reason = NULL WHERE platform_id = :platform_id RETURNING (SELECT COUNT(*) FROM platform_vendors)',
            'writing into vendors\' books' => "INSERT INTO acc_invoices (tenant_id) SELECT v.tenant_id FROM platform_vendors v WHERE {$p}",

            // An equality that stands somewhere else than in the statement's own WHERE.
            'a filter' => "SELECT COUNT(*) FILTER (WHERE {$p}) AS mine, COUNT(*) AS all_of_them FROM platform_vendors v",
            'having' => "SELECT v.platform_id FROM platform_vendors v GROUP BY v.platform_id HAVING {$p}",
            'distinct on' => "SELECT DISTINCT ON ({$p}) v.* FROM platform_vendors v",
            'an upsert\'s WHERE' => 'INSERT INTO platform_vendors (platform_id, tenant_id) SELECT platform_id, tenant_id FROM platform_vendors ON CONFLICT (id) DO UPDATE SET status = :s WHERE platform_vendors.platform_id = :platform_id',
            'an upsert' => 'INSERT INTO platform_vendors (id, platform_id, tenant_id) VALUES (:id, :p, :t) ON CONFLICT (id) DO UPDATE SET status = :s',
            'a name after AS' => "SELECT v.id AS where FROM platform_vendors v ORDER BY {$p}",

            // An equality something is then done with.
            'is false' => "SELECT * FROM platform_vendors v WHERE ({$p}) IS FALSE",
            'equals false' => "SELECT * FROM platform_vendors v WHERE ({$p}) = false",
            'is not true' => "SELECT * FROM platform_vendors v WHERE ({$p} AND v.status = 'left') IS NOT TRUE",
            'is not null' => "SELECT * FROM platform_vendors v WHERE ({$p}) IS NOT NULL",
            'in a list of both' => "SELECT * FROM platform_vendors v WHERE ({$p}) IN (true, false)",
            'in a row' => "SELECT * FROM platform_vendors v WHERE ({$p}, 1) = (false, 1)",
            'not null in one word' => "SELECT * FROM platform_vendors v WHERE {$p} NOTNULL",
            'an operator by name' => "SELECT * FROM platform_vendors v WHERE {$p} OPERATOR(pg_catalog.+) v.platform_id",
            'a cast of the column' => 'SELECT * FROM platform_vendors v WHERE v.platform_id::boolean = :platform_id::boolean',
            'a cast of the value' => 'SELECT * FROM platform_vendors v WHERE v.platform_id = :platform_id::int',
            'the end of a BETWEEN' => "SELECT * FROM platform_vendors v WHERE v.id BETWEEN 1 AND {$p}",
            'a case' => "SELECT * FROM platform_vendors v WHERE CASE WHEN v.id > 0 AND {$p} AND v.id > 1 THEN true ELSE true END",
            'collate' => "SELECT * FROM platform_vendors v WHERE {$p} COLLATE \"C\"",

            // Text the words are hidden in, or hide.
            'a comment to the end' => "SELECT * FROM platform_vendors v WHERE {$p} -- mine\n OR 1 = 1",
            'a nested comment' => "SELECT * FROM platform_vendors v /* a /* b */ WHERE {$p} */",
            'an escape string' => "SELECT * FROM platform_vendors v WHERE {$p} AND v.status <> E'\\'' OR 1 = 1 --'",
            'dollar quotes' => 'SELECT * FROM platform_vendors v WHERE v.status <> $$ x AND v.platform_id = :platform_id AND y = $$',
            'columns given other names' => "SELECT * FROM platform_vendors v(platform_id, real_platform) WHERE {$p}",
            'a second statement' => "SELECT 1 FROM platform_vendors v WHERE {$p}; DELETE FROM platform_vendors",
            'the same name twice' => "SELECT * FROM platform_vendors v WHERE {$p} AND EXISTS (SELECT 1 FROM platform_vendors v)",
            'merge' => 'MERGE INTO platform_vendors t USING (SELECT id FROM platform_plans WHERE platform_id = :platform_id) s ON true WHEN MATCHED THEN UPDATE SET status = \'left\'',
            'a quoted schema' => "SELECT i.* FROM \"public\".\"platform_vendors\" v JOIN public.\"acc_invoices\" i ON {$books} WHERE {$p}",

            // Words in another case, or after something else.
            'title case' => 'Select * From platform_vendors',
            'a title case change' => "Update platform_vendors Set status = 'approved'",
            'a title case delete' => 'Delete From platform_vendors',
            'a comment first' => "-- every vendor\nSELECT t.name FROM tenants t, platform_vendors v WHERE v.tenant_id = t.id",
            'explain' => 'EXPLAIN ANALYZE SELECT * FROM tenants t, platform_vendors v',
            'truncate' => 'TRUNCATE platform_vendors CASCADE',
            'copy' => 'COPY platform_vendors TO STDOUT',
            'the platforms, after a comment' => "-- x\nselect * from platforms",
            'the platforms in title case' => 'Select * From platforms',
            'a view' => 'CREATE VIEW everyone AS SELECT * FROM platform_vendors',

            // A function that runs a statement of its own, or one nobody has looked at.
            'a query in a function' => "SELECT query_to_xml('SELECT * FROM acc_invoices', true, false, '') FROM platform_vendors v WHERE {$p}",
            'a table in a function' => "SELECT pg_catalog.table_to_xml('acc_invoices', true, false, '') FROM platform_vendors v WHERE {$p}",
            'a quoted function' => "SELECT \"query_to_xml\"('SELECT 1', true, false, '') FROM platform_vendors v WHERE {$p}",

            // A row for every workspace there is.
            'adding vendors from a SELECT' => "INSERT INTO platform_vendors (platform_id, tenant_id, status) SELECT :platform_id, t.id, 'approved' FROM tenants t",

            // Whose a row is never changes.
            'moving a vendor to another platform' => 'UPDATE platform_vendors SET platform_id = :to WHERE platform_id = :platform_id AND id = :id',
            'giving a row to another workspace' => 'UPDATE platform_vendors SET status = :s, tenant_id = :to WHERE platform_id = :platform_id AND id = :id',
            'several columns at once' => 'UPDATE platform_vendors SET (status, tenant_id) = (:s, :to) WHERE platform_id = :platform_id',
            'a new owner' => 'UPDATE platforms SET owner_tenant_id = :to WHERE owner_tenant_id = :tenant_id',
        ] as $name => $sql) {
            yield $name => [$sql];
        }
    }

    /** A statement on these tables is fixed text, whole, in the call that runs it. */
    #[DataProvider('php')]
    public function testHowTheTextIsBuiltCounts(string $php, bool $passes): void
    {
        $violations = (new TenantPredicateScanner(self::registry()))->scanSource("<?php\nfunction probe(\$db)\n{\n{$php}\n}\n", 'Probe.php');
        self::assertSame($passes, $violations === [], $php);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function php(): iterable
    {
        $ok = 'SELECT * FROM platform_vendors v WHERE v.platform_id = :platform_id';
        yield 'joined literals' => ["\$db->all('SELECT * FROM platform_vendors v ' . 'WHERE v.platform_id = :platform_id', [':a' => \$id]);", true];
        yield 'line breaks written as \n' => ['$db->all("SELECT *\nFROM platform_vendors\nWHERE platform_id = :platform_id");', true];
        yield 'a heredoc' => ["\$db->all(<<<SQL\n{$ok}\nSQL);", true];
        yield 'a static call' => ["Db::all('{$ok}');", true];
        yield 'a named argument' => ["\$db->all(params: [], sql: '{$ok}');", true];
        yield 'a choice of two endings' => ["\$db->one('{$ok}' . (\$lock && \$db->isPostgres() ? ' FOR UPDATE OF v' : ''), []);", true];

        yield 'a choice that drops the condition' => ["\$db->all('SELECT * FROM platform_vendors v' . (\$all ? '' : ' WHERE v.platform_id = :platform_id'));", false];
        yield 'a choice that adds an OR' => ["\$db->all('{$ok}' . (\$all ? ' OR 1 = 1' : ''));", false];
        yield 'a value joined in' => ["\$db->all('SELECT * FROM platform_vendors v WHERE v.platform_id = ' . \$id, [':status' => 1]);", false];
        yield 'a value joined in, in the middle' => ["\$db->all('SELECT * FROM platform_vendors v WHERE v.status = :s AND v.platform_id = ' . \$_GET['p'], [':s' => 1]);", false];
        yield 'a value in the text' => ['$db->all("SELECT * FROM platform_vendors v WHERE v.platform_id = {$id}");', false];
        yield 'a table joined in' => ["\$db->all('SELECT x.* FROM platform_vendors v JOIN ' . self::TABLE . ' x ON x.tenant_id = v.tenant_id WHERE v.platform_id = :platform_id');", false];
        yield 'a table in the text' => ['$db->all("SELECT x.* FROM platform_vendors v JOIN {$table} x ON x.tenant_id = v.tenant_id WHERE v.platform_id = :platform_id");', false];
        yield 'conditions joined in' => ["\$db->all('{$ok} ' . implode(' OR ', \$more));", false];
        yield 'sprintf' => ["\$db->all(sprintf('{$ok} %s', 'OR 1 = 1'));", false];
        yield 'added to later' => ["\$sql = '{$ok}'; \$sql .= ' OR 1 = 1'; \$db->all(\$sql);", false];
        yield 'returned to be added to' => ["return '{$ok}';", false];
        yield 'kept in an array' => ["\$db->each(['{$ok}']);", false];
        yield 'an OR on the next line' => ['$db->all("SELECT * FROM platform_vendors v WHERE v.platform_id = :platform_id\nOR v.status = \'left\'");', false];
        yield 'a comment that ends at \n' => ['$db->all("SELECT * FROM platform_vendors v WHERE v.platform_id = :platform_id -- own\n OR 1 = 1");', false];
        yield 'a JOIN on its own, for another statement' => ["\$join = ' JOIN platform_vendors v ON v.tenant_id = i.tenant_id';", false];
        yield 'a FROM kept in a constant' => ["\$db->all('SELECT c.* FROM ' . self::FROM . ' WHERE v.platform_id = :platform_id'); return new class { private const FROM = 'platform_vendors v JOIN contacts c ON c.tenant_id = v.tenant_id'; };", false];
        yield 'a table added after a comma' => ["\$more = ', platform_vendors v'; \$db->all('SELECT v.* FROM tenants t' . \$more);", false];
        yield 'a table name for sprintf' => ["\$db->all(sprintf('SELECT * FROM %s WHERE id = :id', 'platform_vendors'));", false];
        yield 'a table name from a match' => ["\$db->all('SELECT * FROM ' . match (\$x) { 1 => 'platform_vendors', default => 'contacts' } . ' WHERE id = :id');", false];
        yield 'table names in a loop' => ["foreach (['platform_vendors'] as \$t) { \$db->run(\"DELETE FROM {\$t} WHERE id = :id\"); }", false];
        yield 'a FROM on the platforms' => ["\$from = 'platforms p JOIN tenants t ON t.id = p.owner_tenant_id';", false];
        yield 'a registry of tables' => ["return ['platform_vendors' => '406_create_platforms.php'];", true];
        yield 'a definition' => ["\$db->exec('CREATE INDEX idx ON platform_vendors (platform_id) WHERE status = 1');", true];
        yield 'another word for a list' => ["\$x = ['platforms' => 'platforms'];", true];
        yield 'a sentence about platforms' => ["\$log->info('Choose from platforms you own. Select one of the platforms.');", true];
    }

    public function testALineBreakWrittenAsNSeparatesWordsForEveryTable(): void
    {
        $scan = static fn (string $php): array => (new TenantPredicateScanner(self::registry()))->scanSource("<?php \$db->all({$php});");

        self::assertSame(['contacts'], $scan('"SELECT *\nFROM contacts\nORDER BY id"')[0]['tables'] ?? null);
        self::assertSame([], $scan('"SELECT *\nFROM contacts\nWHERE tenant_id = :t"'));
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

    public function testNorInTheOtherDirectionOrAfterwards(): void
    {
        $plugin = TenantTableRegistry::for([])->withPlatformTable('acc_invoices', TenantTableRegistry::VENDOR_ROWS)->withPlatformTable('platform_rules', TenantTableRegistry::VENDOR_ROWS);
        $merged = self::registry()->merge($plugin);
        self::assertNull($merged->platformKind('acc_invoices'));
        self::assertNull($merged->platformKind('platform_rules'), 'two answers are none');
        self::assertSame(TenantTableRegistry::VENDOR_ROWS, $merged->withTenantOwned('x')->withPlatformTable('mine', TenantTableRegistry::VENDOR_ROWS)->platformKind('mine'));

        $this->expectException(\InvalidArgumentException::class);
        $merged->withTenantOwned('x')->withPlatformTable('acc_invoices', TenantTableRegistry::VENDOR_ROWS);
    }

    public function testAnUnknownKindIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        TenantTableRegistry::for([])->withPlatformTable('deliveries', 'everyone');
    }
}
