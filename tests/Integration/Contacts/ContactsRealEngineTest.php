<?php

declare(strict_types=1);

namespace Tests\Integration\Contacts;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Contacts\ContactEvents;
use Whity\Core\Contacts\ContactRejectedException;
use Whity\Core\Contacts\ContactRepository;
use Whity\Core\Contacts\ContactService;
use Whity\Core\Contacts\ContactTags;
use Whity\Core\Contacts\Import\ContactImportRepository;
use Whity\Core\Contacts\Import\ContactImportService;
use Whity\Core\Hooks\HookManager;
use Whity\Sdk\Hooks\Events;

/**
 * Contacts and their import against the real schema (WHIT-953): tags, the
 * link to a person, tenant isolation, and an import that changes nothing
 * until it runs and can be undone.
 *
 * Example Bakery is tenant 1; tenant 2 is another workspace.
 */
final class ContactsRealEngineTest extends TestCase
{
    private PDO $pdo;
    private ContactService $contacts;
    private ContactImportService $imports;
    private ContactImportRepository $importRows;

    /** @var list<array{0: string, 1: int, 2: int, 3: ?int}> */
    private array $told = [];

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Other Bakery', 'other-bakery')");
        $this->pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES (901, 'staff', '', NULL, CURRENT_TIMESTAMP)");
        foreach ([11 => 1, 31 => 1, 21 => 2] as $profile => $tenant) {
            $this->pdo->exec(
                "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                 VALUES ({$profile}, 'p{$profile}', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
            );
            $this->pdo->exec(
                "INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at)
                 VALUES ({$profile}, {$tenant}, 901, 'active', 'member', CURRENT_TIMESTAMP)"
            );
        }
        $this->pdo->exec("INSERT INTO profile_emails (profile_id, email, verified, is_primary, shown_by, created_at) VALUES (31, 'ibrahim@example.com', true, true, 'link', CURRENT_TIMESTAMP)");

