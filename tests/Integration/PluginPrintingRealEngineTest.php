<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Auth\RoleChecker;
use Whity\Core\Audit\Actor;
use Whity\Core\Audit\AuditContext;
use Whity\Core\Document\Render\PageImages;
use Whity\Core\Document\Render\PageImagesInterface;
use Whity\Core\Document\Render\RenderedDocument;
use Whity\Core\Document\Render\RenderServiceUnavailableException;
use Whity\Core\Plugin\HostPrinting;
use Whity\Core\Printing\LabelDocument;
use Whity\Core\Printing\LabelSettings;
use Whity\Core\Printing\PagesForPrinter;
use Whity\Core\Printing\PluginPrints;
use Whity\Core\Printing\PrintAccess;
use Whity\Core\Printing\PrintComputers;
use Whity\Core\Printing\Printers;
use Whity\Core\Printing\PrintJobs;
use Whity\Core\RateLimit\RateLimits;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Store\ArraySharedStore;
use Whity\Database\Database;
use Whity\Sdk\Http\Request;
use Whity\Sdk\Printing\Label;
use Whity\Sdk\Printing\PrinterChoice;
use Whity\Sdk\Printing\Printing;
use Whity\Sdk\Printing\PrintRefused;
use Whity\Sdk\Printing\PrintStatus;
use Whity\Sdk\Printing\Receipt;

/**
 * What a plugin prints, on a real database (WHIT-2155, SDK 1.291).
 *
 * Example Bakery (1): Awss (12) and Ibrahim (15) work the counter and may
 * print, Ahmad (13) may not, and 20 is the till plugin's own account.
 */
final class PluginPrintingRealEngineTest extends TestCase
{
    private const BAKERY = 1;
    private const CAFE = 2;
    private const AWSS = 12;
    private const AHMAD = 13;
    private const IBRAHIM = 15;
    private const TILL = 20;
    private const COUNTER = 102;
    private const TILL_ROLE = 104;

    private PDO $pdo;
    private int $now;
    private bool $on = true;
    private bool $rendererAway = false;
    private RoleChecker $roles;
    private Printers $printers;
    private PrintJobs $jobs;
    private PluginPrints $prints;
    private int $computer;
    private int $receipts;
    /** @var list<array<string, mixed>> what was drawn */
    private array $drawn = [];

    protected function setUp(): void
    {
        RoleChecker::clearCache();
        AuditContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->now = time();
        $this->seed();
        $pdo = $this->pdo;
        $registry = new PermissionRegistry();
        $registry->registerCorePermissions();
        $roles = new RoleChecker(Database::withFactory(static fn (): PDO => $pdo), $registry);
        $this->roles = $roles;
        $clock = fn (): int => $this->now;
        $access = new PrintAccess($roles, fn (int $workspace): bool => $this->on);
        $this->printers = new Printers($pdo, $clock);
        $this->jobs = new PrintJobs($pdo, $this->printers, $access, null, null, $clock);
        $images = $this->createStub(PageImagesInterface::class);
        $images->method('pageImages')->willReturn(new PageImages('WPG1 a picture', 1, 80));
        $this->prints = new PluginPrints($this->jobs, $this->printers, $access, new PrintComputers($pdo, $clock), $roles, new PagesForPrinter($images), function (array $payload): RenderedDocument {
            if ($this->rendererAway) {
                throw new RenderServiceUnavailableException('away');
            }
            $this->drawn[] = $payload;

            return new RenderedDocument('%PDF', 1);
        }, new ArraySharedStore());
        $this->receipts = $this->printer('epson', Printers::RECEIPT, 'Counter printer');
    }

    protected function tearDown(): void
    {
        RoleChecker::clearCache();
        AuditContext::reset();
    }

    public function testAReceiptGoesToTheOnePrinterItMayUse(): void
    {
        $made = $this->sell(self::AWSS, 'sale-1042', self::receipt(), 2);
        self::assertSame([PrintStatus::WAITING, null, 'Counter printer', true], [$made->state, $made->reason, $made->printer, $made->isOpen()]);
        $job = $this->jobs->take(self::BAKERY, $this->computer) ?? self::fail('nothing waits');
        self::assertSame([self::AWSS, 'till', 'receipt', 2, $this->receipts], [$job['profile_id'], $job['plugin'], $job['kind'], $job['copies'], $job['printer_id']]);
        self::assertSame(PageImages::TYPE, $job['document_type'], 'the computer gets pictures, as from everybody');
        self::assertTrue($this->jobs->answer(self::BAKERY, $this->computer, $job['id'], 'sent', null));
        self::assertSame(PrintStatus::SENT, $this->hears(self::AWSS, 'sale-1042')?->state);
        self::assertNull($this->hears(self::AWSS, 'sale-1042', 'other'), 'another plugin hears nothing of it');
        self::assertNull($this->hears(self::AWSS, 'sale-1042', 'till', self::CAFE));
    }

