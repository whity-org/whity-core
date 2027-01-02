<?php

declare(strict_types=1);

namespace Tests\Core\Form;

use Database\Migrations\AddFormUploadReplaces;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\CoordinatorFlow as Flow;
use Whity\Api\FormSubmissionsApiHandler;
use Whity\Core\Document\Routing\RouteAction;
use Whity\Core\Form\ChangedFiles;
use Whity\Core\Form\FormSubmissionRouteSubject;
use Whity\Core\Form\FormUploadRepository;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\Database;
use Whity\Storage\StorageDriverInterface;

/**
 * A reviewer sees which files changed since they last acted, and opens the earlier
 * ones (WHIT-2337). Runs on PostgreSQL too: {@see Flow} builds the schema with
 * SchemaFromMigrations.
 *
 * The coordinator reads first and passes it on; the head sends it back.
 */
final class ChangedFilesRealEngineTest extends TestCase
{
    private Flow $flow;
    private FormUploadRepository $uploads;
    private int $id;
    /** @var array<string, mixed> */
    private array $route;

    protected function setUp(): void
    {
        TenantContext::setTenantId(Flow::TENANT);
        $this->flow = new Flow();
        $this->flow->formId = $this->flow->form($this->flow->template([], 'Head sends back', ['allow_send_back' => true]), 'application');
        foreach (['papers', 'plan'] as $key) {
            $this->flow->fields->create(Flow::TENANT, $this->flow->formId, $key, 'file', ['en' => $key], null, false, [], ['maxFiles' => 5], null, null, null);
        }
        $this->uploads = new FormUploadRepository($this->flow->pdo);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testEachFileSaysWhatHappenedToIt(): void
    {
        [$a, $b, $c] = $this->sentWith(['papers' => ['a', 'b', 'c']]);
        $this->sendBack();
        $new = $this->upload('new');
        $better = $this->upload('better');
        $this->sendAgain(['budget' => '120', 'papers' => ['files' => [['file' => $better, 'replaces' => $a], ['keep' => $c], $new]]]);

        $changes = $this->changesFor(Flow::HEAD);

        self::assertSame(1, $changes['seen_version']);
        self::assertSame($this->flow->versions->recordedAt(Flow::TENANT, FormSubmissionRouteSubject::TYPE, $this->id, 1), $changes['seen_at']);
        $byKey = array_column($changes['changes'], null, 'key');
        self::assertSame(['key' => 'budget', 'before' => '100', 'after' => '120'], $byKey['budget']);
        self::assertSame(['a.pdf', 'b.pdf', 'c.pdf'], $byKey['papers']['before']);
        self::assertSame(['better.pdf', 'c.pdf', 'new.pdf'], $byKey['papers']['after']);
        self::assertSame([
            ['replaced', 'better.pdf', 'a.pdf'],
            ['unchanged', 'c.pdf', null],
            ['new', 'new.pdf', null],
            ['removed', 'b.pdf', null],
        ], self::words($byKey['papers']['files']));
        self::assertSame($a, $byKey['papers']['files'][0]['earlier']['id']);
        self::assertSame($b, $byKey['papers']['files'][3]['id']);
        self::assertStringNotContainsString('form-uploads', (string) json_encode($changes), 'no storage reference leaves the server');

        // Somebody who never acted gets no marks.
        self::assertSame([], $this->changesFor(Flow::MEMBER, true)['changes']);
    }

    /** What is approved is the version and its fingerprint: the same with the note and without it. */
    public function testTheNoteNeverTouchesTheSavedVersion(): void
    {
        $saved = [];
        foreach ([true, false] as $withNote) {
            [$a] = $this->sentWith(['papers' => ['a']]);
            $this->sendBack();
            $b = $this->upload('b', 'the same');
            $this->sendAgain(['papers' => ['files' => [$withNote ? ['file' => $b, 'replaces' => $a] : $b]]]);
            self::assertSame($withNote ? $a : null, $this->noteOn($b));
            $version = $this->flow->versions->listForSubject(Flow::TENANT, FormSubmissionRouteSubject::TYPE, $this->id)[1];
            $saved[] = [$version['data'], $version['content_hash'], (new FormSubmissionRouteSubject($this->flow->pdo))->snapshot(Flow::TENANT, $this->id)];
            // The same upload again, for the second submission.
            $this->flow->pdo->exec('DELETE FROM form_uploads');
            $this->flow->pdo->exec('DELETE FROM stored_files');
        }

        self::assertSame($saved[0], $saved[1]);
        self::assertStringNotContainsString('replace', (string) json_encode($saved));
    }

    public function testANoteIsWrittenOnlyWhereItIsTrue(): void
    {
        [$a, $b, $plan] = $this->sentWith(['papers' => ['a', 'b'], 'plan' => ['plan']]);
        $mine = [$this->id, $this->route];
        [$elsewhere] = $this->sentWith(['papers' => ['elsewhere']]);
        [$this->id, $this->route] = $mine;
        $this->sendBack();

        $files = ['files' => [['keep' => $b]]];
        $wrong = ['another question' => $plan, 'another submission' => $elsewhere, 'nothing' => 999999, 'still there' => $b];
        foreach ($wrong as $name => $id) {
            $files['files'][] = ['file' => $this->upload($name), 'replaces' => $id];
        }
        $this->sendAgain(['papers' => $files]);

        foreach (array_keys($wrong) as $name) {
            self::assertNull($this->noteOn($this->key($name)), $name);
        }
        self::assertSame(
            ['unchanged', 'new', 'new', 'new', 'new', 'removed'],
            array_column($this->filesFor(Flow::HEAD), 'status'),
        );
        self::assertSame($a, $this->filesFor(Flow::HEAD)[5]['id']);
    }

    /** An old page sends a reference with no word about it: nothing is guessed. */
    public function testTheOldWayOfReplacingStaysRemovedAndNew(): void
    {
        $this->sentWith(['plan' => ['a']]);
        $this->sendBack();
        $this->sendAgain(['plan' => $this->upload('b')]);

        self::assertSame([['new', 'b.pdf', null], ['removed', 'a.pdf', null]], self::words($this->filesFor(Flow::HEAD)));
    }

    public function testSeveralReplacementsLeadBackToTheFileTheySaw(): void
    {
        [$a] = $this->sentWith(['papers' => ['a']]);
        $this->sendBack();
        $b = $this->upload('b');
        $this->sendAgain(['papers' => ['files' => [['file' => $b, 'replaces' => $a]]]]);
        $this->sendBack();
        $this->sendAgain(['papers' => ['files' => [['file' => $this->upload('c'), 'replaces' => $this->idOf($b)]]]]);

        // The coordinator passed on the first version; the head read the second.
        self::assertSame([['replaced', 'c.pdf', 'a.pdf']], self::words($this->filesFor(Flow::COORDINATOR)));
        self::assertSame([['replaced', 'c.pdf', 'b.pdf']], self::words($this->filesFor(Flow::HEAD)));
    }

    public function testAnythingUnclearIsRemovedAndNewAndALoopEnds(): void
    {
        // 1 was replaced by 2 under another question only; here 3 came after 2 never was.
        self::assertSame(
            [['new', 'f3', null], ['removed', 'f1', null]],
            self::read([self::stored(1), self::stored(2, 1), self::stored(3, 2)], ['q'], [['q' => 'k1', 'other' => 'k1'], ['q' => 'k1', 'other' => 'k2'], ['q' => 'k3']]),
        );
        // Two say they took the same place: one of them did.
        self::assertSame(
            [['replaced', 'f2', 'f1'], ['new', 'f3', null]],
            self::read([self::stored(1), self::stored(2, 1), self::stored(3, 1)], ['q'], [['q' => 'k1'], ['q' => ['k2', 'k3']]]),
        );
        // Around and around.
        self::assertSame(
            [['new', 'f2', null], ['removed', 'f1', null]],
            self::read([self::stored(1), self::stored(2, 3), self::stored(3, 2)], ['q'], [['q' => 'k1'], ['q' => 'k3'], ['q' => 'k2']]),
        );
        // The same files in another order are no change, and a question that is gone shows no file.
        self::assertSame([], self::read([self::stored(1), self::stored(2)], ['q'], [['q' => ['k1', 'k2']], ['q' => ['k2', 'k1']]]));
        self::assertSame([], self::read([self::stored(1), self::stored(2)], [], [['q' => 'k1'], ['q' => 'k2']]));
    }

    /** @return array{id: int, storage_key: string, content_type: string, byte_size: int, client_filename: string|null, replaces_id: int|null} */
    private static function stored(int $id, ?int $replaces = null): array
    {
        return ['id' => $id, 'storage_key' => 'k' . $id, 'content_type' => 'application/pdf', 'byte_size' => 1, 'client_filename' => 'f' . $id, 'replaces_id' => $replaces];
    }

    /**
     * What happened to the files of question `q`.
     *
     * @param list<array{id: int, storage_key: string, content_type: string, byte_size: int, client_filename: string|null, replaces_id: int|null}> $uploads
     * @param list<string> $questions
     * @param non-empty-list<array<string, string|list<string>>> $versions
     * @return list<array{0: string, 1: string, 2: string|null}>
     */
    private static function read(array $uploads, array $questions, array $versions): array
    {
        $change = ['key' => 'q', 'before' => $versions[0]['q'] ?? null, 'after' => $versions[count($versions) - 1]['q'] ?? null];
        $changes = (new ChangedFiles($uploads))->in($questions, [$change], $versions);

        return $changes === [] ? [] : self::words($changes[0]['files'] ?? []);
    }

    public function testAnEarlierFileOpensForThoseWhoOpenTheFilesNowAndNobodyElse(): void
    {
        [$a] = $this->sentWith(['papers' => ['a', 'b']]);
        $this->sendBack();
        $loose = $this->upload('never sent');
        $this->sendAgain(['papers' => ['files' => [['file' => $this->upload('better'), 'replaces' => $a]]]]);
        $better = $this->idOf($this->key('better'));
        $mine = [$this->id, $this->route];
        [$elsewhere] = $this->sentWith(['papers' => ['elsewhere']]);
        [$this->id, $this->route] = $mine;

        $now = $this->open(Flow::HEAD, $better);
        $earlier = $this->open(Flow::HEAD, $a);
        self::assertSame([200, 'bytes of ' . $this->key('a')], [$earlier->getStatusCode(), $earlier->getBody()]);
        // The same headers, but for the name and the size.
        $headers = static fn (Response $answer): array => array_map(
            static fn (mixed $value): mixed => is_string($value) ? str_replace(['better', 'a.pdf'], ['x', 'x.pdf'], $value) : $value,
            array_diff_key($answer->getHeaders(), ['Content-Length' => 1]),
        );
        self::assertSame($headers($now), $headers($earlier));
        self::assertSame(200, $this->open(Flow::COORDINATOR, $a)->getStatusCode());

        $unknown = $this->open(Flow::HEAD, 999999);
        self::assertSame(404, $unknown->getStatusCode());
        foreach (['another submission' => $elsewhere, 'never in a sent version' => $this->idOf($loose)] as $case => $file) {
            self::assertSame([404, $unknown->getBody()], [$this->open(Flow::HEAD, $file)->getStatusCode(), $this->open(Flow::HEAD, $file)->getBody()], $case);
        }
        // Each as if the file had never been.
        foreach (['the applicant' => Flow::APPLICANT, 'somebody never asked' => Flow::MEMBER] as $case => $who) {
            self::assertSame(404, $this->open($who, $a)->getStatusCode(), $case);
            self::assertSame($this->open($who, 999999)->getBody(), $this->open($who, $a)->getBody(), $case);
        }

        // The question is no longer on the form: neither is its file, now or earlier.
        $this->flow->pdo->exec("DELETE FROM form_fields WHERE field_key = 'papers'");
        self::assertSame([404, 404], [$this->open(Flow::HEAD, $better)->getStatusCode(), $this->open(Flow::HEAD, $a)->getStatusCode()]);

        TenantContext::reset();
        TenantContext::setTenantId(Flow::OTHER);
        self::assertSame(404, $this->open(Flow::STRANGER, $a)->getStatusCode(), 'another workspace');
        self::assertSame(404, $this->open(Flow::HEAD, $a)->getStatusCode(), 'the same person in another workspace');
    }

    public function testAReviewerWhoseAccessEndedOpensNeither(): void
    {
        [$a] = $this->sentWith(['papers' => ['a']], false);
        $this->act(Flow::COORDINATOR, RouteAction::SENT_BACK);
        $this->sendAgain(['papers' => ['files' => [['file' => $this->upload('better'), 'replaces' => $a]]]]);
        $routeId = (int) $this->route['id'];
        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, $routeId, [Flow::REVIEWER], null, null);

        self::assertSame(200, $this->open(Flow::REVIEWER, $a)->getStatusCode());
        $asked = $this->flow->count('SELECT MAX(id) FROM route_opinions');
        self::assertTrue($this->flow->opinions->cancel(Flow::TENANT, Flow::COORDINATOR, $asked));

        $better = $this->idOf($this->key('better'));
        foreach ([$a, $better, 999999] as $file) {
            self::assertSame(404, $this->open(Flow::REVIEWER, $file)->getStatusCode());
        }
        self::assertSame($this->open(Flow::REVIEWER, 999999)->getBody(), $this->open(Flow::REVIEWER, $a)->getBody());
    }

