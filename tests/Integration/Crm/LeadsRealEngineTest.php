<?php

declare(strict_types=1);

namespace Tests\Integration\Crm;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Crm\Activities;
use Whity\Core\Crm\CrmRejectedException;
use Whity\Core\Crm\DealViewer;
use Whity\Core\Crm\Deals;
use Whity\Core\Crm\Leads;
use Whity\Core\Crm\Pipelines;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Inventory\InventoryDb;
use Whity\Database\SequenceCounters;
use Whity\Sdk\Hooks\Events;
use Whity\Sdk\Hooks\HookVetoException;

/**
 * Leads against the real schema (WHIT-1457, design section 42 §5, CR.3-CR.5):
 * capture with tidy numbers and a checked email, idempotent by external_ref,
 * the duplicate hint (never merged), contacted by a logged call, not a fit
 * with a reason, converting into a person, a company and a deal with the
 * lead's activities carried over, matching an existing contact and company,
 * converting without a deal, a vetoed conversion, own-leads-only, and tenant
 * isolation.
 *
 * Example Bakery (tenant 1) hears from Example Café on 3 December 2026.
 */
final class LeadsRealEngineTest extends TestCase
{
    private const AMRO = 11;
    private const AHMAD = 13;

    private PDO $pdo;
    private Leads $leads;
    private Deals $deals;
    private Activities $activities;
    private HookManager $hooks;
    /** @var list<array{string, array<string, mixed>}> */
    private array $events = [];

    /** @var list<array{0: string, 1: int}> */
    private array $contactsTold = [];

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Other Bakery', 'other-bakery')");
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES
             (11, 'Amro Saleh', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
             (13, 'Ahmad Khalil', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        $roles = $this->pdo->query('SELECT id FROM roles ORDER BY id LIMIT 1');
        self::assertNotFalse($roles);
        $role = (int) $roles->fetchColumn();
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status) VALUES (11, 1, {$role}, 'active'), (13, 1, {$role}, 'active')");
        $this->pdo->exec(
            "INSERT INTO contacts (id, tenant_id, name, kind, email, mobile, is_customer, is_supplier) VALUES
             (41, 1, 'Example Café', 'company', '', '', true, false),
             (42, 1, 'Awss Haddad', 'person', 'awss@example.com', '+962791234567', true, false),
             (51, 2, 'Other Café', 'company', '', '', true, false)"
        );
        SchemaFromMigrations::syncSequences($this->pdo);

        $db = new InventoryDb($this->pdo);
        $this->hooks = new HookManager();
        foreach ([Events::CRM_LEAD_CREATED, Events::CRM_LEAD_CONVERTED, Events::CRM_LEAD_DISQUALIFIED] as $event) {
            $this->hooks->listen($event, function (array $data) use ($event): array {
                $this->events[] = [$event, $data];

                return $data;
            });
        }
        foreach ([Events::CONTACTS_CONTACT_CREATED, Events::CONTACTS_CONTACT_UPDATED] as $event) {
            $this->hooks->listen($event, function (array $data) use ($event): array {
                $this->contactsTold[] = [$event, $data['contact_id']];

                return $data;
            });
        }
        $clock = static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-12-03 09:00:00', new \DateTimeZone('UTC'));
        $this->deals = new Deals($db, new Pipelines($db), new SequenceCounters($this->pdo), static fn (int $t): string => 'USD', $this->hooks, $clock);
        $this->activities = new Activities($db, $this->deals, $this->hooks, null, $clock);
        $this->leads = new Leads($db, $this->deals, static fn (int $t): string => 'USD', $this->hooks);
    }

    public function testCaptureTidiesNumbersChecksTheEmailAndIsIdempotent(): void
    {
        $first = $this->leads->capture(1, DealViewer::everyone(), self::AMRO, [
            'name' => '  Emad Nasser ', 'company_name' => 'Example Café', 'email' => 'Emad@Example.com', 'mobile' => '0791 111 222',
            'interest' => 'Coffee for 40 people every Friday', 'estimated_value_minor' => 120000,
        ], ['source' => 'form', 'source_ref' => 'submission:7', 'external_ref' => 'form-7']);
        self::assertFalse($first['repeated']);
        $lead = $first['lead'];
        self::assertSame('Emad Nasser', $lead['name']);
        self::assertSame('emad@example.com', $lead['email']);
        self::assertSame('0791111222', $lead['mobile'], 'tidied as contacts are');
        self::assertSame('USD', $lead['currency']);
        self::assertSame('new', $lead['status']);
        self::assertSame(self::AMRO, $lead['owner_profile_id']);
        self::assertSame('form', $lead['source']);
        self::assertSame(Events::CRM_LEAD_CREATED, $this->events[0][0]);
        self::assertSame('form', $this->events[0][1]['source']);

        $again = $this->leads->capture(1, DealViewer::everyone(), self::AMRO, ['name' => 'Someone else'], ['external_ref' => 'form-7']);
        self::assertTrue($again['repeated']);
        self::assertSame($lead['id'], $again['lead']['id']);
        self::assertCount(1, $this->events, 'a repeat fires nothing');

        foreach ([['name' => ''], ['name' => 'X', 'email' => 'not an email'], ['name' => 'X', 'estimated_value_minor' => -1], ['name' => 'X', 'currency' => 'usd']] as $bad) {
            try {
                $this->leads->capture(1, DealViewer::everyone(), self::AMRO, $bad);
                self::fail('rejected: ' . json_encode($bad));
            } catch (CrmRejectedException $e) {
                self::assertSame(422, $e->status);
            }
        }
    }

