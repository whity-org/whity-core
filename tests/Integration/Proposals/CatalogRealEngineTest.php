<?php

declare(strict_types=1);

namespace Tests\Integration\Proposals;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Proposals\Catalog;
use Whity\Core\Proposals\Host\HostProposalsCatalog;
use Whity\Core\Proposals\PriceBook;
use Whity\Core\Proposals\ProposalsRejectedException;
use Whity\Sdk\Hooks\Events;
use Whity\Sdk\Proposals\ProposalsRejected;

/**
 * The proposal catalog and price book against the real schema (WHIT-1472,
 * design section 44 §4, §9, PQ.3-PQ.5, PQ.15-PQ.17): catalogs and their
 * rules, phases, options as drafts then frozen published versions, needs and
 * either-or links, publishing only in both languages and without a needs
 * circle, templates, provider prices with their checks, stale and missing
 * prices, the plugin host service and tenant isolation.
 *
 * The Whity team builds its app catalog for customers like Example Bakery.
 */
final class CatalogRealEngineTest extends TestCase
{
    private const AMRO = 11;

    private PDO $pdo;
    private Catalog $catalog;
    private PriceBook $prices;
    /** @var list<array{string, array<string, mixed>}> */
    private array $events = [];

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Whity team', 'whity-team'), (2, 'Other team', 'other-team')");
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES
             (11, 'Amro Saleh', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        SchemaFromMigrations::syncSequences($this->pdo);
        $hooks = new HookManager();
        foreach ([Events::PROPOSALS_OPTION_PUBLISHED, Events::PROPOSALS_PRICE_CHECKED] as $event) {
            $hooks->listen($event, function (array $data) use ($event): array {
                $this->events[] = [$event, $data];

                return $data;
            });
        }
        $db = new InventoryDb($this->pdo);
        $clock = static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-12-02 09:00:00', new \DateTimeZone('UTC'));
        $this->catalog = new Catalog($db, static fn (int $t): string => 'JOD', $hooks, $clock);
        $this->prices = new PriceBook($db, $hooks, $clock);
    }

    public function testACatalogKeepsItsRulesAndCurrency(): void
    {
        $catalog = $this->catalog->createCatalog(1, ['name' => ['en' => 'Apps', 'ar' => 'التطبيقات'], 'round_to_minor' => 5000, 'care_bp' => 2000], self::AMRO);
        self::assertSame('JOD', $catalog['currency']);
        self::assertSame(5000, $catalog['round_to_minor']);
        self::assertSame(4000, $catalog['reuse_share_bp']);
        self::assertSame(6000, $catalog['credit_cap_bp']);
        self::assertSame(2000, $catalog['care_bp']);
        self::assertSame([], $catalog['options']);

        $changed = $this->catalog->updateCatalog(1, $catalog['id'], ['credit_cap_bp' => 5000, 'care_bp' => null]);
        self::assertSame(5000, $changed['credit_cap_bp']);
        self::assertNull($changed['care_bp']);
        $this->assertRejected('currency', fn () => $this->catalog->updateCatalog(1, $catalog['id'], ['currency' => 'USD']));
        $this->assertRejected('reuse_share_bp', fn () => $this->catalog->updateCatalog(1, $catalog['id'], ['reuse_share_bp' => 10001]));
        $this->assertRejected('currency', fn () => $this->catalog->createCatalog(1, ['name' => 'Bad', 'currency' => 'jod'], self::AMRO));

        $this->catalog->updateCatalog(1, $catalog['id'], ['archived' => true]);
        self::assertSame([], $this->catalog->catalogs(1));
        self::assertCount(1, $this->catalog->catalogs(1, true));
    }

