<?php

declare(strict_types=1);

namespace Tests\Core\Form;

use Database\Migrations\AddSupersededRoutes;
use PHPUnit\Framework\TestCase;
use Tests\Support\CoordinatorFlow as Flow;
use Whity\Api\FormRouteMovesApiHandler;
use Whity\Cli\Commands\FormsMoveRouteCommand;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Document\Routing\RouteAction;
use Whity\Core\Document\Routing\RouteResume;
use Whity\Core\Document\Routing\RouteVerdict;
use Whity\Core\Document\Routing\RoutingNotifications;
use Whity\Core\Document\Routing\RoutingRejectedException;
use Whity\Core\Form\SubmissionRouteMoves;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\Database;
use Whity\Sdk\Hooks\Events;

/**
 * WHIT-1714: moving forms already on a route to another one, on SQLite and on
 * PostgreSQL when PHPUNIT_PG_DSN is set.
 */
final class SubmissionRouteMovesRealEngineTest extends TestCase
{
    private Flow $flow;
    private SubmissionRouteMoves $moves;
    private int $target;
    /** @var list<string> Events broadcast after the moves began. */
    private array $heard = [];

    protected function setUp(): void
    {
        $this->flow = new Flow();
        TenantContext::setTenantId(Flow::TENANT);
        $this->target = $this->flow->template([], 'Two coordinators, then head');
        $this->moves = new SubmissionRouteMoves(
            $this->flow->pdo,
            $this->flow->submissions,
            $this->flow->templates,
            $this->flow->router,
            $this->flow->routes,
            $this->flow->steps,
            $this->flow->events,
            $this->flow->recipients,
            $this->flow->settings,
            new AuditLogger($this->flow->pdo),
        );
        foreach ((new \ReflectionClass(Events::class))->getConstants() as $event) {
            if (is_string($event)) {
                $this->flow->hooks->listen($event, function (array $data) use ($event): array {
                    $this->heard[] = $event;

                    return $data;
                });
            }
        }
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testAPreviewSaysWhatHappensAndChangesNothing(): void
    {
        [$submission, $route] = $this->flow->send();
        $before = $this->everything();
        $item = $this->move([$submission], false)[0];

        self::assertTrue($item['can_move']);
        self::assertSame('Coordinator, then head', $item['from']);
        self::assertSame('Coordinator', $item['from_step']);
        self::assertSame('Coordinator', $item['to_step']);
        self::assertSame(2, $item['people']);
        self::assertFalse($item['waits_for_sender']);
        self::assertSame($before, $this->everything());
        self::assertTrue($this->flow->holds($route, Flow::COORDINATOR));
    }

    public function testMovingStartsTheNewRouteKeepsTheOldOneAndTellsNobody(): void
    {
        [$submission, $route] = $this->flow->send();
        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, (int) $route['id'], [Flow::REVIEWER], null, null);
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::FORWARDED, 'For the head.');
        self::assertTrue($this->flow->holds($route, Flow::HEAD));
        $trail = $this->flow->events->listForRoute((int) $route['id'], Flow::TENANT);
        $notices = count($this->flow->notices());
        $this->heard = [];

        self::assertTrue($this->move([$submission], true)[0]['can_move']);

        $new = $this->flow->routeOf($submission);
        self::assertNotSame($route['id'], $new['id']);
        self::assertSame($this->target, $new['template_id']);
        self::assertSame($route['created_by'], $new['created_by']);
        self::assertTrue($this->flow->holds($new, Flow::COORDINATOR));
        self::assertFalse($this->flow->holds($route, Flow::HEAD));
        // Nobody is told, and nothing is announced.
        self::assertSame([], $this->heard);
        self::assertCount($notices, $this->flow->notices());
        // The old trail is all there, with one line more, and still verifies.
        $old = $this->flow->routes->findById((int) $route['id'], Flow::TENANT) ?? [];
        self::assertSame($new['id'], $old['superseded_by_route_id']);
        $after = $this->flow->events->listForRoute((int) $route['id'], Flow::TENANT);
        self::assertSame($trail, array_slice($after, 0, count($trail)));
        self::assertCount(count($trail) + 1, $after);
        self::assertSame('Moved to another route: Two coordinators, then head', $after[count($trail)]['note']);
        self::assertSame(Flow::HEAD, $after[count($trail)]['actor_profile_id']);
        self::assertSame(Flow::HEAD, $this->flow->events->listForRoute((int) $new['id'], Flow::TENANT)[0]['actor_profile_id']);
        self::assertSame(1, $this->flow->count("SELECT COUNT(*) FROM audit_log WHERE action = 'form_submission.route_moved' AND target_id = {$submission}"));

