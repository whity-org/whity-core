<?php

declare(strict_types=1);

namespace Tests\Core\Form;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\CoordinatorFlow as Flow;
use Tests\Support\TwoConnections;
use Whity\Api\FormSubmissionChangesApiHandler;
use Whity\Api\FormSubmissionsApiHandler;
use Whity\Api\FormSubmissionWithdrawalApiHandler;
use Whity\Core\Document\DocumentRepository;
use Whity\Core\Document\DocumentWithdrawal;
use Whity\Core\Document\Routing\RouteAction;
use Whity\Core\Document\Routing\RouteVerdict;
use Whity\Core\Document\Routing\RoutingRejectedException;
use Whity\Core\Document\Routing\RouteRecipientRepository;
use Whity\Core\Document\Routing\RouteRepository;
use Whity\Core\Document\RouteTemplate\RouteTemplateRepository;
use Whity\Core\Form\FormFieldRepository;
use Whity\Core\Form\FormSubmissionRepository;
use Whity\Core\Form\FormUploadRepository;
use Whity\Core\Form\SubmissionChanges;
use Whity\Core\Form\SubmissionIssuer;
use Whity\Core\Form\UnsentFiles;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Core\Tenant\WorkspaceData;
use Whity\Storage\StorageDriverInterface;

/**
 * Changes to a returned submission that its sender has not sent yet (WHIT-2110):
 * kept for that person only, never overwritten by another open page unsaid, and
 * gone once the submission is sent or withdrawn.
 *
 * GitHub runs this on PostgreSQL too because it names SchemaFromMigrations, which
 * {@see Flow} builds it with: the test with two connections runs only there.
 */
final class SubmissionChangesRealEngineTest extends TestCase
{
    use TwoConnections;

    private const LAPTOP = 'laptop-page-1';
    private const PHONE = 'phone-page-1';

    private Flow $flow;
    private int $id;
    /** @var array<string, mixed> */
    private array $route;