    public function testAnOptionIsADraftUntilPublishedAndThenNeverChanges(): void
    {
        [$catalogId, $core] = $this->catalogWithPhase();
        $option = $this->catalog->createOption(1, $catalogId, $this->foundation($core), self::AMRO);
        self::assertNull($option['current']);
        self::assertSame(1, $option['draft']['version']);
        self::assertNull($option['draft']['published_at']);

        $published = $this->catalog->publish(1, $option['id'], 'First version', self::AMRO);
        self::assertNull($published['draft']);
        self::assertSame(1, $published['current']['version']);
        self::assertSame(1800, $published['current']['default_minutes']);
        self::assertSame('First version', $published['current']['note']);
        self::assertSame(Events::PROPOSALS_OPTION_PUBLISHED, $this->events[0][0]);
        self::assertSame('found', $this->events[0][1]['key']);

        // The published row can't be changed, even directly.
        $versionId = $published['current']['id'];
        try {
            $this->pdo->exec('UPDATE prop_option_versions SET default_minutes = 1 WHERE id = ' . (int) $versionId);
            self::fail('a published version never changes');
        } catch (\PDOException $e) {
            self::assertStringContainsString('never changes', $e->getMessage());
        }

        // A change is a new draft from the current version; publishing it makes version 2.
        $draft = $this->catalog->saveDraft(1, $option['id'], ['default_minutes' => 2100], self::AMRO);
        self::assertSame(2, $draft['draft']['version']);
        self::assertEquals(['en' => 'App foundation', 'ar' => 'أساس التطبيق'], $draft['draft']['names'], 'the draft starts from the current version');
        self::assertSame(1800, $draft['current']['default_minutes']);
        $two = $this->catalog->publish(1, $option['id'], 'Calibrated from 5 projects', self::AMRO);
        self::assertSame(2, $two['current']['version']);
        self::assertSame([2, 1], array_column($two['versions'], 'version'));
        self::assertSame(1800, $this->catalog->version(1, $versionId)['default_minutes'], 'version 1 is as it was');

        $this->catalog->saveDraft(1, $option['id'], ['default_minutes' => 60], self::AMRO);
        $this->catalog->discardDraft(1, $option['id']);
        self::assertNull($this->catalog->option(1, $option['id'])['draft']);
    }

    public function testPublishingNeedsBothLanguagesAndItsHours(): void
    {
        [$catalogId, $core] = $this->catalogWithPhase();
        $option = $this->catalog->createOption(1, $catalogId, ['key' => 'web', 'group_id' => $core, 'name' => 'Web app', 'includes' => 'The app in any browser', 'default_minutes' => 240], self::AMRO);
        try {
            $this->catalog->publish(1, $option['id'], '', self::AMRO);
            self::fail('Arabic is needed');
        } catch (ProposalsRejectedException $e) {
            self::assertSame('needs_both_languages', $e->extra['code'] ?? null);
            self::assertSame(['name', 'includes'], $e->extra['fields'] ?? null);
        }
        $this->catalog->saveDraft(1, $option['id'], [
            'name' => ['en' => 'Web app', 'ar' => 'تطبيق الويب'],
            'includes' => ['en' => 'The app in any browser', 'ar' => 'التطبيق في أي متصفح'],
            'default_minutes' => 0,
        ], self::AMRO);
        $this->assertRejected('default_minutes', fn () => $this->catalog->publish(1, $option['id'], '', self::AMRO));
        $this->catalog->saveDraft(1, $option['id'], ['pricing' => 'fixed'], self::AMRO);
        $this->assertRejected('fixed_price_minor', fn () => $this->catalog->publish(1, $option['id'], '', self::AMRO));
        $this->catalog->saveDraft(1, $option['id'], ['fixed_price_minor' => 50000], self::AMRO);
        self::assertSame(50000, $this->catalog->publish(1, $option['id'], '', self::AMRO)['current']['fixed_price_minor']);
    }

    public function testNeedsAndEitherOrLinksAndNoCircle(): void
    {
        [$catalogId, $core] = $this->catalogWithPhase();
        $found = $this->catalog->createOption(1, $catalogId, $this->foundation($core), self::AMRO);
        $this->catalog->publish(1, $found['id'], '', self::AMRO);
        $android = $this->catalog->createOption(1, $catalogId, $this->bilingual('android', $core, 'Android app', 'تطبيق Android', 300) + ['requires' => [$found['id']]], self::AMRO);
        $published = $this->catalog->publish(1, $android['id'], '', self::AMRO);
        self::assertSame([['option_id' => $found['id'], 'key' => 'found']], $published['current']['requires']);

        // The foundation can't come to need Android: Android needs it.
        $this->catalog->saveDraft(1, $found['id'], ['requires' => [$android['id']]], self::AMRO);
        try {
            $this->catalog->publish(1, $found['id'], '', self::AMRO);
            self::fail('needs in a circle');
        } catch (ProposalsRejectedException $e) {
            self::assertSame('cycle', $e->extra['code'] ?? null);
        }
        $this->catalog->saveDraft(1, $found['id'], ['requires' => []], self::AMRO);

        $manual = $this->catalog->createOption(1, $catalogId, $this->bilingual('menu', $core, 'Menu editor', 'محرر القائمة', 300), self::AMRO);
        $pos = $this->catalog->createOption(1, $catalogId, $this->bilingual('pos', $core, 'POS link', 'ربط نقطة البيع', 600) + ['replaces' => [$manual['id']]], self::AMRO);
        self::assertSame('menu', $pos['draft']['replaces'][0]['key']);
        $this->assertRejected('requires', fn () => $this->catalog->saveDraft(1, $pos['id'], ['requires' => [$pos['id']]], self::AMRO));

        $other = $this->catalog->createCatalog(1, ['name' => 'Websites'], self::AMRO);
        $otherGroup = $this->catalog->createGroup(1, $other['id'], ['key' => 'site', 'name' => 'Site']);
        $this->assertRejected('requires', fn () => $this->catalog->createOption(1, $other['id'], $this->bilingual('blog', $otherGroup['id'], 'Blog', 'مدونة', 60) + ['requires' => [$found['id']]], self::AMRO));
    }