    public function testTheSameKeyNeverPrintsTwiceWhoeverAsks(): void
    {
        $this->sell(self::AWSS, 'sale-1042');
        $this->sell(self::AWSS, 'sale-1042');
        $this->sell(self::IBRAHIM, 'sale-1042');
        self::assertCount(1, $this->drawn);
        self::assertSame(1, $this->made());

        $other = fn (): PrintStatus => $this->sell(self::AWSS, 'sale-1042', self::receipt('$9.00'));
        self::assertSame(PrintRefused::KEY_REUSED, self::refused($other));
        self::assertSame(PrintRefused::KEY_REUSED, self::refused(fn (): PrintStatus => $this->sell(self::AWSS, 'sale-1042', copies: 2)));
        // It stays so after the printer was turned off or another came.
        $this->printer('second', Printers::RECEIPT, 'Kitchen');
        self::assertSame(PrintStatus::WAITING, $this->sell(self::AWSS, 'sale-1042')->state);

        // Two at the same moment: the database keeps the second out.
        $row = $this->printers->find(self::BAKERY, $this->receipts) ?? self::fail();
        $document = ['type' => PageImages::TYPE, 'bytes' => 'WPG1'];
        $late = $this->jobs->create(self::BAKERY, self::IBRAHIM, $row, 'receipt', 'sale-2000', 1, function () use ($row, $document): array {
            self::assertIsArray($this->jobs->create(self::BAKERY, self::AWSS, $row, 'receipt', 'sale-2000', 1, $document, 'till', asked: 'same'));

            return $document;
        }, 'till', asked: 'same');
        self::assertIsArray($late);
        self::assertFalse($late['new']);
        self::assertSame(self::AWSS, $late['job']['profile_id']);
        self::assertSame(2, $this->made());
    }