    protected function setUp(): void
    {
        TenantContext::setTenantId(Flow::TENANT);
        $this->flow = new Flow();
        $this->flow->fields->create(Flow::TENANT, $this->flow->formId, 'plan', 'file', ['en' => 'Plan'], null, false, [], [], null, null, null);
        [$this->id, $this->route] = $this->flow->send();
        $this->sendBack();
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testTheirChangesAreThereAgainAndTheReviewersStillSeeWhatWasSent(): void
    {
        self::assertNull(self::data($this->show()));

        $saved = $this->save(self::LAPTOP, null, ['subject' => 'Orbit study two', 'budget' => ''], 3);

        self::assertSame(200, $saved->getStatusCode(), $saved->getBody());
        $kept = self::data($this->show());
        // PostgreSQL keeps the keys in an order of its own.
        self::assertEquals(['subject' => 'Orbit study two', 'budget' => ''], $kept['data'] ?? null);
        self::assertSame(3, $kept['step'] ?? null);
        self::assertSame(self::version($saved), $kept['version'] ?? null);

        self::assertSame('Orbit study', $this->sent()['subject']);
        self::assertStringNotContainsString('two', (string) json_encode($this->flow->submissions->find(Flow::TENANT, $this->id)));
        self::assertSame(0, $this->flow->count("SELECT COUNT(*) FROM audit_log WHERE CAST(metadata AS TEXT) LIKE '%study two%'"));
    }

    public function testNobodyElseReadsWritesOrRemovesThem(): void
    {
        $this->save(self::LAPTOP, null, ['subject' => 'Mine']);

        foreach ([Flow::COORDINATOR, Flow::REVIEWER, Flow::HEAD, Flow::MEMBER] as $other) {
            self::assertSame(404, $this->show($other)->getStatusCode());
            self::assertSame(404, $this->save(self::PHONE, null, ['subject' => 'Theirs'], null, $other)->getStatusCode());
            self::assertSame(404, $this->remove(self::PHONE, null, $other)->getStatusCode());
        }
        TenantContext::reset();
        TenantContext::setTenantId(Flow::OTHER);
        self::assertSame(404, $this->show()->getStatusCode());
        TenantContext::reset();
        TenantContext::setTenantId(Flow::TENANT);

        // An app signed in as them is not them.
        $request = Flow::request('GET', '/x', Flow::APPLICANT);
        $request->user = (object) ['profile_id' => Flow::APPLICANT, 'type' => 'mcp'];
        self::assertSame(403, $this->api()->show($request, ['id' => (string) $this->id])->getStatusCode());

        self::assertSame(['subject' => 'Mine'], self::data($this->show())['data'] ?? null);
        self::assertArrayHasKey('form_submission_changes', WorkspaceData::notExported());
    }

    /** A submission can be given to somebody else to change: each has their own, and sending ends both. */
    public function testSomebodyItWasGivenToKeepsTheirOwn(): void
    {
        $changes = new SubmissionChanges($this->flow->pdo);
        $this->save(self::LAPTOP, null, ['subject' => 'First sender']);

        self::assertNull($changes->find(Flow::TENANT, Flow::MEMBER, $this->id));
        self::assertTrue($changes->save(Flow::TENANT, Flow::MEMBER, $this->id, ['subject' => 'Given to'], null, self::PHONE, null));
        self::assertTrue($changes->save(Flow::TENANT, Flow::MEMBER, $this->id, ['subject' => 'Given to, again'], null, self::PHONE, null));
        self::assertSame(['subject' => 'Given to, again'], $changes->find(Flow::TENANT, Flow::MEMBER, $this->id)['data'] ?? null);
        self::assertSame(['subject' => 'First sender'], self::data($this->show())['data'] ?? null);

        self::assertSame(200, $this->remove(self::LAPTOP, null)->getStatusCode());
        self::assertSame(1, $this->rows());
        self::assertNotNull($changes->find(Flow::TENANT, Flow::MEMBER, $this->id));

        self::assertSame(200, $this->sendAgain(['subject' => 'Sent'], self::LAPTOP, null)->getStatusCode());
        self::assertSame(0, $this->rows());
    }

    /** The first sender left with changes unsent, and the submission is somebody else's to change now. */
    public function testWhoeverItIsGivenToStartsFromWhatWasSentAndCanSend(): void
    {
        $this->save(self::LAPTOP, null, ['subject' => 'Never sent']);
        $this->senderLeaves();
        $step = $this->flow->recipients->stuckSteps(Flow::TENANT, (int) $this->route['id'])[0]['step_id'];
        $moved = $this->flow->routesApi(true)->moveTo(
            Flow::request('POST', '/x', Flow::HEAD, ['step_id' => $step, 'profile_id' => Flow::MEMBER, 'reason' => 'They left']),
            ['routeId' => (string) $this->route['id']],
        );
        self::assertSame(200, $moved->getStatusCode(), $moved->getBody());

        $shown = $this->show(Flow::MEMBER);
        self::assertSame(200, $shown->getStatusCode(), $shown->getBody());
        self::assertNull(self::data($shown), 'nothing of the first sender is shown');
        self::assertStringNotContainsString('Never sent', $shown->getBody());
        $saved = $this->save(self::PHONE, null, ['subject' => 'Theirs'], null, Flow::MEMBER);
        self::assertSame(200, $saved->getStatusCode(), $saved->getBody());
        self::assertSame(200, $this->sendAgain(['subject' => 'Theirs'], self::PHONE, self::version($saved), Flow::MEMBER)->getStatusCode());

        self::assertSame('Theirs', $this->sent()['subject']);
        self::assertSame(0, $this->rows());
    }

    /** Nobody is given it: an administrator ends it, and what was never sent goes with it. */
    public function testEndingItTakesUnsentChangesAlong(): void
    {
        $changes = new SubmissionChanges($this->flow->pdo);
        [$other] = $this->flow->send();
        self::assertTrue($changes->save(Flow::TENANT, Flow::APPLICANT, $other, ['subject' => 'Another form'], null, self::PHONE, null));
        $this->save(self::LAPTOP, null, ['subject' => 'Never sent']);
        $this->senderLeaves();
        $end = fn (string $reason): int => $this->flow->routesApi(true)->end(
            Flow::request('POST', '/x', Flow::HEAD, ['reason' => $reason]),
            ['routeId' => (string) $this->route['id']],
        )->getStatusCode();

        self::assertSame(422, $end(' '));
        self::assertNotNull($changes->find(Flow::TENANT, Flow::APPLICANT, $this->id), 'It was not ended.');

        self::assertSame(200, $end('No longer needed'));
        self::assertNull($changes->find(Flow::TENANT, Flow::APPLICANT, $this->id));
        self::assertNotNull($changes->find(Flow::TENANT, Flow::APPLICANT, $other), 'Only the one that ended.');
    }

    /** Ended and deleted together, or neither: what fails after both puts both back. */
    public function testEndingAndDeletingHappenTogetherOrNotAtAll(): void
    {
        $this->save(self::LAPTOP, null, ['subject' => 'Never sent']);
        $this->senderLeaves();
        $f = $this->flow;
        $ended = fn (): int => $f->count('SELECT COUNT(*) FROM form_submissions WHERE withdrawn_at IS NOT NULL AND id = ' . $this->id);

        $inside = $failed = null;
        try {
            $f->router->endSentBack(Flow::TENANT, Flow::HEAD, $this->route, 'No longer needed', function () use ($f, $ended, &$inside): bool {
                $f->submissions->markEnded(Flow::TENANT, $this->id, Flow::HEAD);
                $inside = [$ended(), $this->rows()];

                throw new \DomainException('The rest failed.');
            });
        } catch (\Throwable $e) {
            $failed = $e->getMessage();
        }

        self::assertSame('The rest failed.', $failed);
        self::assertSame([1, 0], $inside, 'Both had happened when the rest failed.');
        self::assertSame([0, 1], [$ended(), $this->rows()]);
        self::assertTrue($f->holds($this->route, Flow::APPLICANT));
    }

    public function testASecondPageIsToldAndNothingIsOverwritten(): void
    {
        $first = $this->save(self::LAPTOP, null, ['subject' => 'From the laptop']);

        // The phone was opened before the laptop saved.
        $refused = $this->save(self::PHONE, null, ['subject' => 'From the phone']);
        self::assertSame([409, 'changed_elsewhere'], self::refusal($refused));
        self::assertSame([409, 'changed_elsewhere'], self::refusal($this->remove(self::PHONE, null)));
        self::assertSame([409, 'changed_elsewhere'], self::refusal($this->sendAgain(['subject' => 'From the phone'], self::PHONE, null)));
        self::assertSame(['subject' => 'From the laptop'], self::data($this->show())['data'] ?? null);
        self::assertSame('Orbit study', $this->sent()['subject']);

        // Having read what is there, it goes on, and now the laptop is the one behind.
        $second = $this->save(self::PHONE, self::version($first), ['subject' => 'From the phone']);
        self::assertSame(200, $second->getStatusCode());
        self::assertSame([409, 'changed_elsewhere'], self::refusal($this->save(self::LAPTOP, self::version($first), ['subject' => 'Late'])));

        // The page that saved last may save again, also when the answer never reached it.
        self::assertSame(200, $this->save(self::PHONE, self::version($first), ['subject' => 'Once more'])->getStatusCode());
        self::assertSame(['subject' => 'Once more'], self::data($this->show())['data'] ?? null);
    }

    public function testThrownAwayOnOnePageIsNotBroughtBackByAnother(): void
    {
        $version = self::version($this->save(self::LAPTOP, null, ['subject' => 'Changed']));
        self::assertSame(200, $this->remove(self::PHONE, $version)->getStatusCode());

        self::assertSame([409, 'changed_elsewhere'], self::refusal($this->save(self::LAPTOP, $version, ['subject' => 'Changed again'])));
        self::assertNull(self::data($this->show()));
    }

    public function testSendingUsesWhatIsOnTheScreenAndTheCopyGoes(): void
    {
        $version = self::version($this->save(self::LAPTOP, null, ['subject' => 'An earlier word']));

        $sent = $this->sendAgain(['subject' => 'The last word', 'budget' => '9'], self::LAPTOP, $version);

        self::assertSame(200, $sent->getStatusCode(), $sent->getBody());
        self::assertSame('The last word', $this->sent()['subject']);
        self::assertSame(0, $this->rows());
        // Nothing waits for them now, so a late save has nowhere to land.
        self::assertSame([409, 'not_sent_back'], self::refusal($this->save(self::LAPTOP, $version, ['subject' => 'Late'])));

        // Sent back once more, it opens with what was sent.
        $this->sendBack();
        self::assertNull(self::data($this->show()));
    }

    public function testARefusedSendKeepsTheCopy(): void
    {
        $version = self::version($this->save(self::LAPTOP, null, ['subject' => '', 'budget' => '9']));

        self::assertSame(422, $this->sendAgain(['subject' => ''], self::LAPTOP, $version)->getStatusCode());
        self::assertSame(1, $this->rows());
    }

    /** Refusing comes after it was sent again, and that already removed them. */
    public function testARefusedSubmissionHasNone(): void
    {
        $f = $this->flow;
        $version = self::version($this->save(self::LAPTOP, null, ['subject' => 'Changed']));
        foreach ([Flow::COORDINATOR, Flow::HEAD] as $reviewer) {
            foreach ([[RouteAction::ACKNOWLEDGED, RouteVerdict::REJECTED], [RouteAction::TAKEN_BACK, null]] as [$action, $verdict]) {
                try {
                    $f->router->act(Flow::TENANT, $reviewer, $this->route, $action, 'No.', $verdict);
                    self::fail('It waits for its sender, so nobody else may move or end it.');
                } catch (RoutingRejectedException) {
                }
            }
        }
        self::assertSame(1, $this->rows());

        self::assertSame(200, $this->sendAgain(['subject' => 'Changed'], self::LAPTOP, $version)->getStatusCode());
        $f->router->act(Flow::TENANT, Flow::COORDINATOR, $this->route, RouteAction::FORWARDED, null);
        $f->router->act(Flow::TENANT, Flow::HEAD, $this->route, RouteAction::ACKNOWLEDGED, 'Not this year.', RouteVerdict::REJECTED);

        self::assertSame(0, $this->rows());
        self::assertSame([409, 'not_sent_back'], self::refusal($this->save(self::LAPTOP, $version, ['subject' => 'Late'])));
        self::assertSame(409, $this->show()->getStatusCode());
        self::assertSame(0, $this->rows());
    }

    public function testWithdrawingOrDeletingTheSubmissionTakesThemAlong(): void
    {
        $this->save(self::LAPTOP, null, ['subject' => 'Changed']);
        $f = $this->flow;
        $withdrawn = (new FormSubmissionWithdrawalApiHandler(
            $f->pdo,
            $f->submissions,
            new DocumentRepository($f->pdo),
            (new \ReflectionClass(DocumentWithdrawal::class))->newInstanceWithoutConstructor(),
            null,
            $f->routes,
            $f->recipients,
            $f->events,
        ))->withdraw(Flow::request('POST', '/x', Flow::APPLICANT), ['id' => (string) $this->id]);
        self::assertSame(200, $withdrawn->getStatusCode(), $withdrawn->getBody());
        self::assertSame(0, $this->rows());
        self::assertSame([409, 'not_sent_back'], self::refusal($this->save(self::LAPTOP, null, ['subject' => 'Late'])));

        [$this->id, $this->route] = $f->send();
        $this->sendBack();
        $this->save(self::LAPTOP, null, ['subject' => 'Changed']);
        self::assertSame(1, $this->rows());
        if ($f->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $f->pdo->exec('PRAGMA foreign_keys = ON');
        }
        $f->pdo->exec('DELETE FROM form_submissions WHERE id = ' . $this->id);
        self::assertSame(0, $this->rows());
    }

    public function testAFileInUnsentChangesIsInUseUntilItIsSent(): void
    {
        $uploads = new FormUploadRepository($this->flow->pdo);
        $kept = $this->upload($uploads, 'plan.pdf', Flow::APPLICANT);
        $loose = $this->upload($uploads, 'loose.pdf', Flow::APPLICANT);
        $foreign = $this->upload($uploads, 'other.pdf', Flow::COORDINATOR);

        self::assertSame([422, 'bad_file_reference'], self::refusal($this->save(self::LAPTOP, null, ['plan' => $foreign])));
        $version = self::version($this->save(self::LAPTOP, null, ['subject' => 'With a plan', 'plan' => $kept]));
        // However long ago that was.
        $this->flow->pdo->exec("UPDATE form_submission_changes SET updated_at = '2020-01-01 00:00:00'");
        $this->flow->pdo->exec("UPDATE form_uploads SET created_at = '2020-01-01 00:00:00'");

        $swept = [];
        $uploads->sweepUnclaimed(static function (string $key) use (&$swept): void {
            $swept[] = $key;
        }, 3600);

        self::assertContains($loose, $swept);
        self::assertNotContains($kept, $swept);
        $shown = self::data($this->show());
        self::assertSame($kept, $shown['data']['plan'] ?? null);
        self::assertSame(['filename' => 'plan.pdf', 'byte_size' => 9], $shown['files'][$kept] ?? null);

        self::assertSame(200, $this->sendAgain(['subject' => 'With a plan', 'plan' => $kept], self::LAPTOP, $version)->getStatusCode());
        $this->sendBack();
        // The file on it now stays without being named again.
        $this->save(self::LAPTOP, null, ['subject' => 'With a plan', 'plan' => true]);
        self::assertTrue(self::data($this->show())['data']['plan'] ?? null);
    }

    public function testWhatIsNotAnAnswerIsRefused(): void
    {
        self::assertSame(422, $this->save('x', null, ['subject' => 'A'])->getStatusCode());
        self::assertSame(422, $this->save(self::LAPTOP, 'not-a-version', ['subject' => 'A'])->getStatusCode());
        self::assertSame([422, 'draft_too_large'], self::refusal($this->save(self::LAPTOP, null, ['subject' => str_repeat('a', 300 * 1024)])));
        self::assertSame(200, $this->save(self::LAPTOP, null, ['nobody_asked' => 'A'])->getStatusCode());
        self::assertSame([], self::data($this->show())['data'] ?? null);
    }

    /** Two pages at the same instant, each on a connection of its own. */
    public function testTwoPagesAtOnceOnPostgres(): void
    {
        $one = $this->flow->pdo;
        if ($one->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            self::markTestSkipped('Needs PostgreSQL: two connections that write at the same time.');
        }
        $two = $this->secondConnection($one);
        $changes = new SubmissionChanges($one);

        // The laptop is saving; the phone, which saw nothing either, waits for it.
        $one->beginTransaction();
        $changes->lock(Flow::TENANT, $this->id);
        self::assertTrue($changes->save(Flow::TENANT, Flow::APPLICANT, $this->id, ['subject' => 'Laptop'], null, self::LAPTOP, null));
        $two->exec("SET statement_timeout = '300ms'");
        self::assertSame(500, $this->save(self::PHONE, null, ['subject' => 'Phone'], null, Flow::APPLICANT, $two)->getStatusCode(), 'it waited');
        $two->exec('SET statement_timeout = 0');
        $one->commit();
        self::assertSame([409, 'changed_elsewhere'], self::refusal($this->save(self::PHONE, null, ['subject' => 'Phone'], null, Flow::APPLICANT, $two)));

        // The write itself refuses too, whatever was read before it.
        self::assertFalse((new SubmissionChanges($two))->save(Flow::TENANT, Flow::APPLICANT, $this->id, ['subject' => 'Phone'], null, self::PHONE, null));
        self::assertSame(['subject' => 'Laptop'], self::data($this->show())['data'] ?? null);

        // The laptop is sending; a save from the phone waits, then finds nothing to change.
        $one->beginTransaction();
        $this->flow->resubmit($this->id);
        $two->exec("SET statement_timeout = '300ms'");
        self::assertSame(500, $this->save(self::PHONE, null, ['subject' => 'Phone'], null, Flow::APPLICANT, $two)->getStatusCode(), 'it waited');
        $two->exec('SET statement_timeout = 0');
        $one->commit();
        self::assertSame([409, 'not_sent_back'], self::refusal($this->save(self::PHONE, null, ['subject' => 'Phone'], null, Flow::APPLICANT, $two)));
        self::assertSame(0, $this->rows());
    }

    private function senderLeaves(): void
    {
        $this->flow->pdo->exec("UPDATE memberships SET status = 'suspended' WHERE tenant_id = 1 AND profile_id = " . Flow::APPLICANT);
    }

    private function sendBack(): void
    {
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $this->route, RouteAction::SENT_BACK, 'Say more.', null, null);
    }