    public function testKeysAreStableAndOnePerCatalog(): void
    {
        [$catalogId, $core] = $this->catalogWithPhase();
        $this->catalog->createOption(1, $catalogId, $this->foundation($core), self::AMRO);
        try {
            $this->catalog->createOption(1, $catalogId, $this->foundation($core), self::AMRO);
            self::fail('a key is used once');
        } catch (ProposalsRejectedException $e) {
            self::assertSame(409, $e->status);
        }
        $this->assertRejected('key', fn () => $this->catalog->createOption(1, $catalogId, ['key' => 'Bad Key', 'group_id' => $core, 'name' => 'x'], self::AMRO));
        $this->assertRejected('group_id', fn () => $this->catalog->createOption(1, $catalogId, ['key' => 'lost', 'group_id' => 999, 'name' => 'x'], self::AMRO));
        $group = $this->catalog->catalog(1, $catalogId)['groups'][0];
        self::assertTrue($group['is_phase']);
        try {
            $this->catalog->updateGroup(1, $core, ['archived' => true]);
            self::fail('a group with options stays');
        } catch (ProposalsRejectedException $e) {
            self::assertSame('in_use', $e->extra['code'] ?? null);
        }
    }

    public function testTemplatesPickOptionsByKey(): void
    {
        [$catalogId, $core] = $this->catalogWithPhase();
        $this->catalog->createOption(1, $catalogId, $this->foundation($core), self::AMRO);
        $template = $this->catalog->createTemplate(1, $catalogId, [
            'name' => ['en' => 'Ordering app', 'ar' => 'تطبيق طلبات'],
            'picks' => [['key' => 'found'], ['key' => 'found', 'minutes' => 2400]],
            'payment_terms' => ['en' => '50% on accepting a phase, 50% on its delivery', 'ar' => '50% عند قبول المرحلة و50% عند تسليمها'],
        ], self::AMRO);
        self::assertSame(10, $template['valid_days']);
        self::assertSame([['key' => 'found', 'minutes' => null], ['key' => 'found', 'minutes' => 2400]], $template['picks']);
        $this->assertRejected('picks', fn () => $this->catalog->createTemplate(1, $catalogId, ['name' => 'Bad', 'picks' => [['key' => 'nothing']]], self::AMRO));
        $this->assertRejected('valid_days', fn () => $this->catalog->updateTemplate(1, $template['id'], ['valid_days' => 0]));
        self::assertSame(30, $this->catalog->updateTemplate(1, $template['id'], ['valid_days' => 30])['valid_days']);
        self::assertCount(1, $this->catalog->catalog(1, $catalogId)['templates']);
    }

