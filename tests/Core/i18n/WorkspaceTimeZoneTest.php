<?php

declare(strict_types=1);

namespace Tests\Core\i18n;

use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\i18n\HostWorkspaceDates;
use Whity\Core\i18n\WorkspaceCountry;
use Whity\Core\i18n\WorkspaceTimeZone;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Tenant\TenantContext;

/** A plugin reads the workspace's time zone and today's date (SDK 1.273, WHIT-1951). */
final class WorkspaceTimeZoneTest extends TestCase
{
    private SettingsService $settings;

    protected function setUp(): void
    {
        TenantContext::reset();
        $pdo = SchemaFromMigrations::make();
        $pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (71, 'Example Bakery', 'example-bakery'), (72, 'Example Cafe', 'example-cafe'), (73, 'Example Shop', 'example-shop')");
        $this->settings = new SettingsService(new GlobalSettingsRepository($pdo), new TenantSettingsRepository($pdo));
        $this->settings->setTenant(71, SettingsRegistry::TIMEZONE, 'Asia/Amman');
        $this->settings->setTenant(72, SettingsRegistry::TIMEZONE, 'Europe/Berlin');
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    /** A fixed clock, in UTC. */
    private function at(string $utc): HostWorkspaceDates
    {
        return new HostWorkspaceDates(
            new WorkspaceCountry($this->settings),
            new WorkspaceTimeZone($this->settings),
            static fn (): \DateTimeImmutable => new \DateTimeImmutable($utc, new \DateTimeZone('UTC')),
        );
    }

    private function in(int $workspace): void
    {
        TenantContext::reset();
        TenantContext::setTenantId($workspace);
    }

    public function testHalfPastMidnightInAmmanIsAlreadyTheNewDay(): void
    {
        $this->in(71);
        // 21:30 UTC on the 14th is 00:30 on the 15th in Amman (UTC+3).
        $today = $this->at('2026-03-14 21:30:00')->today();

        self::assertSame('2026-03-15', $today->format('Y-m-d'));
        self::assertSame('00:00:00', $today->format('H:i:s'));
        self::assertSame('Asia/Amman', $today->getTimezone()->getName());
        self::assertSame('Asia/Amman', $this->at('2026-03-14 21:30:00')->timeZone());
    }

    public function testLateOnTheLastEveningOfTheYearAmmanIsInTheNewYearBeforeUtc(): void
    {
        // 22:15 UTC on 31 December is 01:15 on 1 January in Amman.
        $dates = $this->at('2026-12-31 22:15:00');

        $this->in(71);
        self::assertSame('2027-01-01', $dates->today()->format('Y-m-d'));

        $this->in(73);
        self::assertSame('2026-12-31', $dates->today()->format('Y-m-d'), 'a workspace on UTC is still in the old year');

        // 20:59 UTC is 23:59 in Amman: still the last day there too.
        $this->in(71);
        self::assertSame('2026-12-31', $this->at('2026-12-31 20:59:00')->today()->format('Y-m-d'));
    }

    public function testAZoneWithSummerTimeKeepsTheRightDayAcrossTheChange(): void
    {
        $this->in(72);
        // Berlin moves to summer time at 01:00 UTC on 29 March 2026.
        // 22:30 UTC on the 28th is 23:30 winter time: still the 28th.
        self::assertSame('2026-03-28', $this->at('2026-03-28 22:30:00')->today()->format('Y-m-d'));
        // 23:30 UTC is 00:30 on the 29th, still winter time.
        $today = $this->at('2026-03-28 23:30:00')->today();
        self::assertSame('2026-03-29', $today->format('Y-m-d'));
        self::assertSame('+01:00', $today->format('P'), 'midnight on the day of the change is still winter time');
        // 22:30 UTC on the 29th is 00:30 on the 30th in summer time (UTC+2).
        $next = $this->at('2026-03-29 22:30:00')->today();
        self::assertSame('2026-03-30', $next->format('Y-m-d'));
        self::assertSame('+02:00', $next->format('P'));
        // Back to winter time on 25 October: 22:30 UTC on the 24th is 00:30 on the 25th.
        self::assertSame('2026-10-25', $this->at('2026-10-24 22:30:00')->today()->format('Y-m-d'));
        self::assertSame('Europe/Berlin', $this->at('2026-10-24 22:30:00')->timeZone());
    }

    public function testWhereTheClocksJumpAtMidnightTheDayStartsAtTheFirstHourItHas(): void
    {
        $this->settings->setTenant(73, SettingsRegistry::TIMEZONE, 'America/Santiago');
        $this->in(73);
        // Santiago springs forward at 00:00 on 6 September 2026: 00:00 to 00:59 never happen.
        // 05:30 UTC is 02:30 summer time (UTC-3) that day.
        $today = $this->at('2026-09-06 05:30:00')->today();

        self::assertSame('2026-09-06', $today->format('Y-m-d'), 'the date is still right');
        self::assertSame('01:00', $today->format('H:i'), 'the first moment of the day');
        self::assertSame('2026-09-06 04:00:00', $today->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
    }

    public function testAWorkspaceWithNoZoneGetsTheInstallationsElseUtc(): void
    {
        $dates = $this->at('2026-06-01 22:30:00');

        $this->in(73);
        self::assertSame(WorkspaceTimeZone::FALLBACK, $dates->timeZone());
        self::assertSame('UTC', $dates->timeZone());
        self::assertSame('2026-06-01', $dates->today()->format('Y-m-d'));

        TenantContext::reset();
        self::assertSame('UTC', $dates->timeZone(), 'outside a workspace it answers for the installation');

        $this->settings->setGlobal(SettingsRegistry::TIMEZONE, 'Asia/Amman');
        $this->in(73);
        self::assertSame('Asia/Amman', $dates->timeZone(), 'the installation\'s zone comes before UTC');
        self::assertSame('2026-06-02', $dates->today()->format('Y-m-d'));
        $this->in(72);
        self::assertSame('Europe/Berlin', $dates->timeZone(), 'a workspace\'s own zone comes first');
    }

    public function testTheSameFallbackAsTheTemplateEngine(): void
    {
        self::assertSame('UTC', WorkspaceTimeZone::of([]));
        self::assertSame('UTC', WorkspaceTimeZone::of([SettingsRegistry::TIMEZONE => '']));
        self::assertSame('UTC', WorkspaceTimeZone::of([SettingsRegistry::TIMEZONE => 'Not/AZone']));
        self::assertSame('UTC', WorkspaceTimeZone::of([SettingsRegistry::TIMEZONE => 42]));
        self::assertSame('Asia/Amman', WorkspaceTimeZone::of([SettingsRegistry::TIMEZONE => 'Asia/Amman']));
        self::assertSame('UTC', WorkspaceTimeZone::of([SettingsRegistry::TIMEZONE => ' Asia/Amman ']), 'like the template engine, no trimming');
        self::assertSame('UTC', (new WorkspaceTimeZone(null))->name(71));
    }

    public function testTwoWorkspacesInOneWorkerEachGetTheirOwnDay(): void
    {
        // One service, as a queue worker holds it, running jobs for two workspaces in turn.
        $dates = $this->at('2026-07-10 22:30:00');   // 01:30 on the 11th in Amman, 00:30 on the 11th in Berlin
        $late = $this->at('2026-07-10 21:30:00');    // 00:30 on the 11th in Amman, 23:30 on the 10th in Berlin

        foreach ([1, 2] as $round) {
            $this->in(71);
            self::assertSame('Asia/Amman', $dates->timeZone(), "round {$round}");
            self::assertSame('2026-07-11', $late->today()->format('Y-m-d'), "round {$round}");

            $this->in(72);
            self::assertSame('Europe/Berlin', $dates->timeZone(), "round {$round}");
            self::assertSame('2026-07-10', $late->today()->format('Y-m-d'), "round {$round}: Amman's day does not carry over");
            self::assertSame('2026-07-11', $dates->today()->format('Y-m-d'), "round {$round}");

            $this->in(73);
            self::assertSame('UTC', $dates->timeZone(), "round {$round}: Berlin's zone does not carry over");
        }
    }

    public function testWithoutAClockItIsTheRealDayInTheZone(): void
    {
        $this->in(71);
        $dates = new HostWorkspaceDates(new WorkspaceCountry($this->settings), new WorkspaceTimeZone($this->settings));

        self::assertSame(
            (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Amman')))->format('Y-m-d'),
            $dates->today()->format('Y-m-d'),
        );
    }
}
