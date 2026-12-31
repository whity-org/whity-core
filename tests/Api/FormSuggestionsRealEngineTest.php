<?php

declare(strict_types=1);

namespace Tests\Api;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\FormDraftsApiHandler;
use Whity\Api\FormFieldsApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Cli\Commands\FormsSuggestionsCommand;
use Whity\Core\Form\AnswerSuggestions;
use Whity\Core\Form\FormDraftRepository;
use Whity\Core\Form\FormFieldRepository;
use Whity\Core\Form\FormRejectedException;
use Whity\Core\Form\FormRenderer;
use Whity\Core\Form\FormRepository;
use Whity\Core\Form\FormSubmissionRepository;
use Whity\Core\Form\FormUploadRepository;
use Whity\Core\Form\GuidedMode;
use Whity\Core\Form\GuidedResults;
use Whity\Core\Form\GuidedRunReport;
use Whity\Core\Form\GuidedRuns;
use Whity\Core\Form\PrefillResolver;
use Whity\Core\Form\SubmissionValidator;
use Whity\Core\Form\SuggestionResolver;
use Whity\Core\Request;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Http\Response;

/**
 * Suggested answers in the guided way (WHIT-1710): what may be set up, what each person
 * is given, and that nothing else about the form moves. Example Bakery, invented.
 */
final class FormSuggestionsRealEngineTest extends TestCase
{
    private const TENANT = 1;
    private const NADIA = 100;
    private const OMAR = 101;