        // The person who acted before still sees both routes on the page.
        $response = $this->flow->routesApi()->bySubject(Flow::request('GET', "/api/v1/routes?subject_type=form_submission&subject_id={$submission}", Flow::COORDINATOR));
        self::assertSame([$new['id'], $route['id']], array_column(Flow::body($response)['data']['routes'], 'id'));

        // And the new route runs to its end.
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $new, RouteAction::FORWARDED, null);
        $this->flow->router->act(Flow::TENANT, Flow::HEAD, $new, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);
        self::assertSame('completed', $this->state($submission));
        self::assertContains(Events::ROUTE_COMPLETED, $this->heard);
    }

    public function testAFormWaitingForItsSenderGoesOnWaitingAndThenStartsTheNewRoute(): void
    {
        [$submission, $route] = $this->flow->send();
        $this->flow->router->sendBack(Flow::TENANT, Flow::COORDINATOR, $route, 'Add the budget.', RouteResume::SENDER);
        $this->heard = [];

        $item = $this->move([$submission], true)[0];
        self::assertTrue($item['can_move']);
        self::assertTrue($item['waits_for_sender']);
        self::assertSame(0, $item['people']);
        self::assertSame([], $this->heard);
        self::assertSame('sent back', $this->state($submission));
        $new = $this->flow->routeOf($submission);
        self::assertFalse($this->flow->holds($new, Flow::COORDINATOR));

        // They still read what to change, and can change it.
        $row = $this->flow->submissions->find(Flow::TENANT, $submission) ?? [];
        $progress = $this->flow->progress->forSubmission(Flow::TENANT, $row, Flow::APPLICANT);
        self::assertTrue($progress['can_resubmit']);
        self::assertSame(['Add the budget.'], array_column($progress['notes'], 'note'));
        self::assertStringNotContainsString('Moved to', (string) json_encode($progress));

        $this->flow->resubmit($submission);
        self::assertTrue($this->flow->holds($new, Flow::COORDINATOR));
        self::assertFalse($this->flow->holds($route, Flow::COORDINATOR));
        self::assertSame('in progress', $this->state($submission));
    }

    public function testAnEarlierRefusalOnTheOldRouteDecidesNothingAfterTheMove(): void
    {
        [$submission, $route] = $this->flow->send();
        // A refusal recorded on the old route while somebody still holds it.
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::FORWARDED, null);
        $head = $this->flow->count('SELECT MAX(id) FROM document_route_steps WHERE route_id = ' . (int) $route['id']);
        $this->flow->events->append(Flow::TENANT, null, ['route_id' => (int) $route['id'], 'step_id' => $head,
            'actor_profile_id' => Flow::HEAD, 'action' => RouteAction::ACKNOWLEDGED, 'verdict' => RouteVerdict::REJECTED, 'note' => null]);
        $plain = $this->flow->template([], 'Seen by the coordinator', ['decision' => false, 'allow_send_back' => true]);
        $this->moves->run(Flow::TENANT, $this->flow->formId, $plain, [$submission], true, null);
        $new = $this->flow->routeOf($submission);
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $new, RouteAction::FORWARDED, null);
        $this->flow->router->act(Flow::TENANT, Flow::HEAD, $new, RouteAction::ACKNOWLEDGED, null);
        self::assertSame('completed', $this->state($submission));
    }

    public function testWhatIsOverOrNotThereStays(): void
    {
        [$done, $route] = $this->flow->send();
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::FORWARDED, null);
        $this->flow->router->act(Flow::TENANT, Flow::HEAD, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);
        [$making, $second] = $this->flow->send();
        $this->flow->pdo->exec('INSERT INTO route_finalisations (tenant_id, route_id, step_id, subject_type, subject_id)
            SELECT ' . Flow::TENANT . ', route_id, MAX(id), \'form_submission\', ' . $making . ' FROM document_route_steps WHERE route_id = ' . (int) $second['id'] . ' GROUP BY route_id');
        [$withdrawn] = $this->flow->send();
        self::assertTrue($this->flow->submissions->markWithdrawn(Flow::TENANT, $withdrawn, Flow::APPLICANT));
        [$open] = $this->flow->send();
        $before = $this->everything();

        self::assertSame(
            ['finished', 'finalising', 'withdrawn', 'not_found'],
            array_column($this->move([$done, $making, $withdrawn, 999999], true), 'reason'),
        );
        // Another workspace, and another form of this one, name nothing here.
        self::assertSame(['not_found'], array_column($this->moves->run(Flow::TENANT + 1, $this->flow->formId, $this->target, [$open], true, null), 'reason'));
        self::assertSame([], $this->moves->openSubmissions(Flow::TENANT + 1, $this->flow->formId));
        $other = $this->flow->form($this->target, 'another_form');
        self::assertSame(['not_found'], array_column($this->moves->run(Flow::TENANT, $other, $this->target, [$open], true, null), 'reason'));
        self::assertSame($before, $this->everything());
        self::assertSame([$making, $open], $this->moves->openSubmissions(Flow::TENANT, $this->flow->formId));
    }

    public function testTheSameRouteMovesOnlyOnceItsStepsChanged(): void
    {
        [$submission, $route] = $this->flow->send();
        $own = (int) $route['template_id'];
        self::assertSame('same_route', $this->moves->run(Flow::TENANT, $this->flow->formId, $own, [$submission], true, null)[0]['reason']);
        $this->flow->pdo->exec("UPDATE document_route_template_steps SET opinion_days = 10 WHERE template_id = {$own} AND position = 1");
        self::assertTrue($this->moves->run(Flow::TENANT, $this->flow->formId, $own, [$submission], true, null)[0]['can_move']);
    }

    public function testARouteThatReachesNobodyOrCannotBeUsedIsRefused(): void
    {
        [$submission, $route] = $this->flow->send();
        $empty = $this->flow->template(['rule_config' => ['role_id' => Flow::ROLE_REVIEWER], 'opinion_role_id' => null], 'Nobody there');
        $this->flow->pdo->exec('DELETE FROM memberships WHERE role_id = ' . Flow::ROLE_REVIEWER);
        self::assertSame('nobody', $this->moves->run(Flow::TENANT, $this->flow->formId, $empty, [$submission], true, null)[0]['reason']);
        $missing = $this->moves->run(Flow::TENANT, $this->flow->formId, 999999, [$submission], true, null)[0];
        self::assertSame('template', $missing['reason']);
        self::assertSame('That route does not exist any more.', $missing['message']);
        self::assertTrue($this->flow->holds($route, Flow::COORDINATOR));
    }

    public function testAnActOnTheOldRouteAfterTheMoveIsRefused(): void
    {
        [$submission, $route] = $this->flow->send();
        $this->move([$submission], true);
        $this->expectException(RoutingRejectedException::class);
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::FORWARDED, null);
    }

    public function testTheApiShowsFirstAndMovesOnlyWhatItIsGiven(): void
    {
        [$one] = $this->flow->send();
        [$two] = $this->flow->send();
        $api = fn (bool $reads): FormRouteMovesApiHandler => new FormRouteMovesApiHandler($this->flow->forms, $this->moves, Flow::roles($reads));
        $call = fn (array $body, bool $reads = true): array => [
            ($r = $api($reads)->move(Flow::request('POST', '/x', Flow::HEAD, $body), ['id' => (string) $this->flow->formId]))->getStatusCode(),
            Flow::body($r)['data'] ?? [],
        ];

        self::assertSame(403, $call(['route_template_id' => $this->target], false)[0]);
        [$status, $shown] = $call(['route_template_id' => $this->target]);
        self::assertSame(200, $status);
        self::assertFalse($shown['applied']);
        self::assertSame([$one, $two], array_column($shown['items'], 'submission_id'));
        self::assertSame(422, $call(['route_template_id' => $this->target, 'apply' => true])[0]);
        self::assertSame(422, $call(['route_template_id' => $this->target, 'apply' => 'yes'])[0]);
        self::assertSame(422, $call(['route_template_id' => $this->target, 'submission_ids' => ['1']])[0]);
        self::assertSame(422, $call(['route_template_id' => $this->target, 'apply' => true, 'submission_ids' => range(1, 101)])[0]);
        self::assertTrue($call(['route_template_id' => $this->target, 'apply' => true, 'submission_ids' => [$one]])[1]['applied']);
        self::assertSame($this->target, $this->flow->routeOf($one)['template_id']);
        self::assertNotSame($this->target, $this->flow->routeOf($two)['template_id']);
        // With no route named it is the form's own.
        self::assertSame(['same_route'], array_column($call(['submission_ids' => [$two]])[1]['items'], 'reason'));
    }

    /** WHIT-1957: one message for the whole move, to whoever it now waits for. */
    public function testEachNewHolderGetsOneMessageForTheWholeMove(): void
    {
        [$first] = $this->flow->send();
        [$second] = $this->flow->send();
        [$back, $backRoute] = $this->flow->send();
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $backRoute, RouteAction::SENT_BACK, 'Add the budget.');
        $before = count($this->flow->notices());

        // Looking tells nobody.
        $this->telling()->run(Flow::TENANT, $this->flow->formId, $this->target, [$first, $second, $back], false, Flow::COORDINATOR_TWO);
        self::assertCount($before, $this->flow->notices());

        $items = $this->telling()->run(Flow::TENANT, $this->flow->formId, $this->target, [$first, $second, $back, 999999], true, Flow::COORDINATOR_TWO);
        self::assertSame([true, true, true, false], array_column($items, 'can_move'));

        // Not the one who moved them, not the senders, and not about the one that waits for its sender.
        $new = array_slice($this->flow->notices(), $before);
        self::assertSame([Flow::COORDINATOR], array_column($new, 'to'));
        self::assertSame(RoutingNotifications::TYPE_MOVED, $new[0]['type']);
        self::assertSame('2 requests were moved to you', $new[0]['subject']);
        self::assertStringContainsString('/admin/inbox', (string) json_encode($new[0]['data'], JSON_UNESCAPED_SLASHES));
    }

    public function testAMessageThatCannotBeSentStopsNoMove(): void
    {
        [$submission] = $this->flow->send();
        $log = ini_set('error_log', '/dev/null');
        try {
            $items = $this->telling(static fn () => throw new \RuntimeException('No mail today.'))
                ->run(Flow::TENANT, $this->flow->formId, $this->target, [$submission], true, null);
        } finally {
            ini_set('error_log', (string) $log);
        }

        self::assertTrue($items[0]['can_move']);
        self::assertSame($this->target, $this->flow->routeOf($submission)['template_id']);
    }

    public function testTheCommandOnlyShowsUntilToldToApply(): void
    {
        [$submission, $route] = $this->flow->send();
        $run = function (string ...$argv): array {
            ob_start();
            $code = (new FormsMoveRouteCommand())->run(array_values($argv), fn (): \PDO => $this->flow->pdo);

            return [$code, (string) ob_get_clean()];
        };
        $form = (string) $this->flow->formId;

        [$code, $text] = $run($form, '--to=' . $this->target);
        self::assertSame(0, $code);
        self::assertStringContainsString("#{$submission}: from \"Coordinator, then head\" (Coordinator) to \"Coordinator\", 2 people", $text);
        self::assertStringContainsString('1 can move, 0 stay.', $text);
        self::assertStringContainsString('Nothing was changed.', $text);
        self::assertSame($route['id'], $this->flow->routeOf($submission)['id']);

        [$code, $text] = $run($form, '--to=' . $this->target, '--only=' . $submission . ',999999', '--apply');
        self::assertSame(0, $code);
        self::assertStringContainsString('1 moved, 1 stay.', $text);
        self::assertStringContainsString('#999999: stays, not a response to this form', $text);
        self::assertSame($this->target, $this->flow->routeOf($submission)['template_id']);

        self::assertSame(2, $run()[0]);
        self::assertSame(2, $run($form, '--now')[0]);
        self::assertSame(1, $run('999999')[0]);
        self::assertSame(1, $run($form, '--to=999999')[0]);
    }

    public function testTheMigrationGoesDownAndUpAgain(): void
    {
        $pdo = $this->flow->pdo;
        $db = Database::withFactory(static fn () => $pdo);
        $db->forceConnect();
        AddSupersededRoutes::down($db);
        AddSupersededRoutes::up($db);
        AddSupersededRoutes::up($db);
        [$submission] = $this->flow->send();
        self::assertNull($this->flow->routeOf($submission)['superseded_by_route_id']);
    }

    /** The moves as the site makes them, with the message to the new holders. */
    private function telling(?\Closure $tell = null): SubmissionRouteMoves
    {
        return new SubmissionRouteMoves(
            $this->flow->pdo,
            $this->flow->submissions,
            $this->flow->templates,
            $this->flow->router,
            $this->flow->routes,
            $this->flow->steps,
            $this->flow->events,
            $this->flow->recipients,
            $this->flow->settings,
            null,
            $tell ?? (new RoutingNotifications($this->flow->dispatcher(), $this->flow->settings))->movedTo(...),
        );
    }

    /**
     * @param list<int> $ids
     * @return list<array<string, mixed>>
     */
    private function move(array $ids, bool $apply): array
    {
        return $this->moves->run(Flow::TENANT, $this->flow->formId, $this->target, $ids, $apply, Flow::HEAD);
    }

    private function state(int $submission): string
    {
        return (string) (($this->flow->submissions->find(Flow::TENANT, $submission) ?? [])['state'] ?? '');
    }

    /** @return array<string, int> */
    private function everything(): array
    {
        $counts = [];
        foreach (['document_routes', 'document_route_steps', 'document_route_events', 'document_route_recipients', 'notifications', 'audit_log', 'route_subject_versions'] as $table) {
            $counts[$table] = $this->flow->count("SELECT COUNT(*) FROM {$table}");
        }

        return $counts;
    }
}
