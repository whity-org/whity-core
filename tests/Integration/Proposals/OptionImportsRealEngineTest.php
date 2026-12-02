<?php

declare(strict_types=1);

namespace Tests\Integration\Proposals;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Proposals\Catalog;
use Whity\Core\Proposals\OptionImports;
use Whity\Core\Proposals\PriceBook;
use Whity\Core\Proposals\ProposalsRejectedException;

/**
 * Importing proposal options against the real schema (WHIT-1475, design
 * section 44 §4.2): a file makes drafts in new phases, needs may point further
 * down the file, rows are skipped with a reason, a second file changes drafts
 * and never published versions, undo puts everything back and refuses after a
 * change was published, publishing every ready draft in needs order, and
 * tenant isolation.
 */
final class OptionImportsRealEngineTest extends TestCase
{
    private const AMRO = 11;

    private const FILE = "Key,Phase,Phase (Arabic),Name,Arabic name,Includes,Includes (Arabic),Hours,Shared work,Always included,Needs\n"
        . "android,Core platform,المنصة الأساسية,Android app,تطبيق Android,On Google Play,على Google Play,5,,no,\"found, web\"\n"
        . "found,Core platform,المنصة الأساسية,App foundation,أساس التطبيق,Sign-in and settings,الدخول والإعدادات,30,found,yes,\n"
        . "web,Core platform,المنصة الأساسية,Web app,تطبيق الويب,In any browser,في أي متصفح,1:30,,,found\n"
        . "loyalty,Growth,التسويق,Loyalty points,نقاط الولاء,Points and tiers,النقاط والمستويات,12.5,,,\n";

    private PDO $pdo;
    private Catalog $catalog;
    private OptionImports $imports;
    private PriceBook $prices;
    private int $catalogId;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Whity team', 'whity-team'), (2, 'Other team', 'other-team')");
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES
             (11, 'Amro Saleh', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        SchemaFromMigrations::syncSequences($this->pdo);
        $db = new InventoryDb($this->pdo);
        $this->catalog = new Catalog($db, static fn (int $t): string => 'JOD');
        $this->prices = new PriceBook($db);
        $this->imports = new OptionImports($db, $this->catalog);
        $this->catalogId = (int) $this->catalog->createCatalog(1, ['name' => ['en' => 'Apps', 'ar' => 'التطبيقات']], self::AMRO)['id'];
    }

    public function testAFileMakesDraftsInNewPhasesWhateverOrderItsRowsAreIn(): void
    {
        $job = $this->imports->upload(1, self::AMRO, 'options.csv', self::FILE);
        $suggested = array_column(array_filter(array_column($job['columns'], 'suggestion')), 'target');
        self::assertSame(['key', 'group', 'group_ar', 'name', 'name_ar', 'includes', 'includes_ar', 'hours', 'feature', 'always', 'needs'], $suggested);

        $checked = $this->check($job);
        self::assertSame(['create' => 4, 'update' => 0, 'skip' => 0], self::counts($checked));
        self::assertSame([], $this->catalog->catalog(1, $this->catalogId)['options'], 'checking changes nothing');

        $this->imports->run(1, $job['id'], self::AMRO);
        $catalog = $this->catalog->catalog(1, $this->catalogId);
        self::assertSame([['core-platform', true], ['growth', true]], array_map(static fn (array $g): array => [$g['key'], $g['is_phase']], $catalog['groups']));
        self::assertSame('المنصة الأساسية', $catalog['groups'][0]['names']['ar']);
        self::assertCount(4, $catalog['options']);
        self::assertContains('Android app', array_column(array_column($catalog['options'], 'draft'), 'name'), 'the list can name an option never published');
        $drafts = $this->catalog->editable(1, $this->catalogId);
        self::assertSame([90, 750], [$this->draft('web')['default_minutes'], $this->draft('loyalty')['default_minutes']]);
        self::assertTrue($this->draft('found')['always_included']);
        self::assertSame('found', $this->draft('found')['feature_key']);
        self::assertEqualsCanonicalizing(['found', 'web'], array_column($this->draft('android')['requires'], 'key'));
        self::assertNull($drafts['found']['current_version_id'], 'a person publishes');
    }

    public function testPublishingEveryReadyDraftGoesInNeedsOrderAndSaysWhatWaits(): void
    {
        $this->import(self::FILE);
        $this->import("key,phase,name,hours,needs\npush,Growth,Notifications,4,found\n");
        $result = $this->catalog->publishReady(1, $this->catalogId, 'First version', self::AMRO);
        self::assertEqualsCanonicalizing(['found', 'web', 'android', 'loyalty'], array_column($result['published'], 'key'));
        self::assertSame(['push'], array_column($result['waiting'], 'key'));
        self::assertStringContainsString('both English and Arabic', $result['waiting'][0]['reason']);
        self::assertSame([], $this->catalog->publishReady(1, $this->catalogId, '', self::AMRO)['published']);
    }