    public function testTheDuplicateHintFindsContactsAndOpenLeadsButNeverMerges(): void
    {
        $other = $this->leads->capture(1, DealViewer::everyone(), self::AMRO, ['name' => 'Awss from the form', 'mobile' => '+962791234567'])['lead'];
        $lead = $this->leads->capture(1, DealViewer::everyone(), self::AMRO, ['name' => 'Awss H.', 'email' => 'awss@example.com', 'mobile' => '+962791234567'])['lead'];

        $found = array_map(static fn (array $d): string => $d['type'] . ':' . $d['id'], $lead['duplicates']);
        sort($found);
        self::assertSame(['contact:42', 'lead:' . $other['id']], $found);
        self::assertSame(2, $this->leads->list(1, DealViewer::everyone())['total'], 'both stay');
    }

    public function testALoggedCallMarksItContactedAndNotAFitNeedsAReason(): void
    {
        $lead = $this->capture();
        $this->activities->log(1, DealViewer::everyone(), self::AMRO, ['lead_id' => $lead['id'], 'kind' => 'note', 'body' => 'Found them online']);
        self::assertSame('new', $this->leads->get(1, DealViewer::everyone(), $lead['id'])['status'], 'a note is not contact');
        $this->activities->log(1, DealViewer::everyone(), self::AMRO, ['lead_id' => $lead['id'], 'kind' => 'call', 'subject' => 'Called Emad', 'outcome' => 'reached', 'direction' => 'out']);
        self::assertSame('contacted', $this->leads->get(1, DealViewer::everyone(), $lead['id'])['status']);

        $timeline = $this->activities->timeline(1, DealViewer::everyone(), 'lead', $lead['id'], static fn (string $p): bool => true);
        self::assertCount(2, $timeline['items']);

        try {
            $this->leads->disqualify(1, DealViewer::everyone(), $lead['id'], '  ', self::AMRO);
            self::fail('a reason is needed');
        } catch (CrmRejectedException $e) {
            self::assertSame('reason', $e->extra['field'] ?? null);
        }
        $closed = $this->leads->disqualify(1, DealViewer::everyone(), $lead['id'], 'Too far away', self::AMRO);
        self::assertSame('disqualified', $closed['status']);
        self::assertSame('Too far away', $closed['disqualify_reason']);
        self::assertSame(0, $this->leads->list(1, DealViewer::everyone())['total'], 'open leads only by default');
        self::assertSame(1, $this->leads->list(1, DealViewer::everyone(), ['status' => 'disqualified'])['total']);

        $this->expectException(CrmRejectedException::class);
        $this->leads->update(1, DealViewer::everyone(), $lead['id'], ['name' => 'Changed'], self::AMRO);
    }

    public function testConvertMakesAPersonACompanyAndADealWithTheLeadsHistory(): void
    {
        $lead = $this->leads->capture(1, DealViewer::everyone(), self::AHMAD, [
            'name' => 'Emad Nasser', 'company_name' => 'Example Roastery', 'email' => 'emad@example.com',
            'interest' => 'Weekly pastries', 'estimated_value_minor' => 50000,
        ])['lead'];
        $call = $this->activities->log(1, DealViewer::everyone(), self::AHMAD, ['lead_id' => $lead['id'], 'kind' => 'call', 'subject' => 'Called Emad', 'outcome' => 'reached']);

        $result = $this->leads->convert(1, DealViewer::everyone(), $lead['id'], [], self::AMRO);
        self::assertNotNull($result['company_id']);
        self::assertNotNull($result['deal_id']);
        $person = $this->contact($result['contact_id']);
        self::assertSame('Emad Nasser', $person['name']);
        self::assertSame('person', $person['kind']);
        self::assertSame($result['company_id'], (int) $person['company_id']);
        self::assertSame('Example Roastery', $this->contact((int) $result['company_id'])['name']);

        self::assertSame([[Events::CONTACTS_CONTACT_CREATED, $result['company_id']], [Events::CONTACTS_CONTACT_CREATED, $result['contact_id']]], $this->contactsTold);

        $deal = $this->deals->get(1, DealViewer::everyone(), (int) $result['deal_id']);
        self::assertSame('Weekly pastries', $deal['title']);
        self::assertSame(50000, $deal['value_minor']);
        self::assertSame(self::AHMAD, $deal['owner_profile_id'], 'the lead\'s owner owns the deal');
        self::assertSame('lead', $deal['source']);
        self::assertSame($lead['id'], (int) $this->scalar('SELECT lead_id FROM crm_deals WHERE id = ' . (int) $result['deal_id']));

        $moved = $this->activities->get(1, $call['id']);
        self::assertSame($result['deal_id'], $moved['deal_id'], 'the call is on the deal now');
        self::assertSame($result['contact_id'], $moved['contact_id']);

        self::assertSame('converted', $result['lead']['status']);
        self::assertSame([], $result['lead']['duplicates']);
        $converted = array_values(array_filter($this->events, static fn (array $e): bool => $e[0] === Events::CRM_LEAD_CONVERTED));
        self::assertSame($result['deal_id'], $converted[0][1]['deal_id']);
        self::assertSame($result['company_id'], $converted[0][1]['company_id']);

        try {
            $this->leads->convert(1, DealViewer::everyone(), $lead['id'], [], self::AMRO);
            self::fail('only once');
        } catch (CrmRejectedException $e) {
            self::assertSame(409, $e->status);
        }
    }

