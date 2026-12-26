<?php

declare(strict_types=1);

namespace Tests\Core\Document\Opinion;

use Database\Migrations\CreateRouteOpinions;
use PHPUnit\Framework\TestCase;
use Tests\Support\CoordinatorFlow as Flow;
use Tests\Support\GrantedPermissions;
use Whity\Api\FormPrintoutsApiHandler;
use Whity\Core\Document\Embed\DocumentEmbedRegistry;
use Whity\Core\Document\Fields\DocumentFieldRegistry;
use Whity\Core\Document\Opinion\OpinionNotifier;
use Whity\Core\Document\Opinion\OpinionsInboxSource;
use Whity\Core\Document\Print\SourceDocumentPrinter;
use Whity\Core\Document\Routing\RouteAction;
use Whity\Core\Document\Routing\RouteResume;
use Whity\Core\Document\Routing\RouteStepOpinions;
use Whity\Core\Document\Routing\RouteVerdict;
use Whity\Core\Document\Routing\RoutingRejectedException;
use Whity\Core\Form\Print\FormPrintoutService;
use Whity\Core\Request;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\Database;

/**
 * WHIT-1712: a coordinator asks named reviewers for opinions, on SQLite and on
 * real PostgreSQL when PHPUNIT_PG_DSN is set.
 */
final class RouteOpinionsRealEngineTest extends TestCase
{
    private Flow $flow;

    protected function setUp(): void
    {
        $this->flow = new Flow();
        TenantContext::setTenantId(Flow::TENANT);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testTheWholeRoundFromAskingToTheHeadsApproval(): void
    {
        [$submission, $route] = $this->flow->send();
        $routeId = (int) $route['id'];
        // Only the coordinators have it.
        self::assertTrue($this->flow->holds($route, Flow::COORDINATOR));
        self::assertTrue($this->flow->holds($route, Flow::COORDINATOR_TWO));
        self::assertFalse($this->flow->holds($route, Flow::REVIEWER));

        $view = $this->view($routeId);
        self::assertTrue($view['can_ask']);
        self::assertSame(7, $view['default_days']);
        self::assertSame(['Reviewer Dana', 'Reviewer Omar'], array_column($view['reviewers'], 'name'));

        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, $routeId, [Flow::REVIEWER], null, 'Is the budget right?');
        // More later, with their own time.
        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, $routeId, [Flow::REVIEWER_TWO], 3, null);
        $view = $this->view($routeId);
        self::assertSame([], $view['reviewers'], 'both were asked');
        self::assertSame(['2026-12-28 09:00:00', '2026-12-24 09:00:00'], array_column($view['opinions'], 'due_at'));

        [$first, $second] = array_column($view['opinions'], 'id');
        $this->answer($first, Flow::REVIEWER, 'The budget is too low.');
        $this->answer($second, Flow::REVIEWER_TWO, 'The subject is unclear.');
        $view = $this->view($routeId);
        self::assertSame(2, $view['undecided']);
        self::assertSame('', $view['note'], 'nothing reaches the note before the coordinator chose it');

        $this->decide($first, 'edited', 'Please raise the budget.');
        $this->decide($second, 'kept');
        $view = $this->view($routeId);
        self::assertSame(0, $view['undecided']);
        self::assertSame("Please raise the budget.\n\nThe subject is unclear.", $view['note']);
        self::assertSame(['original', 'edited'], array_column($view['opinions'][0]['history'], 'kind'));
        self::assertSame('The budget is too low.', $view['opinions'][0]['history'][0]['text'], 'the original stays');
        self::assertSame('Coordinator Rana', $view['opinions'][0]['history'][1]['by']['name']);