    public function testAnOptionCannotBePublishedBeforeWhatItNeeds(): void
    {
        $this->import(self::FILE);
        $android = $this->catalog->editable(1, $this->catalogId)['android']['id'];
        try {
            $this->catalog->publish(1, $android, '', self::AMRO);
            self::fail('found is not published');
        } catch (ProposalsRejectedException $e) {
            self::assertSame('needs_unpublished', $e->extra['code'] ?? null);
        }
    }

    public function testRowsThatCannotBeUsedAreSkippedWithTheReason(): void
    {
        $job = $this->imports->upload(1, self::AMRO, 'options.csv', "key,phase,name,hours,fixed price,needs,always included\n"
            . ",Core,No key,1,,,\n"
            . "bad key,Core,Spaces,1,,,\n"
            . "one,Core,One,1,,,\n"
            . "ONE,Core,Again,1,,,\n"
            . "two,Core,,1,,,\n"
            . "three,,Three,1,,,\n"
            . "four,Core,Four,soon,,,\n"
            . "five,Core,Five,1,50,,\n"
            . "six,Core,Six,,50.0005,,\n"
            . "seven,Core,Seven,1,,nowhere,\n"
            . "eight,Core,Eight,1,,seven,\n"
            . "nine,Core,Nine,1,,nine,\n"
            . "ten,Core,Ten,,\"1,250.500\",,maybe\n"
            . "eleven,Core,Eleven,,\"1,250.500\",,\n");
        $checked = $this->check($job);
        $reasons = array_column(array_filter($checked['summary']['rows'], static fn (array $r): bool => $r['action'] === 'skip'), 'reason', 'row');
        self::assertSame(['create' => 2, 'update' => 0, 'skip' => 12], self::counts($checked));
        self::assertSame('No key', $reasons[2]);
        self::assertStringContainsString('no spaces', $reasons[3]);
        self::assertSame('Same key as row 4', $reasons[5]);
        self::assertSame('No name for a new option', $reasons[6]);
        self::assertStringContainsString('phase or heading', $reasons[7]);
        self::assertStringContainsString('"soon"', $reasons[8]);
        self::assertStringContainsString('not both', $reasons[9]);
        self::assertStringContainsString('JOD', $reasons[10]);
        self::assertStringContainsString('"nowhere"', $reasons[11]);
        self::assertStringContainsString('"seven"', $reasons[12], 'a row that needs a skipped row is skipped too');
        self::assertStringContainsString('itself', $reasons[13]);
        self::assertStringContainsString('yes or no', $reasons[14]);

        $csv = $this->imports->skippedCsv(1, $job['id']);
        self::assertStringContainsString('Same key as row 4', $csv);

        $this->imports->run(1, $job['id'], self::AMRO);
        $eleven = $this->draft('eleven');
        self::assertSame(['fixed', 1250500], [$eleven['pricing'], $eleven['fixed_price_minor']]);
    }

    public function testASecondFileChangesDraftsAndNeverAPublishedVersion(): void
    {
        $this->import(self::FILE);
        $server = $this->prices->create(1, ['provider' => 'Hostinger', 'item' => 'KVM 2 server', 'currency' => 'USD'], self::AMRO);
        $found = $this->catalog->editable(1, $this->catalogId)['found']['id'];
        $this->catalog->saveDraft(1, $found, ['costs' => [['price_entry_id' => $server['id']]]], self::AMRO);
        $this->catalog->publishReady(1, $this->catalogId, '', self::AMRO);

        $job = $this->import("key,phase,hours,arabic name\nfound,Growth,35,\nweb,Core platform,1:30,تطبيق الويب\nloyalty,,12.5,نقاط وولاء\n");
        self::assertSame(['create' => 0, 'update' => 2, 'skip' => 1], self::counts($job));
        self::assertSame('Already up to date', $job['summary']['rows'][1]['reason'] ?? null);

        $option = $this->catalog->option(1, $found);
        self::assertSame([1800, 2100], [$option['current']['default_minutes'], $option['draft']['default_minutes']]);
        self::assertSame('App foundation', $option['draft']['names']['en'], 'a blank or missing cell keeps what was there');
        self::assertCount(1, $option['draft']['costs']);
        self::assertSame('growth', $this->groupKey($option['group_id']));

        $this->imports->undo(1, $job['id'], self::AMRO);
        $back = $this->catalog->option(1, $found);
        self::assertNull($back['draft']);
        self::assertSame('core-platform', $this->groupKey($back['group_id']));
        self::assertSame('undone', $this->imports->show(1, $job['id'])['status']);
    }

    public function testUndoPutsBackAnEarlierDraft(): void
    {
        $this->import(self::FILE);
        $job = $this->import("key,hours\nweb,9\n");
        self::assertSame(540, $this->draft('web')['default_minutes']);
        $this->imports->undo(1, $job['id'], self::AMRO);
        $web = $this->draft('web');
        self::assertSame(90, $web['default_minutes']);
        self::assertSame(['found'], array_column($web['requires'], 'key'));
    }