    public function testProviderPricesKeepTheirChecksAndShowStaleAndMissing(): void
    {
        $server = $this->prices->create(1, [
            'provider' => 'Hostinger', 'item' => ['en' => 'KVM 2 server', 'ar' => 'خادم KVM 2'], 'unit' => 'month', 'price_minor' => 899, 'currency' => 'USD',
            'intro_months' => 24, 'renewal_price_minor' => 1299, 'tier_group' => 'kvm', 'capacity' => 8, 'capacity_unit' => 'GB RAM',
            'source_url' => 'https://www.hostinger.com/vps-hosting', 'checked_on' => '2026-12-01',
        ], self::AMRO);
        self::assertFalse($server['stale']);
        self::assertFalse($server['missing_price']);
        self::assertSame(1, $server['checked_days_ago']);

        $sms = $this->prices->create(1, ['provider' => 'An SMS gateway', 'item' => 'Text messages', 'unit' => 'per_1000', 'currency' => 'JOD'], self::AMRO);
        self::assertTrue($sms['missing_price'], 'a price not known yet is missing, never guessed');
        self::assertTrue($sms['stale']);

        $old = $this->prices->create(1, ['provider' => 'Google', 'item' => 'Maps', 'unit' => 'per_1000', 'price_minor' => 700, 'currency' => 'USD', 'free_quantity' => 10000, 'free_unit' => 'map loads', 'checked_on' => '2026-08-01'], self::AMRO);
        self::assertTrue($old['stale']);

        $list = $this->prices->list(1);
        self::assertSame(2, $list['stale']);
        self::assertSame(1, $list['missing']);
        self::assertCount(2, $this->prices->list(1, ['stale' => true])['data']);
        self::assertCount(1, $this->prices->list(1, ['q' => 'kvm'])['data']);

        $checked = $this->prices->update(1, $old['id'], ['price_minor' => 500, 'checked_on' => '2026-12-02', 'source_url' => 'https://mapsplatform.google.com/pricing/'], self::AMRO);
        self::assertFalse($checked['stale']);
        $checks = $this->prices->checks(1, $old['id']);
        self::assertCount(2, $checks);
        self::assertSame(700, $checks[0]['old_price_minor']);
        self::assertSame(500, $checks[0]['new_price_minor']);
        self::assertSame('Amro Saleh', $checks[0]['checked_by_name']);
        // A note alone is not a check.
        $this->prices->update(1, $old['id'], ['note' => 'Billed per map load in a browser only'], self::AMRO);
        self::assertCount(2, $this->prices->checks(1, $old['id']));
        self::assertCount(4, array_filter($this->events, static fn (array $e): bool => $e[0] === Events::PROPOSALS_PRICE_CHECKED));

        try {
            $this->pdo->exec('DELETE FROM prop_price_checks WHERE entry_id = ' . (int) $old['id']);
            self::fail('checks are append-only');
        } catch (\PDOException $e) {
            self::assertStringContainsString('append-only', $e->getMessage());
        }
        $this->assertRejected('source_url', fn () => $this->prices->update(1, $old['id'], ['source_url' => 'not a link'], self::AMRO));
        $this->assertRejected('checked_on', fn () => $this->prices->update(1, $old['id'], ['checked_on' => '2027-01-01'], self::AMRO));
        $this->assertRejected('unit', fn () => $this->prices->create(1, ['provider' => 'X', 'item' => 'Y', 'unit' => 'week', 'currency' => 'USD'], self::AMRO));
    }

    public function testAnOptionsRunningCostsComeFromThePriceBook(): void
    {
        [$catalogId, $core] = $this->catalogWithPhase();
        $server = $this->prices->create(1, ['provider' => 'Hostinger', 'item' => 'KVM 2 server', 'unit' => 'month', 'price_minor' => 899, 'currency' => 'USD', 'checked_on' => '2026-12-01'], self::AMRO);
        $option = $this->catalog->createOption(1, $catalogId, $this->foundation($core) + ['costs' => [['price_entry_id' => $server['id'], 'quantity_note' => ['en' => 'One server', 'ar' => 'خادم واحد']]]], self::AMRO);
        $published = $this->catalog->publish(1, $option['id'], '', self::AMRO);
        self::assertEquals([['price_entry_id' => $server['id'], 'provider' => 'Hostinger', 'item' => 'KVM 2 server', 'quantity' => 1, 'quantity_note' => ['en' => 'One server', 'ar' => 'خادم واحد']]], $published['current']['costs']);
        self::assertSame(1, $this->prices->get(1, $server['id'])['used_by']);
        $this->assertRejected('costs', fn () => $this->catalog->saveDraft(1, $option['id'], ['costs' => [['price_entry_id' => 999]]], self::AMRO));
        $this->assertRejected('currency', fn () => $this->prices->update(1, $server['id'], ['currency' => 'EUR'], self::AMRO));
    }