    public function testTheMigrationAddsAnEmptyNoteTwiceOverAndTakesItAway(): void
    {
        $this->sentWith(['papers' => ['a']]);
        $pdo = $this->flow->pdo;
        $db = Database::withFactory(static fn (): PDO => $pdo);
        $there = static function () use ($pdo): bool {
            try {
                $pdo->query('SELECT replaces_id FROM form_uploads');

                return true;
            } catch (\PDOException) {
                return false;
            }
        };
        // Not in a transaction, as migrations run: the index is built beside the table's work.
        try {
            AddFormUploadReplaces::down($db);
            self::assertFalse($there());
            AddFormUploadReplaces::down($db);
        } finally {
            AddFormUploadReplaces::up($db);
        }
        AddFormUploadReplaces::up($db);
        self::assertTrue($there());
        self::assertSame(1, $this->flow->count('SELECT COUNT(*) FROM form_uploads WHERE replaces_id IS NULL'), 'files from before stay, with no note');
    }

    /**
     * Sent with these files, and passed on to the head.
     *
     * @param array<string, list<string>> $files question => names
     * @return list<int> their ids
     */
    private function sentWith(array $files, bool $passedOn = true): array
    {
        $form = $this->flow->forms->find(Flow::TENANT, $this->flow->formId);
        self::assertNotNull($form);
        $ids = $answers = [];
        foreach ($files as $question => $names) {
            foreach ($names as $name) {
                $answers[$question][] = $key = $this->upload($name);
                $ids[] = $this->idOf($key);
            }
        }
        $this->id = (int) $this->flow->issuer->submit(
            Flow::TENANT,
            Flow::APPLICANT,
            $form,
            $this->flow->fields->listForForm(Flow::TENANT, $this->flow->formId),
            ['subject' => 'Orbit study', 'budget' => '100'] + $answers,
        )['submission']['id'];
        $this->route = $this->flow->routeOf($this->id);
        if ($passedOn) {
            $this->act(Flow::COORDINATOR, RouteAction::FORWARDED);
        }

        return $ids;
    }