    public function testUndoRemovesWhatItMadeAndRefusesOnceAChangeWasPublished(): void
    {
        $first = $this->import(self::FILE);
        $this->catalog->publishReady(1, $this->catalogId, '', self::AMRO);
        $second = $this->import("key,phase,name,hours\nfound,,,40\nextra,Later,Extra,2\n");
        $this->catalog->publish(1, $this->catalog->editable(1, $this->catalogId)['found']['id'], '', self::AMRO);
        try {
            $this->imports->undo(1, $second['id'], self::AMRO);
            self::fail('a published change stays');
        } catch (ProposalsRejectedException $e) {
            self::assertSame(409, $e->status);
        }
        self::assertArrayHasKey('extra', $this->catalog->editable(1, $this->catalogId), 'nothing was half undone');

        // The first import's options were published, so they are archived, not removed.
        $this->imports->undo(1, $first['id'], self::AMRO);
        self::assertTrue($this->catalog->editable(1, $this->catalogId)['web']['archived']);

        $third = $this->import("key,phase,name,hours\nfresh,Fresh phase,Fresh,2\n");
        $this->imports->undo(1, $third['id'], self::AMRO);
        self::assertArrayNotHasKey('fresh', $this->catalog->editable(1, $this->catalogId));
        self::assertNotContains('fresh-phase', array_column($this->catalog->catalog(1, $this->catalogId, true)['groups'], 'key'));
    }

    public function testTheCatalogCanBeNamedInTheRowAndMustBeKnown(): void
    {
        $sites = $this->catalog->createCatalog(1, ['name' => 'Websites'], self::AMRO);
        $job = $this->imports->upload(1, self::AMRO, 'options.csv', "catalog,key,phase,name,hours\nWebsites,blog,Site,Blog,3\nالتطبيقات,ios,Core,iOS app,5\nNowhere,x,Core,X,1\n");
        $checked = $this->check($job, null);
        self::assertSame(['create' => 2, 'update' => 0, 'skip' => 1], self::counts($checked));
        $this->imports->run(1, $job['id'], self::AMRO);
        self::assertSame(['blog'], array_keys($this->catalog->editable(1, (int) $sites['id'])));
        self::assertSame(['ios'], array_keys($this->catalog->editable(1, $this->catalogId)));

        $noCatalog = $this->imports->upload(1, self::AMRO, 'options.csv', "key,name\nx,X\n");
        try {
            $this->check($noCatalog, null);
            self::fail('a catalog is needed');
        } catch (ProposalsRejectedException $e) {
            self::assertSame('catalog_id', $e->extra['field'] ?? null);
        }
    }

    public function testAnotherWorkspacesImportsAndCatalogsAreOutOfReach(): void
    {
        $job = $this->imports->upload(1, self::AMRO, 'options.csv', self::FILE);
        foreach ([fn () => $this->imports->show(2, $job['id']), fn () => $this->imports->run(2, $job['id'], self::AMRO), fn () => $this->imports->undo(2, $job['id'], self::AMRO), fn () => $this->catalog->publishReady(2, $this->catalogId, '', self::AMRO)] as $work) {
            try {
                $work();
                self::fail('another workspace');
            } catch (ProposalsRejectedException $e) {
                self::assertSame(404, $e->status);
            }
        }
        $theirs = $this->imports->upload(2, self::AMRO, 'options.csv', self::FILE);
        try {
            $this->imports->check(2, $theirs['id'], ['mapping' => ['0' => 'key'], 'catalog_id' => $this->catalogId]);
            self::fail('another workspace\'s catalog');
        } catch (ProposalsRejectedException $e) {
            self::assertSame('catalog_id', $e->extra['field'] ?? null);
        }
        self::assertSame([], $this->imports->recent(2)[0]['summary'] ?? []);
    }

    /** @return array<string, mixed> the import, run */
    private function import(string $csv): array
    {
        $job = $this->imports->upload(1, self::AMRO, 'options.csv', $csv);
        $this->check($job);

        return $this->imports->run(1, $job['id'], self::AMRO);
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private function check(array $job, ?int $catalogId = -1): array
    {
        $mapping = [];
        foreach ($job['columns'] as $column) {
            if ($column['suggestion'] !== null) {
                $mapping[(string) $column['index']] = $column['suggestion']['target'];
            }
        }

        return $this->imports->check(1, $job['id'], ['mapping' => $mapping, 'catalog_id' => $catalogId === -1 ? $this->catalogId : $catalogId]);
    }

    /**
     * @param array<string, mixed> $job
     * @return array{create: int, update: int, skip: int}
     */
    private static function counts(array $job): array
    {
        return ['create' => $job['summary']['create'], 'update' => $job['summary']['update'], 'skip' => $job['summary']['skip']];
    }

    /** @return array<string, mixed> */
    private function draft(string $key): array
    {
        $draft = $this->catalog->editable(1, $this->catalogId)[$key]['draft'] ?? null;
        self::assertIsArray($draft, $key . ' has a draft');

        return $draft;
    }

    private function groupKey(int $id): string
    {
        foreach ($this->catalog->catalog(1, $this->catalogId, true)['groups'] as $group) {
            if ($group['id'] === $id) {
                return $group['key'];
            }
        }

        return '';
    }
}