    private PDO $pdo;
    private FormRepository $forms;
    private FormFieldRepository $fields;
    private FormFieldsApiHandler $api;
    private int $formId;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make();
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery')");
        $this->pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES (100, 'baker', '', 1, NOW())");
        foreach ([self::NADIA => 'Nadia', self::OMAR => 'Omar'] as $id => $name) {
            $this->pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES ({$id}, '{$name}', 'x', false, 0, 0, NOW(), NOW())");
            $this->pdo->exec("INSERT INTO profile_emails (profile_id, email, is_primary, verified) VALUES ({$id}, 'p{$id}@example.com', true, true)");
            $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, is_primary, status, created_at) VALUES ({$id}, 1, 100, true, 'active', NOW())");
        }
        $this->forms = new FormRepository($this->pdo);
        $this->fields = new FormFieldRepository($this->pdo);
        $this->api = new FormFieldsApiHandler($this->forms, $this->fields);
        TenantContext::setTenantId(self::TENANT);

        $this->formId = $this->forms->create(self::TENANT, 'event', ['en' => 'Event request'], null, null, null);
        $choices = [['value' => 'yes', 'label' => ['en' => 'Yes']], ['value' => 'no', 'label' => ['en' => 'No']]];
        foreach ([
            ['contact', 'text', false, [], null],
            ['phone', 'text', true, [], null],
            ['starts', 'date', true, [], null],
            ['ends', 'date', true, [], null],
            ['permit', 'select', true, $choices, null],
            ['permit_number', 'text', true, [], ['field' => 'permit', 'equals' => 'yes']],
            ['permit_scan', 'file', true, [], ['field' => 'permit_number', 'answered' => true]],
            ['notes', 'textarea', false, [], null],
            ['agree', 'checkbox', true, [], null],
            ['signed', 'signature', true, [], null],
        ] as [$key, $type, $required, $options, $when]) {
            $this->fields->create(self::TENANT, $this->formId, $key, $type, ['en' => ucfirst($key)], null, $required, $options, [], null, null, null, $when);
        }
        $this->pdo->exec("UPDATE forms SET status = 'published', version = 3, open_to_members = TRUE, guided_fill = 'offered' WHERE id = {$this->formId}");
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testASetIsSavedReadBackAndClearedWithoutTouchingTheForm(): void
    {
        $before = $this->forms->find(self::TENANT, $this->formId);
        $set = [
            'contact' => ['suggest' => [['account' => 'profile.display_name']]],
            'starts' => ['suggest' => [['date' => ['from' => 'today', 'days' => 30]]]],
            'ends' => ['suggest' => [['date' => ['from' => 'starts', 'years' => 1]]], 'quick' => [['date' => ['from' => 'starts', 'months' => 6]]]],
            'notes' => ['quick' => [['label' => ['en' => 'None'], 'text' => ['en' => 'Nothing to add.', 'ar' => 'لا شيء.']]]],
            'phone' => ['own_answer' => true],
        ];
        $saved = $this->put(['fields' => $set]);
        self::assertEquals($set, $saved['fields']);
        self::assertSame([], $saved['warnings']);
        self::assertEquals($set, $this->body($this->api->suggestions(new Request('GET', '/'), ['id' => (string) $this->formId]))['fields']);
        self::assertSame($before['version'] ?? 0, $this->forms->find(self::TENANT, $this->formId)['version'] ?? null);

        // A client from before suggestions saves the questions and leaves them alone.
        $rows = array_map(static fn (array $f): array => array_diff_key($f, ['suggestions' => 1]), $this->fields->listForForm(self::TENANT, $this->formId));
        $response = $this->api->replace($this->request(['fields' => $rows]), ['id' => (string) $this->formId]);
        self::assertSame(200, $response->getStatusCode());
        self::assertEquals($set['starts'], $this->suggestionsNow()['starts']);

        // The builder sends them with the question, and null takes them off.
        $rows = $this->fields->listForForm(self::TENANT, $this->formId);
        $rows[2]['suggestions'] = null;
        self::assertSame(200, $this->api->replace($this->request(['fields' => $rows]), ['id' => (string) $this->formId])->getStatusCode());
        self::assertNull($this->suggestionsNow()['starts']);

        self::assertSame([], $this->put(['fields' => (object) []])['fields']);
    }

    public function testCheckingSavesNothing(): void
    {
        $this->put(['check' => true, 'fields' => ['notes' => ['suggest' => [['value' => 'None']]]]]);
        self::assertSame([], array_filter($this->suggestionsNow()));
    }

    /** @return array<string, array{0: string, 1: array<string, mixed>, 2: string}> */
    public static function refused(): array
    {
        $value = static fn (mixed $v): array => ['suggest' => [['value' => $v]]];

        return [
            'a signature' => ['signed', $value('Nadia'), 'never suggested'],
            'a declaration' => ['agree', $value(true), 'never suggested'],
            'a file' => ['permit_scan', $value('x'), 'never suggested'],
            'a quick answer on a declaration' => ['agree', ['quick' => [['text' => ['en' => 'Yes']]]], 'never suggested'],
            'a question the person must answer' => ['notes', ['own_answer' => true] + $value('None'), 'must answer this themselves'],
            'a choice that is not offered' => ['permit', $value('maybe'), 'would not accept'],
            'a question that is not there' => ['notes', ['suggest' => [['answer' => 'nobody']]], 'not another question'],
            'itself' => ['notes', ['suggest' => [['answer' => 'notes']]], 'not another question'],
            'a date on a text question' => ['notes', ['suggest' => [['date' => ['from' => 'today']]]], 'date question'],
            'an unknown account detail' => ['notes', ['suggest' => [['account' => 'profile.salary']]], 'must be one of'],
            'two sources at once' => ['notes', ['suggest' => [['value' => 'a', 'answer' => 'contact']]], 'exactly one'],
            'a spelling mistake' => ['notes', ['sugest' => []], 'not known'],
        ];
    }

    /**
     * @dataProvider refused
     * @param array<string, mixed> $set
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('refused')]
    public function testWhatCanNeverBeSuggestedIsRefused(string $key, array $set, string $says): void
    {
        $response = $this->api->replaceSuggestions($this->request(['fields' => [$key => $set]]), ['id' => (string) $this->formId]);
        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString($says, json_decode($response->getBody(), true)['error']);
        self::assertSame([], array_filter($this->suggestionsNow()));
    }

    public function testTwoQuestionsWaitingForEachOtherAreRefused(): void
    {
        $this->expectException(FormRejectedException::class);
        AnswerSuggestions::forForm($this->fields->listForForm(self::TENANT, $this->formId), [
            'starts' => ['suggest' => [['date' => ['from' => 'ends', 'years' => -1]]]],
            'ends' => ['suggest' => [['date' => ['from' => 'starts', 'years' => 1]]]],
        ]);
    }

    public function testTheBuilderIsToldWhichQuestionIsWrong(): void
    {
        $rows = $this->fields->listForForm(self::TENANT, $this->formId);
        $rows[4]['suggestions'] = ['suggest' => [['value' => 'maybe']]];
        $response = $this->api->replace($this->request(['fields' => $rows]), ['id' => (string) $this->formId]);
        self::assertSame(422, $response->getStatusCode());
        self::assertStringStartsWith('fields[4].', json_decode($response->getBody(), true)['error']);
    }

    public function testASuggestionThatHidesRequiredQuestionsIsWarnedAbout(): void
    {
        $no = $this->put(['check' => true, 'fields' => ['permit' => ['suggest' => [['value' => 'no']]]]]);
        self::assertSame([['field_key' => 'permit', 'value' => 'no', 'hides' => ['permit_number', 'permit_scan']]], $no['warnings']);
        self::assertSame([], $this->put(['check' => true, 'fields' => ['permit' => ['suggest' => [['value' => 'yes']]]]])['warnings']);
        $last = $this->put(['check' => true, 'fields' => ['permit' => ['suggest' => [['last_submission' => true]]]]]);
        self::assertNull($last['warnings'][0]['value']);
    }

    public function testEachPersonIsGivenOnlyTheirOwnDetails(): void
    {
        $this->put(['fields' => [
            'contact' => ['suggest' => [['account' => 'profile.display_name']]],
            'phone' => ['suggest' => [['last_submission' => true]]],
            'permit' => ['suggest' => [['last_submission' => true], ['value' => 'no']]],
            'ends' => ['suggest' => [['date' => ['from' => 'starts', 'years' => 1]]]],
        ]]);
        (new FormSubmissionRepository($this->pdo))->create(self::TENANT, $this->formId, 3, self::NADIA, null, ['phone' => '0790000001', 'permit' => 'gone'], null);

        $nadia = $this->rendered(self::NADIA);
        self::assertSame([['value' => 'Nadia']], $nadia['contact']['rules']);
        self::assertSame([['value' => '0790000001']], $nadia['phone']['rules']);
        // A choice the form no longer offers is passed over for the next rule.
        self::assertSame([['value' => 'no']], $nadia['permit']['rules']);
        self::assertSame([['date' => ['from' => 'starts', 'years' => 1]]], $nadia['ends']['rules']);

        $omar = $this->rendered(self::OMAR);
        self::assertSame([['value' => 'Omar']], $omar['contact']['rules']);
        self::assertArrayNotHasKey('phone', $omar);
        self::assertStringNotContainsString('0790000001', (string) json_encode($omar));

        $nobody = $this->rendered(null);
        self::assertSame(['ends', 'permit'], array_keys($nobody));
    }

    public function testNothingIsSuggestedWhereTheGuidedWayIsOff(): void
    {
        $this->put(['fields' => ['notes' => ['suggest' => [['value' => 'None']]]]]);
        $this->pdo->exec("UPDATE forms SET guided_fill = 'off' WHERE id = {$this->formId}");
        self::assertSame([], $this->rendered(self::NADIA));
    }

    public function testStoredSetupThatIsNoLongerAllowedIsLeftOut(): void
    {
        // Set up as text, then turned into a signature.
        $this->put(['fields' => ['notes' => ['suggest' => [['value' => 'None']]], 'ends' => ['suggest' => [['date' => ['from' => 'starts']]]]]]);
        $this->pdo->exec("UPDATE form_fields SET field_type = 'signature' WHERE field_key = 'notes'");
        $this->pdo->exec("DELETE FROM form_fields WHERE field_key = 'starts'");
        self::assertSame([], $this->rendered(self::NADIA));
    }

    public function testAStarterTextWithBlanksIsNotAnAnswer(): void
    {
        $this->put(['fields' => ['notes' => ['quick' => [['text' => ['en' => 'We expect ___ guests from ___.']]]]]]);
        $notes = array_values(array_filter($this->fields->listForForm(self::TENANT, $this->formId), static fn (array $f): bool => $f['field_key'] === 'notes'));
        self::assertSame(['notes' => 'We expect 40 guests.'], SubmissionValidator::validate($notes, ['notes' => 'We expect 40 guests.'])['values']);
        try {
            SubmissionValidator::validate($notes, ['notes' => 'We expect 40 guests from ___.']);
            self::fail('A blank was accepted');
        } catch (FormRejectedException $e) {
            self::assertSame('blank_left', $e->reason);
        }
        // A form with no starter texts takes underscores as before.
        $notes[0]['suggestions'] = null;
        self::assertSame(['notes' => 'a ___ b'], SubmissionValidator::validate($notes, ['notes' => 'a ___ b'])['values']);
    }

    public function testADraftRemembersWhatBecameOfEachSuggestion(): void
    {
        $roles = $this->createStub(RoleChecker::class);
        $drafts = new FormDraftsApiHandler($this->pdo, $this->forms, $this->fields, new FormDraftRepository($this->pdo), $roles, new FormUploadRepository($this->pdo));
        $request = $this->request([
            'data' => ['permit' => 'no', 'phone' => '1'],
            'suggested' => ['permit' => 'filled', 'phone' => 'changed', 'nobody' => 'filled', 'notes' => 'nonsense'],
            'page' => 'suggestion-page-0001',
            'seen' => null,
        ], self::NADIA);
        $saved = $this->body($drafts->save($request, ['id' => (string) $this->formId]));
        self::assertSame(['phone' => 'changed', 'permit' => 'filled'], $saved['suggested']);
        self::assertSame([], $this->body($drafts->save($this->request([
            'data' => ['phone' => '1'],
            'page' => 'suggestion-page-0001',
            'seen' => null,
        ], self::NADIA), ['id' => (string) $this->formId]))['suggested']);
    }

    public function testTheTestCountsWhatWasKeptAndChanged(): void
    {
        $runs = new GuidedRuns($this->pdo);
        $form = ['guided_share' => 99] + ($this->forms->find(self::TENANT, $this->formId) ?? []);
        foreach ([self::NADIA => [6, 1], self::OMAR => [3, 4]] as $person => [$kept, $changed]) {
            $run = $runs->open($form, $person, null, null);
            $report = GuidedRunReport::from(['started' => true, 'suggestions_kept' => $kept, 'suggestions_changed' => $changed]);
            self::assertInstanceOf(GuidedRunReport::class, $report);
            $report->apply($runs, $run, []);
            // The last word counts: these are totals, not what is new.
            $report->apply($runs, $runs->find(self::TENANT, $this->formId, $person, null) ?? [], []);
            $runs->submitted(self::TENANT, $this->formId, $person, null);
        }
        $this->pdo->exec("UPDATE form_guided_runs SET assigned = 'guided'");
        $results = GuidedResults::of($runs->listForForm(self::TENANT, $this->formId), [], time());
        self::assertSame(['forms' => 2, 'kept' => 9, 'changed' => 5, 'kept_each' => 4.5, 'changed_each' => 2.5], $results['guided']['suggestions']);
        self::assertNull($results['normal']['suggestions']);
        self::assertIsString(GuidedRunReport::from(['suggestions_kept' => 'no']));
    }

    public function testTheCommandLoadsAFileChecksItAndPrintsItBack(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'sug');
        file_put_contents($file, json_encode(['fields' => ['permit' => ['suggest' => [['value' => 'no']]]]]));
        $id = (string) $this->formId;
        self::assertStringContainsString('not saved', $this->command([$id, "--file={$file}", '--check']));
        self::assertNull($this->suggestionsNow()['permit']);
        $said = $this->command([$id, "--file={$file}"]);
        self::assertStringContainsString('1 questions suggested', $said);
        self::assertStringContainsString('leaves required questions unasked: permit_number, permit_scan', $said);
        self::assertSame(['permit' => ['suggest' => [['value' => 'no']]]], json_decode($this->command([$id]), true)['fields']);

        file_put_contents($file, json_encode(['fields' => ['nobody' => ['own_answer' => true]]]));
        self::assertStringContainsString('Nothing was changed. Not on this form: nobody', $this->command([$id, "--file={$file}"], 1));
        self::assertNotNull($this->suggestionsNow()['permit']);
        $this->command([$id, '--clear']);
        self::assertSame([], array_filter($this->suggestionsNow()));
        unlink($file);
    }

    /** @param list<string> $argv */
    private function command(array $argv, int $expected = 0): string
    {
        ob_start();
        $code = (new FormsSuggestionsCommand())->run($argv, fn (): PDO => $this->pdo);
        $said = (string) ob_get_clean();
        self::assertSame($expected, $code, $said);

        return $said;
    }

    /** @return array<string, mixed> */
    private function rendered(?int $profileId): array
    {
        $prefill = new PrefillResolver($this->pdo);
        $renderer = new FormRenderer($this->fields, $prefill, null, new SuggestionResolver($this->pdo, $prefill));
        $form = $this->forms->find(self::TENANT, $this->formId) ?? [];

        return (array) $renderer->suggestions(self::TENANT, $profileId, $form, $this->fields->listForForm(self::TENANT, $this->formId));
    }

    /** @return array<string, array<string, mixed>|null> */
    private function suggestionsNow(): array
    {
        return array_column($this->fields->listForForm(self::TENANT, $this->formId), 'suggestions', 'field_key');
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function put(array $body): array
    {
        return $this->body($this->api->replaceSuggestions($this->request($body), ['id' => (string) $this->formId]));
    }

    /** @param array<string, mixed> $body */
    private function request(array $body, ?int $profileId = null): Request
    {
        $request = new Request('PUT', '/', [], (string) json_encode($body));
        if ($profileId !== null) {
            $request->user = (object) ['profile_id' => $profileId];
        }

        return $request;
    }

    /** @return array<string, mixed> */
    private function body(Response $response): array
    {
        self::assertSame(200, $response->getStatusCode(), $response->getBody());

        return json_decode($response->getBody(), true)['data'];
    }
}