    private function sendBack(): void
    {
        $this->act(Flow::HEAD, RouteAction::SENT_BACK);
    }

    private function act(int $who, string $action): void
    {
        $this->flow->router->act(Flow::TENANT, $who, $this->route, $action, $action === RouteAction::SENT_BACK ? 'Say more.' : null, null, null);
    }

    /** @param array<string, mixed> $answers */
    private function sendAgain(array $answers): void
    {
        $sent = $this->handler()->resubmitMine(
            Flow::request('POST', '/x', Flow::APPLICANT, ['data' => $answers + ['subject' => 'Orbit study', 'budget' => '100']]),
            ['id' => (string) $this->id],
        );
        self::assertSame(200, $sent->getStatusCode(), $sent->getBody());
    }

    private function handler(): FormSubmissionsApiHandler
    {
        $storage = $this->createStub(StorageDriverInterface::class);
        $storage->method('get')->willReturnCallback(static fn (string $key): string => 'bytes of ' . $key);
        $f = $this->flow;

        return new FormSubmissionsApiHandler($f->forms, $f->fields, $f->submissions, $f->issuer, $this->uploads, $storage);
    }

    private function open(int $who, int $file): Response
    {
        return $this->flow->routesApi(submissions: $this->handler())->file(
            Flow::request('GET', '/x', $who),
            ['routeId' => (string) $this->route['id'], 'fileId' => (string) $file],
        );
    }