    /**
     * Two web processes at once. The second waits for the first one's row and
     * then finds it: it never makes its own, and never answers an error.
     */
    public function testTwoConnectionsWithTheSameKeyMakeOnePrint(): void
    {
        $dsn = $_ENV['PHPUNIT_PG_DSN'] ?? getenv('PHPUNIT_PG_DSN') ?: null;
        if (!is_string($dsn)) {
            self::markTestSkipped('Two processes writing at once needs PostgreSQL; CI runs it there.');
        }
        $here = $this->pdo->query('SELECT current_database(), current_schema()');
        [$database, $schema] = $here === false ? ['', ''] : (array) $here->fetch(PDO::FETCH_NUM);
        $second = new PDO(
            preg_match('/\bdbname=/i', $dsn) === 1 ? (string) preg_replace('/\bdbname=[^;]*/i', 'dbname=' . $database, $dsn) : rtrim($dsn, ';') . ';dbname=' . $database,
            (string) ($_ENV['PHPUNIT_PG_USER'] ?? getenv('PHPUNIT_PG_USER') ?: 'whity'),
            (string) ($_ENV['PHPUNIT_PG_PASSWORD'] ?? getenv('PHPUNIT_PG_PASSWORD') ?: 'whity_dev'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $second->exec('SET search_path TO "' . $schema . '", public');
        $clock = fn (): int => $this->now;
        $printers = new Printers($second, $clock);
        $jobs = new PrintJobs($second, $printers, new PrintAccess($this->roles, static fn (int $workspace): bool => true), null, null, $clock);
        $row = $printers->find(self::BAKERY, $this->receipts) ?? self::fail();
        $press = static fn (PrintJobs $by, int $who, string $asked = 'same'): array|string => $by->create(self::BAKERY, $who, $row, 'receipt', 'sale-1042', 1, ['type' => PageImages::TYPE, 'bytes' => 'WPG1'], 'till', asked: $asked);

        $this->pdo->beginTransaction();
        $first = $press($this->jobs, self::AWSS);
        self::assertIsArray($first);
        $second->exec("SET statement_timeout = '300ms'");
        try {
            $press($jobs, self::IBRAHIM);
            self::fail('the second did not wait for the first');
        } catch (\PDOException $waited) {
            self::assertSame('57014', (string) $waited->getCode(), $waited->getMessage());
        }
        $this->pdo->commit();
        $second->exec('SET statement_timeout = 0');

        $found = $press($jobs, self::IBRAHIM);
        self::assertIsArray($found);
        self::assertSame([$first['job']['id'], false], [$found['job']['id'], $found['new']]);
        self::assertSame('key_reused', $press($jobs, self::IBRAHIM, 'something else'));

        // The first one commits while the second is still drawing: its insert meets the row.
        $late = $jobs->create(self::BAKERY, self::IBRAHIM, $row, 'receipt', 'sale-2000', 1, function () use ($row): array {
            $document = ['type' => PageImages::TYPE, 'bytes' => 'WPG1'];
            self::assertIsArray($this->jobs->create(self::BAKERY, self::AWSS, $row, 'receipt', 'sale-2000', 1, $document, 'till', asked: 'same'));

            return $document;
        }, 'till', asked: 'same');
        self::assertIsArray($late);
        self::assertSame([self::AWSS, false], [$late['job']['profile_id'], $late['new']]);
        self::assertSame(2, $this->made());
    }

    public function testTheMigrationRunsTwiceAndGoesBack(): void
    {
        require_once dirname(__DIR__, 2) . '/database/migrations/519_add_plugin_keys_to_print_jobs.php';
        $pdo = $this->pdo;
        $db = Database::withFactory(static fn (): PDO => $pdo);
        $this->sell(self::AWSS, 'sale-1042');
        foreach (['up', 'down', 'down', 'up', 'up'] as $way) {
            \Database\Migrations\AddPluginKeysToPrintJobs::{$way}($db);
        }
        self::assertSame(1, $this->made(), 'no print is lost');
        self::assertSame(PrintStatus::WAITING, $this->hears(self::AWSS, 'sale-1042')?->state);
    }

    public function testSomebodyElsesPrintIsItsStateAndNothingMore(): void
    {
        $own = $this->sell(self::AWSS, 'sale-1042');
        self::assertSame(['Counter printer', false], [$own->printer, $own->already]);
        $again = $this->sell(self::AWSS, 'sale-1042');
        self::assertSame(['Counter printer', true], [$again->printer, $again->already]);
        foreach ([$this->sell(self::IBRAHIM, 'sale-1042'), $this->hears(self::IBRAHIM, 'sale-1042')] as $told) {
            self::assertEquals(new PrintStatus(PrintStatus::WAITING, null, '', true), $told);
        }
        self::assertNull($this->hears(self::AHMAD, 'sale-1042'));
        self::assertSame(PrintRefused::NO_PERMISSION, self::refused(fn (): PrintStatus => $this->sell(self::AHMAD, 'sale-1042')));
        self::assertNull($this->till()->status(null, 'sale-1042'), 'nobody asks');
    }

    public function testAKeyIsKeptWhileItCanPrintAndThirtyDaysMore(): void
    {
        $this->sell(self::AWSS, 'sale-1042');
        $this->jobs->sweep();
        self::assertSame(1, $this->made(), 'it can still print');
        $this->now += PrintJobs::EXPIRES_SECONDS;
        $this->jobs->sweep();
        $this->now += 30 * 86400 - 1;
        $this->jobs->sweep();
        self::assertSame(PrintStatus::EXPIRED, $this->sell(self::AWSS, 'sale-1042')->state);
        $this->now += 1;
        $this->jobs->sweep();
        self::assertSame(0, $this->made());
    }

    public function testKeysOfPeopleAndOfOtherPluginsAreApart(): void
    {
        $this->allow($this->receipts, ['till', 'other']);
        $row = $this->printers->find(self::BAKERY, $this->receipts) ?? self::fail();
        self::assertIsArray($this->jobs->create(self::BAKERY, self::AWSS, $row, 'receipt', 'sale-1042', 1, ['type' => PageImages::TYPE, 'bytes' => 'WPG1']));
        $this->sell(self::AWSS, 'sale-1042');
        $this->as(self::AWSS, fn (): PrintStatus => $this->till('other')->receipt(self::asks(self::AWSS), self::receipt(), 'sale-1042'));
        self::assertSame(3, $this->made());
    }

    public function testItPrintsWithTheRightsOfWhoAsked(): void
    {
        self::assertSame(PrintRefused::NO_PERMISSION, self::refused(fn (): PrintStatus => $this->sell(self::AHMAD, 'sale-0001')));
        self::assertSame([], $this->choices(self::AHMAD));
        // Nobody signed in: an AI app, an API key, a person somebody else says they are, and no one at all.
        foreach ([self::asks(self::AWSS, Request::ACTOR_AGENT), self::asks(self::AWSS, type: 'api_key'), self::asks(self::AWSS, type: 'mcp')] as $request) {
            self::assertSame(PrintRefused::NOT_THEM, self::refused(fn (): PrintStatus => $this->as(self::AWSS, fn (): PrintStatus => $this->till()->receipt($request, self::receipt(), 'sale-0002'))));
        }
        self::assertSame(PrintRefused::NOT_THEM, self::refused(fn (): PrintStatus => $this->as(self::AHMAD, fn (): PrintStatus => $this->till()->receipt(self::asks(self::AWSS), self::receipt(), 'sale-0002'))));
        self::assertSame(PrintRefused::NOT_THEM, self::refused(fn (): PrintStatus => $this->as(self::AWSS, fn (): PrintStatus => $this->till()->receipt(null, self::receipt(), 'sale-0002'))));
        self::assertSame(0, $this->made());

        // A right taken away while it waits stops it.
        $this->sell(self::AWSS, 'sale-0003');
        $this->pdo->exec('DELETE FROM role_permissions WHERE role_id = ' . self::COUNTER);
        RoleChecker::clearCache();
        self::assertNull($this->jobs->take(self::BAKERY, $this->computer));
        self::assertSame(PrintStatus::CANCELLED, $this->hears(self::AWSS, 'sale-0003')?->state);
    }

    public function testInItsOwnJobItPrintsAsItsOwnRole(): void
    {
        $job = fn (string $slug, string $key): PrintStatus => AuditContext::actingAs(Actor::plugin(self::TILL, $slug), fn (): PrintStatus => $this->till()->receipt(null, self::receipt(), $key));
        self::assertSame(PrintRefused::NO_PRINTER, self::refused(fn (): PrintStatus => $job('till', 'night-0001')), 'its role was not chosen for the printer');
        $this->allow($this->receipts, ['till'], [self::COUNTER, self::TILL_ROLE]);
        self::assertSame(PrintStatus::WAITING, $job('till', 'night-0001')->state);
        self::assertSame(self::TILL, ($this->jobs->take(self::BAKERY, $this->computer) ?? self::fail())['profile_id']);
        self::assertSame(PrintRefused::NOT_THEM, self::refused(fn (): PrintStatus => $job('other', 'night-0002')), 'another plugin\'s account is not its own');
    }

    public function testOnlyThePrintersAnAdminAllowedAndNeverAGuess(): void
    {
        $this->allow($this->receipts, []);
        self::assertSame(PrintRefused::NO_PRINTER, self::refused(fn (): PrintStatus => $this->sell(self::AWSS, 'sale-0001')));
        self::assertSame([], $this->choices(self::AWSS));

        $this->allow($this->receipts, ['till']);
        $kitchen = $this->printer('second', Printers::RECEIPT, 'Kitchen');
        $office = $this->printer('office', Printers::DOCUMENT, 'Office');
        self::assertSame([$this->receipts => 'Counter printer', $kitchen => 'Kitchen'], array_column($this->choices(self::AWSS), 'name', 'id'));
        self::assertSame(PrintRefused::CHOOSE, self::refused(fn (): PrintStatus => $this->sell(self::AWSS, 'sale-0001')));
        self::assertSame(PrintRefused::NO_PRINTER, self::refused(fn (): PrintStatus => $this->sell(self::AWSS, 'sale-0001', printer: $office)));
        self::assertSame('Kitchen', $this->sell(self::AWSS, 'sale-0001', printer: $kitchen)->printer);
        self::assertSame(PrintRefused::KEY_REUSED, self::refused(fn (): PrintStatus => $this->sell(self::AWSS, 'sale-0001', printer: $this->receipts)));

        $this->on = false;
        self::assertSame(PrintRefused::OFF, self::refused(fn (): PrintStatus => $this->sell(self::AWSS, 'sale-0002')));
        \Whity\Core\Plugin\PersonalSwitches::forget($this->pdo, 'till');
        self::assertSame([], ($this->printers->find(self::BAKERY, $kitchen) ?? self::fail())['plugins'], 'a removed plugin leaves no printer to the next of its name');
    }

    public function testWhatIsWrongIsSaidAndLeavesTheKeyUnused(): void
    {
        self::assertSame(PrintRefused::BAD_KEY, self::refused(fn (): PrintStatus => $this->sell(self::AWSS, 'short')));
        self::assertSame(PrintRefused::BAD_KEY, self::refused(fn (): PrintStatus => $this->sell(self::AWSS, 'with a space')));
        self::assertSame(PrintRefused::BAD_CONTENT, self::refused(fn (): PrintStatus => $this->sell(self::AWSS, 'sale-0001', Receipt::make())));
        foreach ([0, 11] as $copies) {
            self::assertSame(PrintRefused::TOO_MANY_COPIES, self::refused(fn (): PrintStatus => $this->sell(self::AWSS, 'sale-0001', copies: $copies)));
        }
        $this->rendererAway = true;
        self::assertSame(PrintRefused::UNAVAILABLE, self::refused(fn (): PrintStatus => $this->sell(self::AWSS, 'sale-0001')));
        $this->rendererAway = false;
        self::assertSame(PrintStatus::WAITING, $this->sell(self::AWSS, 'sale-0001')->state);
        $reason = null;
        for ($i = 0; $i <= RateLimits::printsPerPerson()->limit && $reason !== PrintRefused::TOO_FAST; $i++) {
            try {
                $this->sell(self::AWSS, 'many-000' . $i, copies: 0);
            } catch (PrintRefused $refused) {
                $reason = $refused->reason;
            }
        }
        self::assertSame(PrintRefused::TOO_FAST, $reason);
    }

    public function testLabelsAreCheckedLikeEverybodys(): void
    {
        $label = $this->printer('tsc', Printers::LABEL, 'Shelf labels', ['label' => ['width_mm' => 50, 'height_mm' => 30] + LabelSettings::USUAL, 'max_copies' => 5]);
        $bread = Label::ofSize(50, 30)->text(2, 2, 46, 6, 'Bread')->ean13(2, 10, 30, 14, '4006381333931')->qr(34, 10, 14, 'https://example.com')->fill(2, 26, 46, 0.5)->box(1, 1, 48, 28);
        $print = $this->stick(...);

        foreach (['first', 'pressed again'] as $press) {
            self::assertSame('Shelf labels', $print([$bread, $bread], 'labels-01', 2)->printer, $press);
        }
        self::assertSame(1, $this->made());
        $job = $this->jobs->take(self::BAKERY, $this->computer) ?? self::fail();
        self::assertSame([$label, LabelDocument::TYPE], [$job['printer_id'], $job['document_type']]);

        self::assertSame(PrintRefused::TOO_MANY_COPIES, self::refused(fn (): PrintStatus => $print([$bread, $bread], 'labels-02', 3)), 'six come out, five are allowed');
        self::assertSame(PrintRefused::WRONG_LABEL_SIZE, self::refused(fn (): PrintStatus => $print([Label::ofSize(40, 20)->text(2, 2, 30, 6, 'Bread')], 'labels-02')));
        self::assertSame(PrintRefused::BAD_CONTENT, self::refused(fn (): PrintStatus => $print([$bread, Label::ofSize(40, 20)->text(2, 2, 30, 6, 'Bread')], 'labels-02')));
        self::assertSame(PrintRefused::BAD_CONTENT, self::refused(fn (): PrintStatus => $print([Label::ofSize(50, 30)->ean13(2, 10, 30, 14, '4006381333930')], 'labels-02')), 'a wrong check digit');
        self::assertSame(PrintRefused::BAD_CONTENT, self::refused(fn (): PrintStatus => $print([], 'labels-02')));
    }

    private static function receipt(string $total = '$3.00'): Receipt
    {
        return Receipt::make()->title('Example Bakery')->pair('2 × Bread', $total)->total('Total', $total);
    }

    /** @return list<PrinterChoice> */
    private function choices(int $who): array
    {
        return $this->as($who, fn (): array => $this->till()->printers(self::asks($who), Printing::RECEIPT));
    }

    private function sell(int $who, string $key, ?Receipt $receipt = null, int $copies = 1, ?int $printer = null): PrintStatus
    {
        return $this->as($who, fn (): PrintStatus => $this->till()->receipt(self::asks($who), $receipt ?? self::receipt(), $key, $copies, $printer));
    }

    private function hears(int $who, string $key, string $plugin = 'till', int $workspace = self::BAKERY): ?PrintStatus
    {
        return $this->as($who, fn (): ?PrintStatus => $this->till($plugin, $workspace)->status(self::asks($who), $key));
    }

    /** @param list<Label> $labels */
    private function stick(array $labels, string $key, int $copies = 1): PrintStatus
    {
        return $this->as(self::AWSS, fn (): PrintStatus => $this->till()->labels(self::asks(self::AWSS), $labels, $key, $copies));
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function as(int $who, callable $work): mixed
    {
        return AuditContext::actingAs(Actor::person($who), $work);
    }

    private function till(string $plugin = 'till', int $workspace = self::BAKERY): Printing
    {
        return new HostPrinting($this->prints, $plugin, static fn (): int => $workspace);
    }

    private static function asks(int $who, string $kind = Request::ACTOR_PERSON, string $type = 'access'): Request
    {
        $request = new Request('POST', '/api/till/sales');
        $request->user = (object) ['profile_id' => $who, 'type' => $type];
        $request->setAttribute(Request::ATTR_ACTOR_KIND, $kind);

        return $request;
    }

    /** @param callable(): mixed $work */
    private static function refused(callable $work): string
    {
        try {
            $work();
        } catch (PrintRefused $refused) {
            return $refused->reason;
        }
        self::fail('it was not refused');
    }

    private function made(): int
    {
        $stmt = $this->pdo->query('SELECT COUNT(*) FROM print_jobs');

        return $stmt === false ? -1 : (int) $stmt->fetchColumn();
    }

    /** @param array<string, mixed> $settings */
    private function printer(string $key, string $kind, string $name, array $settings = []): int
    {
        $seen = array_map(static fn (array $p): array => ['key' => $p['system_key'], 'name' => $p['system_name'], 'language' => null, 'kind' => $p['kind']], $this->printers->ofComputer(self::BAKERY, $this->computer));
        $this->printers->report(self::BAKERY, $this->computer, [...$seen, ['key' => $key, 'name' => $key, 'language' => null, 'kind' => $kind]]);
        $made = array_column($this->printers->ofComputer(self::BAKERY, $this->computer), 'id', 'system_key')[$key];
        $this->printers->save(self::BAKERY, $made, self::AWSS, $name, $kind, true, [self::COUNTER], $settings, ['till']);

        return $made;
    }

    /**
     * @param list<string> $plugins
     * @param list<int> $roles
     */
    private function allow(int $printer, array $plugins, array $roles = [self::COUNTER]): void
    {
        $row = $this->printers->find(self::BAKERY, $printer) ?? self::fail();
        $this->printers->save(self::BAKERY, $printer, self::AWSS, $row['name'], $row['kind'], true, $roles, $row['settings'], $plugins);
    }

    private function seed(): void
    {
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Example Cafe', 'example-cafe')");
        foreach ([self::AWSS => 'Awss Haddad', self::AHMAD => 'Ahmad Khalil', self::IBRAHIM => 'Ibrahim Mansour', self::TILL => 'Till'] as $id => $name) {
            $this->pdo->exec(
                "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                 VALUES ({$id}, '{$name}', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
            );
        }
        foreach ([self::COUNTER => 'Counter', 103 => 'Helper', self::TILL_ROLE => 'till-sync'] as $id => $name) {
            $this->pdo->exec("INSERT INTO roles (id, tenant_id, name, description, created_at) VALUES ({$id}, 1, '{$name}', '', CURRENT_TIMESTAMP)");
            if ($id !== 103) {
                $this->pdo->exec("INSERT INTO role_permissions (role_id, permission_id, created_at) SELECT {$id}, id, CURRENT_TIMESTAMP FROM permissions WHERE name = '" . CorePermissions::PRINTERS_PRINT . "'");
            }
        }
        foreach ([[self::AWSS, self::COUNTER, 'active'], [self::IBRAHIM, self::COUNTER, 'active'], [self::AHMAD, 103, 'active'], [self::TILL, self::TILL_ROLE, 'service']] as [$who, $role, $status]) {
            $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES ({$who}, 1, {$role}, '{$status}', 'member', CURRENT_TIMESTAMP)");
        }
        SchemaFromMigrations::syncSequences($this->pdo);
        $clock = fn (): int => $this->now;
        $computers = new PrintComputers($this->pdo, $clock);
        $stmt = $this->pdo->query("INSERT INTO print_computers (tenant_id, name, platform, version, credential_hash, check_number, approved_at, last_seen_at, created_at)
            VALUES (1, 'Counter computer', 'windows', '0.1.0', 'x', '123456', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP) RETURNING id");
        $this->computer = $stmt === false ? 0 : (int) $stmt->fetchColumn();
        self::assertCount(1, $computers->list(self::BAKERY));
    }
}