        // Back to the applicant, then back to the coordinators only.
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::SENT_BACK, $view['note'], null, RouteResume::SENDER);
        self::assertFalse($this->flow->holds($route, Flow::COORDINATOR_TWO));
        $this->flow->resubmit($submission);
        $route = $this->flow->routeOf($submission);
        self::assertSame($routeId, (int) $route['id']);
        self::assertTrue($this->flow->holds($route, Flow::COORDINATOR));
        self::assertFalse($this->flow->holds($route, Flow::HEAD));
        $view = $this->view($routeId);
        self::assertSame('', $view['note'], 'the first round is not sent twice');
        self::assertTrue($view['opinions'][0]['used']);
        self::assertSame('Please raise the budget.', $view['opinions'][0]['text'], 'and stays readable');
        $this->refused(fn () => $this->decide($first, 'removed'), 'earlier round');

        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::FORWARDED, 'Ready.');
        self::assertFalse($this->flow->holds($route, Flow::COORDINATOR_TWO), 'one coordinator is enough');
        self::assertTrue($this->flow->holds($route, Flow::HEAD));

        // The head returns it with an internal note, gets it back, and approves.
        $this->flow->router->act(Flow::TENANT, Flow::HEAD, $route, RouteAction::RETURNED, 'Check the dates (internal).');
        self::assertTrue($this->flow->holds($route, Flow::COORDINATOR));
        self::assertTrue($this->view($routeId)['can_ask']);
        self::assertStringNotContainsString('internal', (string) json_encode($this->flow->progress->forSubmission(
            Flow::TENANT,
            $this->flow->submissions->find(Flow::TENANT, $submission) ?? [],
            Flow::APPLICANT
        )));
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::FORWARDED, null);
        $this->flow->router->act(Flow::TENANT, Flow::HEAD, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);
        $done = $this->flow->submissions->find(Flow::TENANT, $submission);
        self::assertSame('completed', $done['state'] ?? null);
    }

    public function testAReviewerReadsTheSubmissionAndTheirOwnOpinionAndNothingElse(): void
    {
        [$submission, $route] = $this->flow->send();
        $routeId = (int) $route['id'];
        $path = '/api/routes?subject_type=form_submission&subject_id=' . $submission;
        self::assertSame(404, $this->flow->routesApi()->bySubject(Flow::request('GET', $path, Flow::REVIEWER))->getStatusCode());

        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::NOTED, 'Secret trail note');
        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, $routeId, [Flow::REVIEWER, Flow::REVIEWER_TWO], null, null);
        [$first, $second] = array_column($this->view($routeId)['opinions'], 'id');
        $this->answer($second, Flow::REVIEWER_TWO, 'Second reviewer words');

        // With forms:read too: being asked never opens the trail, and neither does that.
        foreach ([false, true] as $readsForms) {
            $api = $this->flow->routesApi($readsForms);
            $response = $api->bySubject(Flow::request('GET', $path, Flow::REVIEWER));
            self::assertSame(200, $response->getStatusCode());
            $data = Flow::body($response)['data'];
            self::assertSame([], $data['routes']);
            self::assertSame([], $data['people']);
            self::assertSame(['en' => 'Grant request'], $data['subject']['names']);
            self::assertCount(1, $data['my_opinions']);
            self::assertSame('Coordinator Rana', $data['my_opinions'][0]['requested_by']);
            foreach (['Secret trail note', 'Second reviewer words', 'Reviewer Dana'] as $hidden) {
                self::assertStringNotContainsString($hidden, $response->getBody());
            }
            $act = Flow::request('POST', "/api/routes/{$routeId}/actions", Flow::REVIEWER, ['action' => 'noted', 'note' => 'Hello']);
            self::assertSame(404, $api->act($act, ['routeId' => (string) $routeId])->getStatusCode());
            self::assertSame(404, $api->finalDocument(Flow::request('GET', '/x', Flow::REVIEWER), ['routeId' => (string) $routeId])->getStatusCode());
        }
        // The coordinator's list is not theirs, nor another reviewer's request.
        $list = $this->flow->opinionsApi()->list(Flow::request('GET', '/x', Flow::REVIEWER), ['routeId' => (string) $routeId]);
        self::assertSame(404, $list->getStatusCode());
        self::assertFalse($this->flow->opinions->answer(Flow::TENANT, Flow::REVIEWER, $second, 'Not mine'));
        self::assertFalse($this->flow->opinions->decide(Flow::TENANT, Flow::REVIEWER, $second, 'removed', null));
        self::assertFalse($this->flow->opinions->cancel(Flow::TENANT, Flow::REVIEWER, $first));

        // After answering they still read it; after a cancelled request they don't.
        $this->answer($first, Flow::REVIEWER, 'Fine.');
        self::assertSame(200, $this->flow->routesApi()->bySubject(Flow::request('GET', $path, Flow::REVIEWER))->getStatusCode());
        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, $routeId, [Flow::REVIEWER_TWO], null, null);
        self::assertSame(200, $this->flow->routesApi()->bySubject(Flow::request('GET', $path, Flow::REVIEWER_TWO))->getStatusCode());
    }

    public function testNeitherTheApplicantNorTheHeadNorAStrangerReadsOpinions(): void
    {
        [$submission, $route] = $this->flow->send();
        $routeId = (int) $route['id'];
        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, $routeId, [Flow::REVIEWER], null, null);
        $this->answer($this->view($routeId)['opinions'][0]['id'], Flow::REVIEWER, 'Reviewer words');
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::FORWARDED, null);

        foreach ([Flow::APPLICANT, Flow::HEAD, Flow::MEMBER, Flow::REVIEWER_TWO] as $person) {
            self::assertNull($this->flow->opinions->forCoordinator(Flow::TENANT, $person, $routeId));
            $ask = $this->flow->opinionsApi()->ask(Flow::request('POST', '/x', $person, ['reviewers' => [Flow::REVIEWER]]), ['routeId' => (string) $routeId]);
            self::assertSame(404, $ask->getStatusCode());
        }
        // The head's own view of the route says nothing about them.
        $seen = $this->flow->routesApi()->bySubject(Flow::request('GET', '/api/routes?subject_type=form_submission&subject_id=' . $submission, Flow::HEAD));
        self::assertSame(200, $seen->getStatusCode());
        self::assertStringNotContainsString('Reviewer', $seen->getBody());
        self::assertStringNotContainsString('Reviewer', (string) json_encode($this->flow->progress->forSubmission(
            Flow::TENANT,
            $this->flow->submissions->find(Flow::TENANT, $submission) ?? [],
            Flow::APPLICANT
        )));
        // A coordinator still reads them once it has moved on, and changes nothing.
        $view = $this->view($routeId, Flow::COORDINATOR_TWO);
        self::assertFalse($view['can_ask']);
        self::assertSame('Reviewer words', $view['opinions'][0]['text']);
        self::assertFalse($view['opinions'][0]['can_decide']);
        $this->refused(fn () => $this->flow->opinions->decide(Flow::TENANT, Flow::COORDINATOR_TWO, $view['opinions'][0]['id'], 'removed', null), 'holding this now');
        // WHIT-1856: whoever sent it on does, until the head has acted.
        self::assertTrue($this->view($routeId)['opinions'][0]['can_decide']);
        $this->decide($view['opinions'][0]['id'], 'kept');
        self::assertSame('kept', $this->view($routeId)['opinions'][0]['decision']);
        $this->flow->router->act(Flow::TENANT, Flow::HEAD, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);
        self::assertFalse($this->view($routeId)['opinions'][0]['can_decide']);
        $this->refused(fn () => $this->decide($view['opinions'][0]['id'], 'removed'), 'holding this now');
    }

    /** WHIT-1856: the card says why nobody can be asked, and who may see who was invited. */
    public function testWhenNobodyCanBeAskedItSaysWhy(): void
    {
        [, $route] = $this->flow->send();
        $routeId = (int) $route['id'];
        $why = fn (): ?string => $this->view($routeId)['nobody']['reason'] ?? null;
        self::assertNull($why());
        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, $routeId, [Flow::REVIEWER, Flow::REVIEWER_TWO], null, null);
        self::assertSame('all_asked', $why());

        // Only the person who applied has the role.
        $pdo = $this->flow->pdo;
        $pdo->exec('UPDATE memberships SET role_id = ' . Flow::ROLE_MEMBER . ' WHERE role_id = ' . Flow::ROLE_REVIEWER . ' AND tenant_id = ' . Flow::TENANT);
        $pdo->exec('UPDATE memberships SET role_id = ' . Flow::ROLE_REVIEWER . ' WHERE profile_id = ' . Flow::APPLICANT);
        self::assertSame('left_out', $why());

        // Nobody in this workspace; one holds it in the other, which says nothing here.
        $pdo->exec('UPDATE memberships SET role_id = ' . Flow::ROLE_MEMBER . ' WHERE profile_id = ' . Flow::APPLICANT);
        self::assertSame(
            ['reason' => 'no_holder', 'role' => 'flow_reviewer', 'invited' => 0, 'invited_people' => []],
            $this->view($routeId)['nobody']
        );

        $invite = static fn (int $tenant, string $email, string $status, string $until): int|false => $pdo->exec(
            "INSERT INTO invitations (tenant_id, email, role_id, token_hash, status, expires_at)
             VALUES ({$tenant}, '{$email}', " . Flow::ROLE_REVIEWER . ", '" . hash('sha256', $tenant . $email) . "', '{$status}', '{$until}')"
        );
        $invite(Flow::TENANT, 'dana@example.test', 'pending', '2027-01-01 00:00:00');
        $invite(Flow::TENANT, 'omar@example.test', 'pending', '2027-01-01 00:00:00');
        $invite(Flow::TENANT, 'late@example.test', 'pending', '2026-01-01 00:00:00');
        $invite(Flow::TENANT, 'gone@example.test', 'revoked', '2027-01-01 00:00:00');
        $invite(Flow::OTHER, 'other@example.test', 'pending', '2027-01-01 00:00:00');
        $seen = fn (?bool $mayRead): array => Flow::body((new \Whity\Api\RouteOpinionsApiHandler(
            $this->flow->opinions,
            $mayRead === null ? null : Flow::roles($mayRead),
        ))->list(Flow::request('GET', '/x', Flow::COORDINATOR), ['routeId' => (string) $routeId]))['data']['nobody'];
        foreach ([null, false] as $mayRead) {
            self::assertSame(['invited', 2, []], [$seen($mayRead)['reason'], $seen($mayRead)['invited'], $seen($mayRead)['invited_people']]);
        }
        self::assertSame(['dana@example.test', 'omar@example.test'], $seen(true)['invited_people']);
        // Somebody who only held the stage is told nothing about it.
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::FORWARDED, null);
        self::assertNull($this->view($routeId)['nobody']);
    }

    public function testAnApplicantWhoIsAlsoACoordinatorOrReviewerReadsNoOpinionAndIsNotAsked(): void
    {
        [, $route] = $this->flow->send(Flow::COORDINATOR_TWO);
        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, (int) $route['id'], [Flow::REVIEWER], null, null);
        self::assertNull($this->flow->opinions->forCoordinator(Flow::TENANT, Flow::COORDINATOR_TWO, (int) $route['id']));

        [, $own] = $this->flow->send(Flow::REVIEWER);
        self::assertSame(['Reviewer Dana'], array_column($this->view((int) $own['id'])['reviewers'], 'name'));
        $this->refused(fn () => $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, (int) $own['id'], [Flow::REVIEWER], null, null), 'cannot be asked');
    }

    public function testWhoAndWhatCanBeAskedFor(): void
    {
        [, $route] = $this->flow->send();
        $routeId = (int) $route['id'];
        $ask = fn (array $people, ?int $days = null): \Closure => fn () => $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, $routeId, array_map(intval(...), array_values($people)), $days, null);

        $this->refused($ask([]), 'at least one');
        $this->refused($ask(range(1, 21)), 'at most 20');
        $this->refused($ask([Flow::HEAD]), 'cannot be asked');
        $this->refused($ask([Flow::STRANGER]), 'cannot be asked');
        $this->refused($ask([Flow::REVIEWER], 0), 'from 1 to 90');
        $this->refused($ask([Flow::REVIEWER], 91), 'from 1 to 90');
        // All or nothing: one wrong person asks nobody.
        $this->refused($ask([Flow::REVIEWER, Flow::HEAD]), 'cannot be asked');
        self::assertSame([], $this->view($routeId)['opinions']);
        $ask([Flow::REVIEWER])();
        $this->refused($ask([Flow::REVIEWER]), 'already been asked');
        self::assertCount(1, $this->flow->opinionRows->listForRoute($routeId, Flow::TENANT));

        $id = $this->view($routeId)['opinions'][0]['id'];
        $this->refused(fn () => $this->answer($id, Flow::REVIEWER, '  '), 'needs some text');
        $this->refused(fn () => $this->answer($id, Flow::REVIEWER, str_repeat('a', 4001)), 'at most 4000');
        $this->refused(fn () => $this->decide($id, 'kept'), 'no opinion here yet');
        $this->answer($id, Flow::REVIEWER, 'Fine.');
        $this->refused(fn () => $this->answer($id, Flow::REVIEWER, 'Again'), 'no longer waiting');
        // Answered, so they can be asked again.
        $ask([Flow::REVIEWER])();
        self::assertCount(2, $this->view($routeId)['opinions']);
    }

    public function testACancelledRequestEndsAndTheReviewerIsTold(): void
    {
        [$submission, $route] = $this->flow->send();
        $routeId = (int) $route['id'];
        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, $routeId, [Flow::REVIEWER], null, null);
        $id = $this->view($routeId)['opinions'][0]['id'];
        self::assertTrue($this->flow->opinions->cancel(Flow::TENANT, Flow::COORDINATOR_TWO, $id));

        self::assertSame('cancelled', $this->view($routeId)['opinions'][0]['status']);
        $this->refused(fn () => $this->answer($id, Flow::REVIEWER, 'Late'), 'no longer waiting');
        $this->refused(fn () => $this->flow->opinions->cancel(Flow::TENANT, Flow::COORDINATOR, $id), 'already ended');
        self::assertSame([], $this->flow->opinions->forReviewer(Flow::TENANT, 'form_submission', $submission, Flow::REVIEWER));
        self::assertSame([OpinionNotifier::REQUESTED, OpinionNotifier::CANCELLED], $this->types(Flow::REVIEWER));
        $inbox = new OpinionsInboxSource($this->flow->opinionRows);
        self::assertSame(0, $inbox->count(Flow::TENANT, Flow::REVIEWER, false));
    }

    public function testARequestEndsWhenTheSubmissionLeavesTheStep(): void
    {
        $leaves = [
            'forwarded' => fn (array $route) => $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR_TWO, $route, RouteAction::FORWARDED, null),
            'sent back' => fn (array $route) => $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::SENT_BACK, 'Fix it.', null, RouteResume::SENDER),
        ];
        foreach ($leaves as $how => $leave) {
            [$submission, $route] = $this->flow->send();
            $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, (int) $route['id'], [Flow::REVIEWER], null, null);
            $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::NOTED, 'Still here.');
            self::assertNull($this->flow->opinionRows->listForRoute((int) $route['id'], Flow::TENANT)[0]['closed_at'], 'a note ends nothing');
            $leave($route);
            $row = $this->flow->opinionRows->listForRoute((int) $route['id'], Flow::TENANT)[0];
            self::assertSame('moved_on', $row['closed_reason'], $how);
            self::assertSame([], $this->flow->opinions->forReviewer(Flow::TENANT, 'form_submission', $submission, Flow::REVIEWER));
        }
    }

    public function testTheReminderAndTheLateNoticeAreSentOnceEach(): void
    {
        [, $route] = $this->flow->send();
        $routeId = (int) $route['id'];
        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, $routeId, [Flow::REVIEWER], null, null);
        // A one-day request is reminded half a day before, not at once.
        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, $routeId, [Flow::REVIEWER_TWO], 1, null);

        self::assertSame(['reminded' => 0, 'late' => 0], $this->flow->opinions->sweep());
        $this->flow->now = $this->flow->now->modify('+13 hours');
        self::assertSame(['reminded' => 1, 'late' => 0], $this->flow->opinions->sweep());
        self::assertSame(['reminded' => 0, 'late' => 0], $this->flow->opinions->sweep());
        self::assertSame([OpinionNotifier::REQUESTED, OpinionNotifier::REMINDER], $this->types(Flow::REVIEWER_TWO));

        $this->flow->now = $this->flow->now->modify('+12 hours');
        self::assertSame(['reminded' => 0, 'late' => 1], $this->flow->opinions->sweep());
        self::assertSame(['reminded' => 0, 'late' => 0], $this->flow->opinions->sweep());
        self::assertSame([OpinionNotifier::LATE], $this->types(Flow::COORDINATOR));
        self::assertTrue($this->view($routeId)['opinions'][1]['late']);
        // Late is not closed.
        $this->answer($this->view($routeId)['opinions'][1]['id'], Flow::REVIEWER_TWO, 'Sorry, here it is.');

        // Never reminded once it is late already: the server was off.
        $this->flow->now = $this->flow->now->modify('+30 days');
        self::assertSame(['reminded' => 0, 'late' => 1], $this->flow->opinions->sweep());
        self::assertSame([OpinionNotifier::REQUESTED], $this->types(Flow::REVIEWER));
    }

    /** WHIT-2104: the coordinator is away, so whoever stands in for them hears that it is late, and that an opinion arrived. */
    public function testAStandInHearsWhatTheCoordinatorHears(): void
    {
        [, $route] = $this->flow->send();
        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, (int) $route['id'], [Flow::REVIEWER], 3, null);
        $this->flow->pdo->prepare(
            "INSERT INTO away_periods (tenant_id, profile_id, delegate_profile_id, starts_on, back_on, covers) VALUES (1, ?, ?, ?, ?, '[\"flows\"]')"
        )->execute([Flow::COORDINATOR, Flow::MEMBER, gmdate('Y-m-d', time() - 86400), gmdate('Y-m-d', time() + 172800)]);
        $this->flow->now = $this->flow->now->modify('+4 days');
        $this->flow->opinions->sweep();
        self::assertSame([OpinionNotifier::LATE], $this->types(Flow::MEMBER));

        $this->answer($this->flow->opinionRows->listForRoute((int) $route['id'], Flow::TENANT)[0]['id'], Flow::REVIEWER, 'Shorten it.');
        self::assertSame([OpinionNotifier::LATE, OpinionNotifier::ANSWERED], $this->types(Flow::MEMBER));
        self::assertSame($this->types(Flow::MEMBER), $this->types(Flow::COORDINATOR));
        self::assertSame([], $this->types(Flow::COORDINATOR_TWO));
    }

    public function testTwoSweepsAtOnceSendOneNotice(): void
    {
        [, $route] = $this->flow->send();
        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, (int) $route['id'], [Flow::REVIEWER], null, null);
        $id = $this->view((int) $route['id'])['opinions'][0]['id'];
        $now = '2026-12-27 09:00:00';
        // Both read the request before either claims it.
        self::assertTrue($this->flow->opinionRows->claimReminder(Flow::TENANT, $id, $now));
        self::assertFalse($this->flow->opinionRows->claimReminder(Flow::TENANT, $id, $now));
        self::assertTrue($this->flow->opinionRows->claimLateNotice(Flow::TENANT, $id, $now));
        self::assertFalse($this->flow->opinionRows->claimLateNotice(Flow::TENANT, $id, $now));
        // And one answered in between is not chased.
        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, (int) $route['id'], [Flow::REVIEWER_TWO], null, null);
        $second = $this->view((int) $route['id'])['opinions'][1]['id'];
        $this->answer($second, Flow::REVIEWER_TWO, 'Fine.');
        self::assertFalse($this->flow->opinionRows->claimReminder(Flow::TENANT, $second, $now));
        self::assertFalse($this->flow->opinionRows->claimLateNotice(Flow::TENANT, $second, $now));
    }

    public function testANoticeThatCannotBeSentIsTriedAgain(): void
    {
        [, $route] = $this->flow->send();
        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, (int) $route['id'], [Flow::REVIEWER], null, null);
        $this->flow->now = $this->flow->now->modify('+8 days');
        $this->flow->pdo->exec('ALTER TABLE notifications RENAME TO notifications_away');
        self::assertSame(['reminded' => 0, 'late' => 0], $this->flow->opinions->sweep());
        $this->flow->pdo->exec('ALTER TABLE notifications_away RENAME TO notifications');
        self::assertSame(['reminded' => 0, 'late' => 1], $this->flow->opinions->sweep());
    }

    public function testNoticesCarryBothLanguagesAndALinkAndNeverTheOpinion(): void
    {
        [$submission, $route] = $this->flow->send();
        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, (int) $route['id'], [Flow::REVIEWER], null, null);
        $this->answer($this->view((int) $route['id'])['opinions'][0]['id'], Flow::REVIEWER, 'Confidential words');
        $notices = array_values(array_filter($this->flow->notices(), static fn (array $n): bool => str_starts_with($n['type'], 'document.opinion.')));
        self::assertSame([Flow::REVIEWER, Flow::COORDINATOR], array_column($notices, 'to'));
        foreach ($notices as $notice) {
            self::assertSame('/admin/routes/form_submission/' . $submission, $notice['data']['url']);
            self::assertMatchesRegularExpression('/\p{Arabic}/u', $notice['data']['bodyAr']);
            self::assertStringNotContainsString('Confidential', (string) json_encode($notice));
        }
        self::assertSame(2, $this->flow->count("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'route.opinion_%'"));
        self::assertSame(0, $this->flow->count("SELECT COUNT(*) FROM audit_log WHERE CAST(metadata AS TEXT) LIKE '%Confidential%'"));
    }

    public function testAnotherWorkspaceReachesNothing(): void
    {
        [$submission, $route] = $this->flow->send();
        $routeId = (int) $route['id'];
        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, $routeId, [Flow::REVIEWER], null, null);
        $id = $this->view($routeId)['opinions'][0]['id'];

        self::assertNull($this->flow->opinionRows->findById($id, Flow::OTHER));
        self::assertSame([], $this->flow->opinionRows->listForRoute($routeId, Flow::OTHER));
        self::assertNull($this->flow->opinions->forCoordinator(Flow::OTHER, Flow::COORDINATOR, $routeId));
        self::assertFalse($this->flow->opinions->answer(Flow::OTHER, Flow::REVIEWER, $id, 'Hi'));
        self::assertFalse($this->flow->opinions->cancel(Flow::OTHER, Flow::COORDINATOR, $id));
        self::assertFalse($this->flow->opinions->isOnlyReviewer(Flow::OTHER, 'form_submission', $submission, Flow::REVIEWER));
        self::assertFalse($this->flow->opinionRows->close(Flow::OTHER, $id, 'cancelled', null, '2026-12-21 09:00:00'));
        self::assertFalse($this->flow->opinionRows->claimReminder(Flow::OTHER, $id, '2026-12-21 09:00:00'));
        self::assertSame(0, $this->flow->opinionRows->closeOvertaken(Flow::OTHER, $routeId, 1));
        self::assertSame(0, (new OpinionsInboxSource($this->flow->opinionRows))->count(Flow::OTHER, Flow::REVIEWER, false));
        self::assertSame(1, (new OpinionsInboxSource($this->flow->opinionRows))->count(Flow::TENANT, Flow::REVIEWER, true));
        self::assertSame([], $this->flow->opinionRows->names(Flow::OTHER, [Flow::REVIEWER]));
    }

    public function testPassingItOnIsTheOnlyWayPastACoordinator(): void
    {
        [, $route] = $this->flow->send();
        $this->refused(fn () => $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::ACKNOWLEDGED, null), 'Pass it on');
        $this->refused(fn () => $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::ACKNOWLEDGED, 'No', RouteVerdict::REJECTED), '');
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::FORWARDED, null);
        // The other coordinator is told who did it, not that they never had it.
        $this->refused(fn () => $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR_TWO, $route, RouteAction::FORWARDED, null), 'Coordinator Rana');
    }

    public function testAStepThatSaysNothingBehavesAsItDid(): void
    {
        $this->flow->formId = $this->flow->form($this->flow->template([
            'opinion_role_id' => null, 'opinion_days' => 7, 'first_act_closes' => false,
        ], 'Plain'), 'plain');
        [, $route] = $this->flow->send();
        self::assertNull($this->flow->opinions->forCoordinator(Flow::TENANT, Flow::COORDINATOR, (int) $route['id']));
        $this->refused(fn () => $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, (int) $route['id'], [Flow::REVIEWER], null, null), 'holding this now');
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::FORWARDED, null);
        self::assertTrue($this->flow->holds($route, Flow::COORDINATOR_TWO), 'the other holder keeps theirs');
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR_TWO, $route, RouteAction::ACKNOWLEDGED, null);
    }

    public function testAfterSendingAgainItOnlyGoesBackToTheApplicantWithANoteForThem(): void
    {
        [$submission, $route] = $this->flow->send();
        $this->flow->router->sendBack(Flow::TENANT, Flow::COORDINATOR, $route, 'Say how long you keep it.', RouteResume::SENDER);
        $this->flow->resubmit($submission);
        self::assertTrue($this->flow->holds($route, Flow::COORDINATOR));

        try {
            $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::RETURNED, 'No.');
            self::fail('returning it would hand it to the applicant without a note for them');
        } catch (RoutingRejectedException $e) {
            self::assertSame(RouteStepOpinions::PASS_ON, $e->getMessage());
        }
        self::assertTrue($this->flow->holds($route, Flow::COORDINATOR));
    }

    public function testAReviewerSeesTheChatCardButNotThePrintout(): void
    {
        [$submission, $route] = $this->flow->send();
        $card = fn (int $who): bool => (new GrantedPermissions())->chatRecordAccess($this->flow->pdo)->canSee(Flow::TENANT, $who, 'form_submission', $submission);
        self::assertFalse($card(Flow::REVIEWER));
        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, (int) $route['id'], [Flow::REVIEWER], null, null);
        self::assertTrue($card(Flow::REVIEWER));
        self::assertFalse($card(Flow::REVIEWER_TWO));
        // The chat about it is where the people handling it talk: a reviewer is not let in.
        $chat = fn (int $who): ?bool => (new GrantedPermissions())->chatRecordAccess($this->flow->pdo)->canSeeLink(Flow::TENANT, $who, 'record', 'form_submission:' . $submission);
        self::assertFalse($chat(Flow::REVIEWER));
        self::assertTrue($chat(Flow::COORDINATOR));

        $api = new FormPrintoutsApiHandler($this->flow->pdo, $this->printouts(), null, null, null, fn (Request $request, int $tenantId, int $id): bool
            => $this->flow->opinions->isOnlyReviewer($tenantId, 'form_submission', $id, (int) ($request->user->profile_id ?? 0)));
        $status = static fn (int $who): int => $api->submission(Flow::request('GET', '/x', $who), ['id' => (string) $submission])->getStatusCode();
        self::assertSame(404, $status(Flow::REVIEWER));
        self::assertNotSame(404, $status(Flow::COORDINATOR));
    }

    /** The preview of a printout theme prints a real response, office part included. */
    public function testAReviewerDoesNotReadThePrintoutThroughTheThemePreview(): void
    {
        [$older, $olderRoute] = $this->flow->send();
        [$newer, $newerRoute] = $this->flow->send();
        $ask = fn (array $route) => $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, (int) $route['id'], [Flow::REVIEWER], null, null);
        $api = new FormPrintoutsApiHandler($this->flow->pdo, $this->printouts(), null, null, static fn (): bool => true, fn (Request $request, int $tenantId, int $id): bool
            => $this->flow->opinions->isOnlyReviewer($tenantId, 'form_submission', $id, (int) ($request->user->profile_id ?? 0)));
        $status = static fn (int $who, array $body = []): int => $api->themePreview(Flow::request('POST', '/x', $who, $body))->getStatusCode();

        $ask($newerRoute);
        self::assertSame(404, $status(Flow::REVIEWER, ['submissionId' => $newer]));
        // 503: let through, and no PDF service is wired here.
        self::assertSame(503, $status(Flow::REVIEWER, ['submissionId' => $older]));
        self::assertSame(503, $status(Flow::REVIEWER), 'the newest one they may see');
        self::assertSame(503, $status(Flow::COORDINATOR, ['submissionId' => $newer]));

        $ask($olderRoute);
        self::assertSame(404, $status(Flow::REVIEWER), 'none is left for them');
        self::assertSame(503, $status(Flow::COORDINATOR));
    }

    public function testThePrintoutNamesTheHeadAndNobodyWhoPrepared(): void
    {
        $input = static fn (string $key): array => [['key' => $key, 'label' => ucfirst($key), 'label_ar' => null]];
        $templateId = $this->flow->template(['inputs' => $input('summary')], 'With values', ['inputs' => $input('session')]);
        $this->flow->formId = $this->flow->form($templateId, 'with_values');
        [$submission, $route] = $this->flow->send();
        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, (int) $route['id'], [Flow::REVIEWER], null, null);
        $this->answer($this->view((int) $route['id'])['opinions'][0]['id'], Flow::REVIEWER, 'Reviewer words');
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::FORWARDED, null, values: ['summary' => 'Looks sound']);
        $this->flow->router->act(Flow::TENANT, Flow::HEAD, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED, values: ['session' => '12']);

        $paper = ['theme' => ['form' => ['questions' => 'paper', 'header' => 'official']]];
        foreach (['on screen' => [], 'certificate' => ['certificate' => true], 'paper' => $paper] as $layout => $options) {
            $printed = (string) json_encode($this->printouts()->payload(Flow::TENANT, $submission, $options + ['lang' => 'en']));
            self::assertStringContainsString('Looks sound', $printed, $layout);
            self::assertStringContainsString('Head Lina', $printed, $layout);
            foreach (['Coordinator Rana', 'Reviewer Omar', 'Reviewer words'] as $hidden) {
                self::assertStringNotContainsString($hidden, $printed, $layout);
            }
        }
    }

    private function printouts(): FormPrintoutService
    {
        return new FormPrintoutService(
            $this->flow->pdo,
            new SourceDocumentPrinter(new DocumentFieldRegistry(), new DocumentEmbedRegistry(), $this->flow->settings),
            null,
            $this->flow->settings,
        );
    }

    public function testNotesAreOnlyEverAdded(): void
    {
        foreach (glob(__DIR__ . '/../../../../src/Core/Document/Opinion/*.php') ?: [] as $file) {
            self::assertDoesNotMatchRegularExpression('/(UPDATE|DELETE\s+FROM)\s+route_opinion_notes/i', (string) file_get_contents($file), $file);
        }
    }

    public function testTheMigrationGoesDownAndUpAgain(): void
    {
        $pdo = $this->flow->pdo;
        $db = Database::withFactory(static fn () => $pdo);
        $db->forceConnect();
        CreateRouteOpinions::up($db);
        CreateRouteOpinions::down($db);
        try {
            $pdo->query('SELECT opinion_role_id FROM document_route_steps');
            self::fail('the column is still there');
        } catch (\PDOException) {
        }
        CreateRouteOpinions::up($db);
        self::assertSame(0, $this->flow->count('SELECT COUNT(*) FROM route_opinions'));
    }

    /** @return array<string, mixed> */
    private function view(int $routeId, int $who = Flow::COORDINATOR): array
    {
        $view = $this->flow->opinions->forCoordinator(Flow::TENANT, $who, $routeId);
        self::assertNotNull($view);

        return $view;
    }

    private function answer(int $id, int $who, string $text): void
    {
        self::assertTrue($this->flow->opinions->answer(Flow::TENANT, $who, $id, $text));
    }

    private function decide(int $id, string $decision, ?string $text = null): void
    {
        self::assertTrue($this->flow->opinions->decide(Flow::TENANT, Flow::COORDINATOR, $id, $decision, $text));
    }

    /** @return list<string> The opinion notices a person got, in order. */
    private function types(int $profileId): array
    {
        return array_values(array_map(
            static fn (array $n): string => $n['type'],
            array_filter($this->flow->notices(), static fn (array $n): bool => $n['to'] === $profileId && str_starts_with($n['type'], 'document.opinion.'))
        ));
    }

    private function refused(callable $act, string $saying): void
    {
        try {
            $act();
        } catch (RoutingRejectedException $e) {
            self::assertStringContainsString($saying, $e->clientMessage);

            return;
        }
        self::fail('It should have been refused.');
    }
}