    /** @return array<string, mixed> */
    private function changesFor(int $who, bool $readsForms = false): array
    {
        $read = $this->flow->routesApi($readsForms, submissions: $this->handler())->bySubject(
            Flow::request('GET', '/x?subject_type=' . FormSubmissionRouteSubject::TYPE . '&subject_id=' . $this->id, $who),
        );
        self::assertSame(200, $read->getStatusCode(), $read->getBody());

        return Flow::body($read)['data']['routes'][0]['changes'];
    }

    /** @return list<array<string, mixed>> */
    private function filesFor(int $who): array
    {
        $changes = $this->changesFor($who)['changes'];
        self::assertCount(1, $changes);

        return $changes[0]['files'];
    }

    /**
     * @param list<array<string, mixed>> $files
     * @return list<array{0: string, 1: string, 2: ?string}>
     */
    private static function words(array $files): array
    {
        return array_map(static fn (array $file): array => [$file['status'], $file['filename'], $file['earlier']['filename'] ?? null], $files);
    }

    private function key(string $name): string
    {
        return 'tenants/1/form-uploads/1/' . md5($name) . '.pdf';
    }

    private function upload(string $name, ?string $bytes = null): string
    {
        $this->uploads->record(Flow::TENANT, [
            'form_id' => $this->flow->formId,
            'storage_key' => $this->key($name),
            'content_type' => 'application/pdf',
            'byte_size' => 9,
            'checksum_sha256' => hash('sha256', $bytes ?? $name),
            'client_filename' => $name . '.pdf',
            'uploaded_by_profile_id' => Flow::APPLICANT,
        ]);

        return $this->key($name);
    }

    private function idOf(string $key): int
    {
        return $this->flow->count("SELECT u.id FROM form_uploads u JOIN stored_files f ON f.id = u.stored_file_id WHERE f.storage_key = '" . $key . "'");
    }

    private function noteOn(string $key): ?int
    {
        $note = $this->flow->count("SELECT COALESCE(u.replaces_id, 0) FROM form_uploads u JOIN stored_files f ON f.id = u.stored_file_id WHERE f.storage_key = '" . $key . "'");

        return $note === 0 ? null : $note;
    }
}