    private function api(?PDO $on = null): FormSubmissionChangesApiHandler
    {
        $pdo = $on ?? $this->flow->pdo;
        $submissions = new FormSubmissionRepository($pdo);
        $uploads = new FormUploadRepository($pdo);

        return new FormSubmissionChangesApiHandler(
            $pdo,
            $submissions,
            new FormFieldRepository($pdo),
            new SubmissionChanges($pdo),
            new SubmissionIssuer(
                $pdo,
                $submissions,
                new RouteTemplateRepository($pdo),
                $this->flow->routerOn($pdo),
                $uploads,
                new RouteRepository($pdo),
                new RouteRecipientRepository($pdo),
            ),
            new UnsentFiles($uploads),
        );
    }

    private function show(int $by = Flow::APPLICANT): Response
    {
        return $this->api()->show(Flow::request('GET', '/x', $by), ['id' => (string) $this->id]);
    }

    /** @param array<string, mixed> $data */
    private function save(string $page, ?string $seen, array $data, ?int $step = null, int $by = Flow::APPLICANT, ?PDO $on = null): Response
    {
        $request = Flow::request('PUT', '/x', $by, ['data' => (object) $data, 'step' => $step, 'page' => $page, 'seen' => $seen]);

        return $this->api($on)->save($request, ['id' => (string) $this->id]);
    }