        $repo = new ContactRepository($this->pdo);
        $tags = new ContactTags($this->pdo);
        $hooks = new HookManager();
        foreach ([Events::CONTACTS_CONTACT_CREATED, Events::CONTACTS_CONTACT_UPDATED] as $event) {
            $hooks->listen($event, function (array $data) use ($event): array {
                self::assertFalse($this->pdo->inTransaction(), 'told once it is saved');
                $this->told[] = [$event, $data['tenant_id'], $data['contact_id'], $data['acting_profile_id']];

                return $data;
            });
        }
        $events = new ContactEvents($hooks);
        $this->contacts = new ContactService($repo, $tags, null, $events);
        $this->importRows = new ContactImportRepository($this->pdo);
        $this->imports = new ContactImportService($this->pdo, $repo, $tags, $this->importRows, $events);
    }

    /** WHIT-1505: every way a contact is added or changed is told, once it is saved. */
    public function testEachChangeIsTold(): void
    {
        $id = $this->contacts->create(1, ['name' => 'Example Bakery', 'mobile' => '+962791234567'], 11)['id'];
        $this->contacts->update(1, $id, ['name' => 'Example Bakery Ltd'], null, 31);
        $this->contacts->archive(1, $id, true, 11);
        $this->contacts->archive(1, $id, false, 11);
        try {
            $this->contacts->update(1, $id, ['name' => ''], null, 11);
        } catch (ContactRejectedException) {
        }
        self::assertSame([
            [Events::CONTACTS_CONTACT_CREATED, 1, $id, 11],
            [Events::CONTACTS_CONTACT_UPDATED, 1, $id, 31],
            [Events::CONTACTS_CONTACT_UPDATED, 1, $id, 11],
            [Events::CONTACTS_CONTACT_UPDATED, 1, $id, 11],
        ], $this->told);

        $this->told = [];
        $import = $this->imports->upload(1, 11, 'two.csv', "Name,Mobile,Email\nExample Bakery Ltd,+962791234567,hello@example.com\nExample Mill,,\n");
        $this->imports->check(1, $import['id'], ['mapping' => ['0' => 'name', '1' => 'mobile', '2' => 'email'], 'match_by' => 'mobile']);
        $this->imports->run(1, $import['id'], 11);
        self::assertSame([Events::CONTACTS_CONTACT_CREATED, Events::CONTACTS_CONTACT_UPDATED], array_column($this->told, 0));
        $this->imports->undo(1, $import['id']);
        self::assertContains([Events::CONTACTS_CONTACT_UPDATED, 1, $id, null], $this->told);
    }

    public function testAContactIsACustomerSupplierOrBothWithTags(): void
    {
        $bakery = $this->contacts->create(1, ['name' => 'Corner Café', 'is_supplier' => true, 'mobile' => '079 123 4567', 'tags' => ['Wholesale', 'wholesale', 'VIP']], 11);

        self::assertTrue($bakery['is_customer']);
        self::assertTrue($bakery['is_supplier']);
        self::assertSame('0791234567', $bakery['mobile']);
        self::assertSame(['VIP', 'Wholesale'], array_column($bakery['tags'], 'name'));

        $this->contacts->create(1, ['name' => 'Ahmad Khalil Supplies', 'is_customer' => false, 'is_supplier' => true], 11);
        self::assertSame(1, $this->contacts->list(1, ['kind' => 'customer'], 50, 0)['total']);
        self::assertSame(2, $this->contacts->list(1, ['kind' => 'supplier'], 50, 0)['total']);
        $vip = $bakery['tags'][0]['id'];
        self::assertSame(['Corner Café'], array_column($this->contacts->list(1, ['tag_id' => $vip], 50, 0)['data'], 'name'));

        $updated = $this->contacts->update(1, $bakery['id'], ['tags' => ['VIP']]);
        self::assertSame(['VIP'], array_column($updated['tags'], 'name'));

        $this->expectException(ContactRejectedException::class);
        $this->contacts->create(1, ['name' => 'Nobody', 'is_customer' => false], 11);
    }

    public function testACompanyHasPeopleWhoWorkThere(): void
    {
        $company = $this->contacts->create(1, ['name' => 'Example Café', 'kind' => 'company', 'website' => 'example.com', 'owner_profile_id' => 11], 11);
        $person = $this->contacts->create(1, ['name' => 'Awss Haddad', 'company_id' => $company['id'], 'job_title' => 'Purchasing manager'], 11);

        self::assertSame('company', $company['kind']);
        self::assertSame('person', $person['kind'], 'a person unless said otherwise');
        self::assertSame('Example Café', $person['company_name']);
        self::assertSame('p11', $company['owner']['display_name']);
        $shown = $this->contacts->show(1, $company['id']);
        self::assertSame(['Awss Haddad'], array_column($shown['people'], 'name'));
        self::assertSame('Purchasing manager', $shown['people'][0]['job_title']);
        self::assertSame(['Awss Haddad'], array_column($this->contacts->list(1, ['company_id' => $company['id']], 50, 0)['data'], 'name'));
        self::assertSame(['Example Café'], array_column($this->contacts->list(1, ['kind' => 'company'], 50, 0)['data'], 'name'));

        // The list filter's words in `kind` are ignored, as they always were.
        self::assertSame('person', $this->contacts->create(1, ['name' => 'Old client', 'kind' => 'customer'], 11)['kind']);

        // A person can't work at a person, and a company with people stays a company.
        foreach ([
            fn () => $this->contacts->create(1, ['name' => 'Wrong', 'company_id' => $person['id']], 11),
            fn () => $this->contacts->update(1, $company['id'], ['kind' => 'person']),
            fn () => $this->contacts->update(1, $company['id'], ['owner_profile_id' => 21]),
        ] as $attempt) {
            try {
                $attempt();
                self::fail('refused');
            } catch (ContactRejectedException $e) {
                self::assertContains($e->status, [409, 422]);
            }
        }
    }

    public function testANewContactIsLinkedToThePersonWithThatEmail(): void
    {
        self::assertNull($this->contacts->create(1, ['name' => 'Ibrahim Mansour', 'email' => 'Ibrahim@example.com'], 11)['profile_id'], 'staff are linked only on purpose');
        try {
            $this->contacts->create(1, ['name' => 'Mine', 'profile_id' => 11], 11);
            self::fail('linked to themselves');
        } catch (ContactRejectedException $e) {
            self::assertSame('profile_id', $e->extra['field']);
        }
        $this->pdo->exec("UPDATE memberships SET kind = 'customer' WHERE profile_id = 31");
        $linked = $this->contacts->create(1, ['name' => 'Ibrahim Mansour', 'email' => 'Ibrahim@example.com'], 11);
        self::assertSame(31, $linked['profile_id']);
        self::assertSame('p31', $linked['profile']['display_name']);

        // Not a member of tenant 2, so not linked there.
        $other = $this->contacts->create(2, ['name' => 'Ibrahim Mansour', 'email' => 'ibrahim@example.com'], 21);
        self::assertNull($other['profile_id']);

        try {
            $this->contacts->update(1, $linked['id'], ['profile_id' => 21]);
            self::fail('linked to someone outside the workspace');
        } catch (ContactRejectedException $e) {
            self::assertSame('profile_id', $e->extra['field']);
        }
    }

    public function testAContactGivenAnotherPersonsAddressIsNoLongerTheFirstPersons(): void
    {
        $this->pdo->exec("UPDATE memberships SET kind = 'customer' WHERE profile_id = 31");
        $id = $this->contacts->create(1, ['name' => 'Ibrahim Mansour', 'email' => 'ibrahim@example.com'], 11)['id'];

        self::assertSame(31, $this->contacts->update(1, $id, ['name' => 'Ibrahim M.', 'email' => 'IBRAHIM@example.com'])['profile_id']);
        self::assertNull($this->contacts->update(1, $id, ['email' => 'lina@example.com'])['profile_id']);
    }

    public function testAnotherWorkspaceCannotSeeOrChangeAContact(): void
    {
        $id = $this->contacts->create(1, ['name' => 'Example Bakery'], 11)['id'];

        self::assertSame(0, $this->contacts->list(2, [], 50, 0)['total']);
        foreach ([
            fn () => $this->contacts->show(2, $id),
            fn () => $this->contacts->update(2, $id, ['name' => 'Taken']),
            fn () => $this->contacts->archive(2, $id, true),
        ] as $attempt) {
            try {
                $attempt();
                self::fail('reached another workspace\'s contact');
            } catch (ContactRejectedException $e) {
                self::assertSame(404, $e->status);
            }
        }
        self::assertSame('Example Bakery', $this->contacts->show(1, $id)['name']);
    }

    public function testAnImportShowsWhatItWillDoChangesNothingUntilRunAndUndoes(): void
    {
        $existing = $this->contacts->create(1, ['name' => 'Corner Café', 'mobile' => '+962791234567', 'email' => ''], 11);
        $csv = "Name,Mobile,Email,Tags,Type\n"
            . "Corner Café,079 123 4567,cafe@example.com,Wholesale,\n"
            . "Example Bakery,0797654321,,Wholesale;VIP,customer\n"
            . ",0790000000,,,\n"
            . "Bad Email Ltd,0791111111,not-an-email,,\n"
            . "Example Bakery again,0797654321,,,\n"
            . "Odd Kind,0792222222,,,partner\n";

        $import = $this->imports->upload(1, 11, 'customers.csv', $csv);
        self::assertSame('uploaded', $import['status']);
        self::assertSame(6, $import['row_count']);
        self::assertSame('name', $import['columns'][0]['suggestion']['target']);
        self::assertSame('type', $import['columns'][4]['suggestion']['target']);

        $checked = $this->imports->check(1, $import['id'], [
            'mapping' => ['0' => 'name', '1' => 'mobile', '2' => 'email', '3' => 'tags', '4' => 'type'],
            'country_code' => '+962',
            'add_tags' => ['Imported 2026'],
        ]);
        $summary = $checked['summary'];
        self::assertSame('mobile', $checked['options']['match_by']);
        self::assertSame([1, 1, 4], [$summary['create'], $summary['update'], $summary['skip']]);
        $reasons = array_column(array_filter($summary['rows'], static fn ($r) => $r['action'] === 'skip'), 'reason', 'row');
        self::assertSame([4 => 'No name', 5 => 'The email address doesn\'t look right', 6 => 'Same contact as row 3', 7 => 'Customer or supplier is not one Whity understands'], $reasons);
        self::assertContains(['row' => 2, 'column' => 'mobile', 'from' => '079 123 4567', 'to' => '+962791234567'], $summary['fixes']);
        self::assertSame(['Imported 2026', 'Wholesale', 'VIP'], $summary['tags']);

        // Nothing changed yet.
        self::assertSame(1, $this->contacts->list(1, [], 50, 0)['total']);
        self::assertSame('', $this->contacts->show(1, $existing['id'])['email']);
        self::assertStringContainsString('No name', $this->imports->skippedCsv(1, $import['id']));

        $ran = $this->imports->run(1, $import['id'], 11);
        self::assertSame('imported', $ran['status']);
        self::assertTrue($ran['can_undo']);
        self::assertSame(2, $this->contacts->list(1, [], 50, 0)['total']);
        $cafe = $this->contacts->show(1, $existing['id']);
        self::assertSame('cafe@example.com', $cafe['email']);
        self::assertSame(['Imported 2026', 'Wholesale'], array_column($cafe['tags'], 'name'));

        try {
            $this->imports->run(1, $import['id'], 11);
            self::fail('an import ran twice');
        } catch (ContactRejectedException $e) {
            self::assertSame(409, $e->status);
        }

        // Another workspace can't undo it.
        try {
            $this->imports->undo(2, $import['id']);
            self::fail('another workspace undid the import');
        } catch (ContactRejectedException $e) {
            self::assertSame(404, $e->status);
        }

        $undone = $this->imports->undo(1, $import['id']);
        self::assertSame('undone', $undone['status']);
        self::assertSame(1, $this->contacts->list(1, [], 50, 0)['total']);
        $cafe = $this->contacts->show(1, $existing['id']);
        self::assertSame('', $cafe['email']);
        self::assertSame([], $cafe['tags']);
        self::assertArrayNotHasKey('kept', $undone['summary'], 'everything went back');
    }

    public function testUndoLeavesWhatSomebodyChangedAfterTheImport(): void
    {
        $id = $this->contacts->create(1, ['name' => 'Example Bakery', 'mobile' => '+962791234567', 'email' => 'old@example.com', 'address' => 'Amman'], 11)['id'];
        $import = $this->imports->upload(1, 11, 'one.csv', "Name,Mobile,Email,Address\nExample Bakery,+962791234567,file@example.com,Irbid\n");
        $this->imports->check(1, $import['id'], ['mapping' => ['0' => 'name', '1' => 'mobile', '2' => 'email', '3' => 'address'], 'match_by' => 'mobile']);
        $this->imports->run(1, $import['id'], 11);
        $this->contacts->update(1, $id, ['email' => 'corrected@example.com'], null, 31);

        $undone = $this->imports->undo(1, $import['id']);

        $contact = $this->contacts->show(1, $id);
        self::assertSame('corrected@example.com', $contact['email'], 'the correction stays');
        self::assertSame('Amman', $contact['address'], 'what nobody touched goes back');
        self::assertSame([1, 0], [$undone['summary']['kept']['changed'], $undone['summary']['kept']['archived']]);
        self::assertSame(['Example Bakery', 'changed'], [$undone['summary']['kept']['rows'][0]['name'], $undone['summary']['kept']['rows'][0]['result']]);
        self::assertSame(1, $undone['summary']['update'], 'the counts of the import are still there');
        self::assertSame($undone['summary'], $this->imports->show(1, $import['id'])['summary'], 'read again, it still says so');
    }

    public function testUndoArchivesAMadeContactThatSomethingWasAddedTo(): void
    {
        $import = $this->imports->upload(1, 11, 'five.csv', "Name\nExample Bakery\nNorthwind\nOrbit\nSunrise\nLearnco\n");
        $this->imports->check(1, $import['id'], ['mapping' => ['0' => 'name']]);
        $this->imports->run(1, $import['id'], 11);
        $ids = array_column($this->contacts->list(1, [], 50, 0)['data'], 'id', 'name');
        // A note, a person who works there, a contact somebody corrected, and a tag; Learnco has nothing.
        $this->pdo->exec("INSERT INTO crm_activities (tenant_id, kind, contact_id, body, created_by_profile_id) VALUES (1, 'note', {$ids['Example Bakery']}, 'Call after the holiday', 31)");
        $this->pdo->exec("INSERT INTO contacts (tenant_id, name, company_id) VALUES (1, 'Awss Haddad', {$ids['Northwind']})");
        $this->pdo->exec("UPDATE contacts SET mobile = '+962790000000', updated_at = '2099-01-01 00:00:00' WHERE id = {$ids['Orbit']}");
        $this->contacts->update(1, $ids['Sunrise'], ['tags' => ['VIP']], null, 31);
        $this->pdo->exec("UPDATE entity_tags SET created_at = '2099-01-01 00:00:00' WHERE entity_type = 'contact' AND entity_id = {$ids['Sunrise']}");

        $undone = $this->imports->undo(1, $import['id']);

        $archived = array_column($this->contacts->list(1, ['archived' => true], 50, 0)['data'], 'name');
        self::assertSame(['Example Bakery', 'Northwind', 'Orbit', 'Sunrise'], $archived);
        self::assertSame(['Awss Haddad'], array_column($this->contacts->list(1, [], 50, 0)['data'], 'name'), 'the one nothing was added to is gone');
        $notes = $this->pdo->query("SELECT COUNT(*) FROM crm_activities WHERE contact_id = {$ids['Example Bakery']}");
        self::assertNotFalse($notes);
        self::assertSame(1, (int) $notes->fetchColumn(), 'the note stays');
        self::assertSame(4, $undone['summary']['kept']['archived']);
        $named = array_column($undone['summary']['kept']['rows'], 'result', 'name');
        ksort($named);
        self::assertSame(['Example Bakery' => 'archived', 'Northwind' => 'archived', 'Orbit' => 'archived', 'Sunrise' => 'archived'], $named);
    }

    public function testALaterImportBringsBackWhatAnUndoArchived(): void
    {
        $csv = "Name,Email,Mobile,Phone\nExample Bakery,orders@example.com,,+96265550100\nNorthwind,,+962792222222,\nOrbit,,,+96265550100\nLearnco,learnco@example.com,,\n";
        $ids = $this->archivedByUndo($csv, ['Example Bakery', 'Northwind', 'Orbit']);

        $checked = $this->checkContacts($csv);

        self::assertSame([1, 3, 0], [$checked['summary']['create'], $checked['summary']['update'], $checked['summary']['skip']]);
        self::assertSame([3, 0], [$checked['summary']['archived']['by_undo'], $checked['summary']['archived']['by_hand']]);
        self::assertSame($ids, array_column($checked['summary']['archived']['rows'], 'contact_id', 'name'), 'each row its own, though two share a landline');
        self::assertCount(3, $this->contacts->list(1, ['archived' => true], 50, 0)['data'], 'a check changes nothing');

        $this->imports->run(1, $checked['id'], 11);
        $now = array_column($this->contacts->list(1, [], 50, 0)['data'], 'id', 'name');
        ksort($now);
        self::assertSame(['Example Bakery', 'Learnco', 'Northwind', 'Orbit'], array_keys($now));
        self::assertSame($ids, array_intersect_key($now, $ids), 'the same contacts, with what was added to them');

        // The undo archives them again, and the next import finds them again.
        $undone = $this->imports->undo(1, $checked['id']);
        self::assertArrayNotHasKey('kept', $undone['summary']);
        self::assertSame([], $this->contacts->list(1, [], 50, 0)['data']);
        self::assertSame(3, $this->checkContacts($csv)['summary']['archived']['by_undo']);

        // Asked for new ones, the archived ones stay as they are.
        $new = $this->checkContacts($csv, ['bring_back' => false]);
        self::assertSame([4, 0, 3], [$new['summary']['create'], $new['summary']['update'], $new['summary']['archived']['by_undo']]);
        $this->imports->run(1, $new['id'], 11);
        self::assertCount(3, $this->contacts->list(1, ['archived' => true], 50, 0)['data']);
        self::assertCount(4, $this->contacts->list(1, [], 50, 0)['data']);
    }

    public function testAContactSomebodyArchivedIsOnlyNamed(): void
    {
        $csv = "Name,Email,Mobile,Phone\nExample Bakery,orders@example.com,,\nNorthwind,,+962792222222,\n";
        $ids = $this->archivedByUndo($csv, ['Example Bakery', 'Northwind']);
        // Brought back by a person, then archived by one: that was a decision.
        $this->contacts->archive(1, $ids['Example Bakery'], false);
        $this->contacts->archive(1, $ids['Example Bakery'], true);
        $this->pdo->exec("UPDATE contacts SET archived_at = '2099-01-01 00:00:00' WHERE id = {$ids['Example Bakery']}");

        $checked = $this->checkContacts($csv);

        self::assertSame([1, 1], [$checked['summary']['create'], $checked['summary']['update']]);
        self::assertSame(['Example Bakery' => 'by_hand', 'Northwind' => 'by_undo'], array_column($checked['summary']['archived']['rows'], 'result', 'name'));
        $this->imports->run(1, $checked['id'], 11);
        self::assertSame([$ids['Example Bakery']], array_column($this->contacts->list(1, ['archived' => true], 50, 0)['data'], 'id'));
    }

    /** Archived by a person before the undo, it stays that person's doing. */
    public function testAnUndoDoesNotTakeOverWhatSomebodyArchived(): void
    {
        $csv = "Name,Email,Mobile,Phone\nExample Bakery,orders@example.com,,\n";
        $import = $this->checkContacts($csv);
        $this->imports->run(1, $import['id'], 11);
        $id = $this->contacts->list(1, [], 50, 0)['data'][0]['id'];
        $this->pdo->exec("INSERT INTO crm_activities (tenant_id, kind, contact_id, body, created_by_profile_id) VALUES (1, 'note', {$id}, 'Closed', 31)");
        $this->contacts->archive(1, $id, true);
        $this->imports->undo(1, $import['id']);

        self::assertSame([0, 1], [($s = $this->checkContacts($csv)['summary'])['archived']['by_undo'], $s['archived']['by_hand']]);
    }

    public function testTwoPeopleWithOnePhoneAreNotTheSameContact(): void
    {
        $this->archivedByUndo("Name,Email,Mobile,Phone\nAwss Haddad,awss@example.com,+962791234567,\nNorthwind,,,+96265550100\n", ['Awss Haddad', 'Northwind']);

        $checked = $this->checkContacts("Name,Email,Mobile,Phone\nAmro Saleh,amro@example.com,+962791234567,\nSunrise,,,+96265550100\n");

        self::assertSame(2, $checked['summary']['create']);
        self::assertArrayNotHasKey('archived', $checked['summary']);
    }

    /**
     * Imports a file, adds a note to some of its contacts, and undoes it.
     *
     * @param list<string> $names
     * @return array<string, int> the archived ones, by name
     */
    private function archivedByUndo(string $csv, array $names): array
    {
        $import = $this->checkContacts($csv);
        $this->imports->run(1, $import['id'], 11);
        $ids = array_intersect_key(array_column($this->contacts->list(1, [], 50, 0)['data'], 'id', 'name'), array_flip($names));
        foreach ($ids as $id) {
            $this->pdo->exec("INSERT INTO crm_activities (tenant_id, kind, contact_id, body, created_by_profile_id) VALUES (1, 'note', {$id}, 'Call after the holiday', 31)");
        }
        $this->imports->undo(1, $import['id']);
        ksort($ids);

        return $ids;
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function checkContacts(string $csv, array $options = []): array
    {
        $import = $this->imports->upload(1, 11, 'contacts.csv', $csv);

        return $this->imports->check(1, $import['id'], ['mapping' => ['0' => 'name', '1' => 'email', '2' => 'mobile', '3' => 'phone'], 'match_by' => 'email'] + $options);
    }

    /** An import that ran before the written values were kept goes by when the contact was last saved. */
    public function testUndoOfAnOlderImportGoesByWhenTheContactWasSaved(): void
    {
        foreach (['Example Bakery' => '+962791111111', 'Northwind' => '+962792222222'] as $name => $mobile) {
            $this->contacts->create(1, ['name' => $name, 'mobile' => $mobile, 'address' => 'Amman'], 11);
        }
        $import = $this->imports->upload(1, 11, 'two.csv', "Name,Mobile,Address\nExample Bakery,+962791111111,Irbid\nNorthwind,+962792222222,Irbid\n");
        $this->imports->check(1, $import['id'], ['mapping' => ['0' => 'name', '1' => 'mobile', '2' => 'address'], 'match_by' => 'mobile']);
        $this->imports->run(1, $import['id'], 11);
        $this->pdo->exec("UPDATE import_job_changes SET extra_json = '{\"tags_added\":[]}' WHERE job_id = " . (int) $import['id']);
        $this->pdo->exec("UPDATE contacts SET address = 'Aqaba', updated_at = '2099-01-01 00:00:00' WHERE tenant_id = 1 AND name = 'Northwind'");

        $undone = $this->imports->undo(1, $import['id']);

        self::assertSame(['Example Bakery' => 'Amman', 'Northwind' => 'Aqaba'], array_column($this->contacts->list(1, [], 50, 0)['data'], 'address', 'name'));
        self::assertSame(['Northwind'], array_column($undone['summary']['kept']['rows'], 'name'));
    }

    public function testAnImportCanOnlyBeUndoneFor24Hours(): void
    {
        $import = $this->imports->upload(1, 11, 'one.csv', "Name\nExample Bakery\n");
        $this->imports->check(1, $import['id'], ['mapping' => ['0' => 'name']]);
        $this->imports->run(1, $import['id'], 11);
        $this->pdo->exec("UPDATE import_jobs SET imported_at = '2020-01-01 00:00:00' WHERE id = " . (int) $import['id']);

        self::assertFalse($this->imports->show(1, $import['id'])['can_undo']);
        $this->expectException(ContactRejectedException::class);
        $this->imports->undo(1, $import['id']);
    }

    public function testAnImportWhoseContactCollectsStampsCannotBeUndone(): void
    {
        $import = $this->imports->upload(1, 11, 'one.csv', "Name\nExample Bakery\n");
        $this->imports->check(1, $import['id'], ['mapping' => ['0' => 'name']]);
        $this->imports->run(1, $import['id'], 11);
        $found = $this->pdo->query("SELECT id FROM contacts WHERE tenant_id = 1 AND name = 'Example Bakery'");
        self::assertNotFalse($found);
        $db = new \Whity\Core\Inventory\InventoryDb($this->pdo);
        $programs = new \Whity\Core\Loyalty\LoyaltyPrograms($db);
        $card = $programs->create(1, ['kind' => 'stamps', 'name' => 'Coffee card', 'status' => 'live'], null)['id'];
        (new \Whity\Core\Loyalty\LoyaltyAccounts($db, $programs))->join(1, $card, (int) $found->fetchColumn());

        try {
            $this->imports->undo(1, $import['id']);
            self::fail('an import whose contact collects stamps was undone');
        } catch (ContactRejectedException $e) {
            self::assertSame([409, 'in_loyalty'], [$e->status, $e->extra['code'] ?? null]);
        }
    }

    public function testAnImportWhoseContactIsInTheBooksCannotBeUndone(): void
    {
        $import = $this->imports->upload(1, 11, 'one.csv', "Name\nExample Bakery\n");
        $this->imports->check(1, $import['id'], ['mapping' => ['0' => 'name']]);
        $this->imports->run(1, $import['id'], 11);
        $found = $this->pdo->query("SELECT id FROM contacts WHERE tenant_id = 1 AND name = 'Example Bakery'");
        self::assertNotFalse($found);
        $contactId = (int) $found->fetchColumn();
        // A line in the books names the contact (WHIT-1318): the books keep what was posted.
        $this->pdo->exec(
            "INSERT INTO acc_invoices (tenant_id, kind, contact_id, issue_date, status, currency) VALUES (1, 'sale', {$contactId}, '2026-11-22', 'draft', 'JOD')"
        );

        try {
            $this->imports->undo(1, $import['id']);
            self::fail('an import whose contact is in the books was undone');
        } catch (ContactRejectedException $e) {
            self::assertSame(409, $e->status);
            self::assertSame('in_the_books', $e->extra['code'] ?? null);
        }
        self::assertSame(1, $this->contacts->list(1, [], 50, 0)['total'], 'the contact stays');
    }

    public function testACheckNeedsTheNameColumn(): void
    {
        $import = $this->imports->upload(1, 11, 'one.csv', "Name,Mobile\nExample Bakery,0791234567\n");
        $this->expectException(ContactRejectedException::class);
        $this->expectExceptionMessage('name');
        $this->imports->check(1, $import['id'], ['mapping' => ['1' => 'mobile']]);
    }
}