    public function testPluginsReadTheCatalogAndPricesOfTheirWorkspace(): void
    {
        [$catalogId, $core] = $this->catalogWithPhase();
        $option = $this->catalog->createOption(1, $catalogId, $this->foundation($core), self::AMRO);
        $version = $this->catalog->publish(1, $option['id'], '', self::AMRO)['current']['id'];
        $this->prices->create(1, ['provider' => 'Hostinger', 'item' => 'KVM 2 server', 'currency' => 'USD'], self::AMRO);
        $host = new HostProposalsCatalog($this->catalog, $this->prices, static fn (): int => 1);
        self::assertCount(1, $host->catalogs());
        self::assertSame('found', $host->catalog($catalogId)['options'][0]['key']);
        self::assertSame(1800, $host->version($version)['default_minutes']);
        self::assertCount(1, $host->entries());

        $elsewhere = new HostProposalsCatalog($this->catalog, $this->prices, static fn (): int => 2);
        try {
            $elsewhere->catalog($catalogId);
            self::fail('another workspace');
        } catch (ProposalsRejected $e) {
            self::assertSame(ProposalsRejected::NOT_FOUND, $e->reason);
        }
        self::assertSame([], $elsewhere->entries());
        $nowhere = new HostProposalsCatalog($this->catalog, $this->prices, static fn () => null);
        try {
            $nowhere->catalogs();
            self::fail('no workspace');
        } catch (ProposalsRejected $e) {
            self::assertSame(ProposalsRejected::NO_WORKSPACE, $e->reason);
        }
    }

    public function testAnotherWorkspacesCatalogIsOutOfReach(): void
    {
        [$catalogId, $core] = $this->catalogWithPhase();
        $option = $this->catalog->createOption(1, $catalogId, $this->foundation($core), self::AMRO);
        $entry = $this->prices->create(1, ['provider' => 'Hostinger', 'item' => 'KVM 2 server', 'currency' => 'USD'], self::AMRO);
        foreach ([
            fn () => $this->catalog->catalog(2, $catalogId),
            fn () => $this->catalog->option(2, $option['id']),
            fn () => $this->catalog->publish(2, $option['id'], '', self::AMRO),
            fn () => $this->catalog->createGroup(2, $catalogId, ['key' => 'x', 'name' => 'X']),
            fn () => $this->prices->get(2, $entry['id']),
            fn () => $this->prices->update(2, $entry['id'], ['price_minor' => 1], self::AMRO),
        ] as $work) {
            try {
                $work();
                self::fail('another workspace');
            } catch (ProposalsRejectedException $e) {
                self::assertSame(404, $e->status);
            }
        }
        $other = $this->catalog->createCatalog(2, ['name' => 'Theirs'], self::AMRO);
        $group = $this->catalog->createGroup(2, $other['id'], ['key' => 'core', 'name' => 'Core']);
        $this->assertRejected('costs', fn () => $this->catalog->createOption(2, $other['id'], $this->foundation($group['id']) + ['costs' => [['price_entry_id' => $entry['id']]]], self::AMRO));
    }

    /** @return array{0: int, 1: int} the catalog and its Core phase */
    private function catalogWithPhase(): array
    {
        $catalog = $this->catalog->createCatalog(1, ['name' => ['en' => 'Apps', 'ar' => 'التطبيقات'], 'round_to_minor' => 5000], self::AMRO);
        $group = $this->catalog->createGroup(1, $catalog['id'], ['key' => 'core', 'name' => ['en' => 'Core platform', 'ar' => 'المنصة الأساسية'], 'is_phase' => true]);

        return [(int) $catalog['id'], (int) $group['id']];
    }

    /** @return array<string, mixed> */
    private function foundation(int $group): array
    {
        return [
            'key' => 'found',
            'group_id' => $group,
            'name' => ['en' => 'App foundation', 'ar' => 'أساس التطبيق'],
            'includes' => ['en' => 'Sign-in, Arabic and English, your look and colours', 'ar' => 'تسجيل الدخول، والعربية والإنجليزية، وشكلك وألوانك'],
            'limits' => ['en' => 'One brand and one look; content is supplied by you', 'ar' => 'هوية وشكل واحد؛ المحتوى من عندك'],
            'default_minutes' => 1800,
            'feature_key' => 'found',
            'always_included' => true,
        ];
    }

    /** @return array<string, mixed> */
    private function bilingual(string $key, int $group, string $en, string $ar, int $minutes): array
    {
        return ['key' => $key, 'group_id' => $group, 'name' => ['en' => $en, 'ar' => $ar], 'default_minutes' => $minutes];
    }

    private function assertRejected(string $field, \Closure $work): void
    {
        try {
            $work();
            self::fail('refused: ' . $field);
        } catch (ProposalsRejectedException $e) {
            self::assertSame($field, $e->extra['field'] ?? null, $e->clientMessage);
        }
    }
}