    private function remove(string $page, ?string $seen, int $by = Flow::APPLICANT): Response
    {
        $query = http_build_query(array_filter(['page' => $page, 'seen' => $seen]));

        return $this->api()->delete(Flow::request('DELETE', '/x?' . $query, $by), ['id' => (string) $this->id]);
    }

    /** @param array<string, mixed> $data */
    private function sendAgain(array $data, string $page, ?string $seen, int $by = Flow::APPLICANT): Response
    {
        $f = $this->flow;
        $handler = new FormSubmissionsApiHandler($f->forms, $f->fields, $f->submissions, $f->issuer, new FormUploadRepository($f->pdo), $this->createStub(StorageDriverInterface::class));

        return $handler->resubmitMine(
            Flow::request('PUT', '/x', $by, ['data' => $data, 'page' => $page, 'seen' => $seen]),
            ['id' => (string) $this->id],
        );
    }

    private function upload(FormUploadRepository $uploads, string $name, int $by): string
    {
        $key = 'tenants/1/form-uploads/' . $this->flow->formId . '/' . md5($name) . '.pdf';
        $uploads->record(Flow::TENANT, [
            'form_id' => $this->flow->formId,
            'storage_key' => $key,
            'content_type' => 'application/pdf',
            'byte_size' => 9,
            'checksum_sha256' => hash('sha256', $name),
            'client_filename' => $name,
            'uploaded_by_profile_id' => $by,
        ]);

        return $key;
    }

    private function rows(): int
    {
        return $this->flow->count('SELECT COUNT(*) FROM form_submission_changes');
    }

    /** @return array<string, mixed> The answers the reviewers read. */
    private function sent(): array
    {
        $submission = $this->flow->submissions->find(Flow::TENANT, $this->id);

        return is_array($submission['data'] ?? null) ? $submission['data'] : [];
    }

    /** @return array<string, mixed>|null */
    private static function data(Response $response): ?array
    {
        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        $data = Flow::body($response)['data'] ?? null;

        return is_array($data) ? $data : null;
    }

    private static function version(Response $saved): string
    {
        return (string) (self::data($saved)['version'] ?? '');
    }

    /** @return array{0: int, 1: mixed} */
    private static function refusal(Response $response): array
    {
        return [$response->getStatusCode(), Flow::body($response)['details']['reason'] ?? null];
    }
}