    public function testConvertMatchesAnExistingPersonAndCompanyAndCanSkipTheDeal(): void
    {
        $lead = $this->leads->capture(1, DealViewer::everyone(), self::AMRO, ['name' => 'Awss', 'company_name' => 'example café', 'email' => 'awss@example.com'])['lead'];
        $result = $this->leads->convert(1, DealViewer::everyone(), $lead['id'], ['create_deal' => false], self::AMRO);
        self::assertSame(42, $result['contact_id'], 'matched by email');
        self::assertSame(41, $result['company_id'], 'matched by name, any case');
        self::assertNull($result['deal_id']);
        self::assertSame(41, (int) $this->contact(42)['company_id'], 'Awss now works there');
        self::assertSame(3, (int) $this->scalar('SELECT COUNT(*) FROM contacts'), 'no new contacts');
        self::assertSame([[Events::CONTACTS_CONTACT_UPDATED, 42]], $this->contactsTold);
    }

    public function testAPluginCanRefuseAConversion(): void
    {
        $this->hooks->listen(Events::CRM_LEAD_CONVERTING, static function (array $data): array {
            throw new HookVetoException('Check the credit first');
        });
        $lead = $this->capture();
        try {
            $this->leads->convert(1, DealViewer::everyone(), $lead['id'], [], self::AMRO);
            self::fail('vetoed');
        } catch (CrmRejectedException $e) {
            self::assertSame(409, $e->status);
            self::assertSame('vetoed', $e->extra['code'] ?? null);
        }
        self::assertSame('new', $this->leads->get(1, DealViewer::everyone(), $lead['id'])['status']);
    }

    public function testOwnLeadsOnlyAndTenantIsolation(): void
    {
        $mine = $this->capture();
        $ahmads = $this->leads->capture(1, DealViewer::everyone(), self::AHMAD, ['name' => 'Ibrahim Mansour'])['lead'];
        $ownOnly = DealViewer::person(self::AMRO, true, false);
        $seen = array_map(static fn (array $l): int => $l['id'], $this->leads->list(1, $ownOnly)['data']);
        self::assertSame([$mine['id']], $seen);
        foreach ([fn () => $this->leads->get(1, $ownOnly, $ahmads['id']), fn () => $this->activities->log(1, $ownOnly, self::AMRO, ['lead_id' => $ahmads['id'], 'kind' => 'note', 'body' => 'x'])] as $call) {
            try {
                $call();
                self::fail('not visible');
            } catch (CrmRejectedException $e) {
                self::assertSame(404, $e->status);
            }
        }
        try {
            $this->leads->update(1, $ownOnly, $mine['id'], ['owner_profile_id' => self::AHMAD], self::AMRO);
        } catch (CrmRejectedException $e) {
            self::fail('the owner can hand it on: ' . $e->clientMessage);
        }

        self::assertSame(0, $this->leads->list(2, DealViewer::everyone())['total']);
        $this->expectException(CrmRejectedException::class);
        $this->leads->get(2, DealViewer::everyone(), $ahmads['id']);
    }

    /** @return array<string, mixed> */
    private function capture(): array
    {
        return $this->leads->capture(1, DealViewer::everyone(), self::AMRO, ['name' => 'Emad Nasser', 'mobile' => '+962790000001'])['lead'];
    }

    private function scalar(string $sql): mixed
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return $stmt->fetchColumn();
    }

    /** @return array<string, mixed> */
    private function contact(int $id): array
    {
        $stmt = $this->pdo->query('SELECT * FROM contacts WHERE id = ' . $id);
        self::assertNotFalse($stmt);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);

        return $row;
    }
}
