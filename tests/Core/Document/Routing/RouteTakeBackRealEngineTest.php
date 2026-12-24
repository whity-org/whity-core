<?php

declare(strict_types=1);

namespace Tests\Core\Document\Routing;

use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use Tests\Support\CoordinatorFlow as Flow;
use Whity\Core\Document\Routing\DocumentRoutingInboxSource;
use Whity\Core\Document\Routing\RouteAction;
use Whity\Core\Document\Routing\RouteResume;
use Whity\Core\Document\Routing\RouteTrailChain;
use Whity\Core\Document\Routing\RouteVerdict;
use Whity\Core\Document\Routing\RoutingNotifications;
use Whity\Core\Document\Routing\RoutingRejectedException;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\Database;
use Database\Migrations\AddRouteChangedAndReturnAsked;
use Database\Migrations\AddRouteTakenBack;

/**
 * Passing a form on, seeing where it went, and taking it back (WHIT-1856), on
 * the real engine: a coordinator passes it on, and the head decides.
 */
final class RouteTakeBackRealEngineTest extends TestCase
{
    private Flow $flow;

    protected function setUp(): void
    {
        TenantContext::setTenantId(Flow::TENANT);
        $this->flow = new Flow();
        (new RoutingNotifications($this->flow->dispatcher(), $this->flow->settings))->subscribe($this->flow->hooks);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testTheSenderTakesItBackAndTheTrailKeepsBothActs(): void
    {
        [$submission, $route] = $this->flow->send();
        $this->forward($route);
        self::assertTrue($this->flow->holds($route, Flow::HEAD));
        $before = $this->trail($route);

        $outcome = $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::TAKEN_BACK, null);

        self::assertSame(RouteAction::TAKEN_BACK, $outcome['event']['action']);
        self::assertFalse($this->flow->holds($route, Flow::HEAD));
        self::assertTrue($this->flow->holds($route, Flow::COORDINATOR));
        self::assertTrue($this->flow->holds($route, Flow::COORDINATOR_TWO), 'the forward closed their item too, so it is open again');

        // Added, never rewritten, and every entry still follows the one before it.
        $after = $this->trail($route);
        self::assertSame($before, array_slice($after, 0, count($before)));
        self::assertSame(['issued', 'forwarded', 'taken_back'], array_column($after, 'action'));
        $previous = RouteTrailChain::GENESIS;
        foreach ($after as $entry) {
            self::assertSame($previous, $entry['prev_hash']);
            self::assertSame(RouteTrailChain::entryHash($previous, (string) $entry['entry_body']), $entry['entry_hash']);
            $previous = $entry['entry_hash'];
        }

        // The person who sent the form sees it at the coordinators' stage, not past it.
        self::assertSame(['current', 'waiting'], array_column($this->progress($submission)['stages'], 'status'));

        // The head is told once, in both languages, and nobody else is.
        $told = array_values(array_filter($this->flow->notices(), static fn (array $n): bool => $n['type'] === RoutingNotifications::TYPE_TAKEN_BACK));
        self::assertSame([Flow::HEAD], array_column($told, 'to'));
        self::assertMatchesRegularExpression('/\p{Arabic}/u', $told[0]['data']['bodyAr']);

        // And it goes on as before.
        $this->forward($route);
        $this->flow->router->act(Flow::TENANT, Flow::HEAD, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);
        self::assertSame('completed', $this->flow->submissions->find(Flow::TENANT, $submission)['state'] ?? null);
    }

    public function testNobodyButTheSenderTakesItBack(): void
    {
        [, $route] = $this->flow->send();
        $this->refused(fn () => $this->takeBack($route), 'Only the person who sent it on');
        $this->forward($route);
        foreach ([Flow::COORDINATOR_TWO, Flow::HEAD, Flow::APPLICANT, Flow::REVIEWER, Flow::MEMBER] as $person) {
            $this->refused(fn () => $this->takeBack($route, $person), 'Only the person who sent it on');
        }
        self::assertTrue($this->flow->holds($route, Flow::HEAD));
        self::assertCount(2, $this->trail($route));

        // Over the API, somebody the route never reached does not even learn that it is there.
        $act = fn (int $who): int => $this->flow->routesApi()->act(
            Flow::request('POST', '/x', $who, ['action' => 'taken_back']),
            ['routeId' => (string) $route['id']],
        )->getStatusCode();
        self::assertSame(404, $act(Flow::MEMBER));
        self::assertSame(422, $act(Flow::HEAD));
        self::assertSame(201, $act(Flow::COORDINATOR));
    }

    public function testAnotherWorkspaceReachesNothing(): void
    {
        [, $route] = $this->flow->send();
        $this->forward($route);
        $id = (int) $route['id'];
        $where = $this->flow->recipients->whereabouts();

        $this->refused(fn () => $this->flow->router->takeBack(Flow::OTHER, Flow::COORDINATOR, $route, null), '');
        self::assertNull($where->takeBack(Flow::OTHER, Flow::COORDINATOR, $id));
        self::assertSame([], $where->takeable(Flow::OTHER, Flow::COORDINATOR, [$id]));
        self::assertSame(['finished'], array_column($where->now(Flow::OTHER, [$id]), 'state'), 'no names, no stage');
        self::assertSame([[]], array_column($where->now(Flow::OTHER, [$id]), 'people'));
        self::assertNull($this->flow->router->previewForward(Flow::OTHER, Flow::COORDINATOR, $route));
        self::assertTrue($this->flow->holds($route, Flow::HEAD));
    }

    public function testOnceTheHeadDecidedItIsTooLateAndTheSenderIsToldWhoDecided(): void
    {
        [, $route] = $this->flow->send();
        $this->forward($route);
        $this->flow->router->act(Flow::TENANT, Flow::HEAD, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);
        $trail = $this->trail($route);

        $this->refused(fn () => $this->takeBack($route), 'Head Lina');
        self::assertSame($trail, $this->trail($route));
        self::assertFalse($this->flow->holds($route, Flow::COORDINATOR));

        $mine = $this->where($route)['take_back'];
        self::assertSame([false, 'acted', 'Head Lina'], [$mine['can'], $mine['reason'], $mine['by']]);
        // A decision is nobody's to take back, whoever made it.
        $this->refused(fn () => $this->takeBack($route, Flow::HEAD), 'Only the person who sent it on');
    }

    public function testTheHeadsDecisionAfterItWasTakenBackIsRefusedAndSaysWhy(): void
    {
        [$submission, $route] = $this->flow->send();
        $this->forward($route);
        $this->takeBack($route);
        $trail = $this->trail($route);

        foreach ([RouteVerdict::APPROVED, RouteVerdict::REJECTED] as $verdict) {
            $this->refused(fn () => $this->flow->router->act(Flow::TENANT, Flow::HEAD, $route, RouteAction::ACKNOWLEDGED, 'Because.', $verdict), 'took it back');
        }
        self::assertSame($trail, $this->trail($route));
        self::assertNotSame('completed', $this->flow->submissions->find(Flow::TENANT, $submission)['state'] ?? null);
    }

    /**
     * Two connections: whoever holds the route first wins, and the other waits
     * for them and is then told what happened. SQLite has one writer, so the
     * order alone is covered by the tests above.
     */
    public function testTakingBackAndDecidingNeverCross(): void
    {
        $a = $this->flow->pdo;
        if ($a->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            self::markTestSkipped('Needs PostgreSQL: a row lock between two connections.');
        }
        $b = $this->secondConnection($a);
        $other = $this->flow->routerOn($b);
        $decide = static fn ($router, array $route): array => $router->act(Flow::TENANT, Flow::HEAD, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);

        // Taken back first: the decision waits, then is refused.
        [, $route] = $this->flow->send();
        $this->forward($route);
        $a->beginTransaction();
        $this->takeBack($route);
        $this->waits($b, static fn () => $decide($other, $route));
        $a->commit();
        $this->refused(static fn () => $decide($other, $route), 'took it back');

        // Decided first: taking back waits, then is refused.
        [, $route] = $this->flow->send();
        $this->forward($route);
        $a->beginTransaction();
        $decide($this->flow->router, $route);
        $this->waits($b, static fn () => $other->takeBack(Flow::TENANT, Flow::COORDINATOR, $route, null));
        $a->commit();
        $this->refused(static fn () => $other->takeBack(Flow::TENANT, Flow::COORDINATOR, $route, null), 'Head Lina');
        self::assertSame(['issued', 'forwarded', 'acknowledged'], array_column($this->trail($route), 'action'));
    }

    public function testANoteDoesNotStopItButAnyOtherActDoes(): void
    {
        [, $route] = $this->flow->send();
        $this->forward($route);
        $this->flow->router->act(Flow::TENANT, Flow::HEAD, $route, RouteAction::NOTED, 'Reading it.');
        self::assertTrue($this->where($route)['take_back']['can']);
        $this->takeBack($route);

        $this->forward($route);
        $this->flow->router->act(Flow::TENANT, Flow::HEAD, $route, RouteAction::RETURNED, 'Check the dates.');
        // It is with the coordinator already, so there is nothing to take.
        $this->refused(fn () => $this->takeBack($route), '');
        self::assertTrue($this->flow->holds($route, Flow::COORDINATOR));
    }

    public function testAskingForAnOpinionInTheNextStageCounts(): void
    {
        $this->flow->formId = $this->flow->form($this->flow->template([], 'Two readers', [
            'decision' => false, 'opinion_role_id' => Flow::ROLE_REVIEWER, 'opinion_days' => 7, 'first_act_closes' => true,
        ]), 'two_readers');
        [, $route] = $this->flow->send();
        $this->forward($route);
        self::assertTrue($this->where($route)['take_back']['can']);

        $this->flow->opinions->ask(Flow::TENANT, Flow::HEAD, (int) $route['id'], [Flow::REVIEWER], null, null);
        $this->refused(fn () => $this->takeBack($route), 'Head Lina');
    }

    public function testAnsweredOpinionsAreStillThereAndUnansweredOnesAreAskedAgain(): void
    {
        [, $route] = $this->flow->send();
        $id = (int) $route['id'];
        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, $id, [Flow::REVIEWER, Flow::REVIEWER_TWO], null, null);
        $first = $this->flow->opinions->forCoordinator(Flow::TENANT, Flow::COORDINATOR, $id)['opinions'][0]['id'] ?? 0;
        $this->flow->opinions->answer(Flow::TENANT, Flow::REVIEWER, $first, 'The budget is too low.');
        $this->forward($route);
        $this->takeBack($route);

        $view = $this->flow->opinions->forCoordinator(Flow::TENANT, Flow::COORDINATOR, $id);
        self::assertNotNull($view);
        self::assertTrue($view['can_ask']);
        self::assertSame(['answered', 'moved_on'], array_column($view['opinions'], 'status'));
        self::assertTrue($view['opinions'][0]['can_decide']);
        self::assertContains('Reviewer Dana', array_column($view['reviewers'], 'name'));
        // The head never learns that anybody was asked.
        self::assertNull($this->flow->opinions->forCoordinator(Flow::TENANT, Flow::HEAD, $id));
    }

    public function testAStageWithNobodyIsSaidBeforeAndCanBeTakenBack(): void
    {
        $this->flow->pdo->exec('UPDATE memberships SET role_id = ' . Flow::ROLE_MEMBER . ' WHERE profile_id = ' . Flow::HEAD);
        [, $route] = $this->flow->send();
        $next = $this->where($route)['next'];
        self::assertSame(['Head', 'decide', [], 0], [$next['stage'], $next['asks'], $next['people'], $next['total']]);

        $this->forward($route);
        self::assertSame('finished', $this->where($route)['now']['state']);
        $this->takeBack($route);
        self::assertTrue($this->flow->holds($route, Flow::COORDINATOR));
    }

    public function testWhereItGoesIsSaidWithoutWritingAnything(): void
    {
        [, $route] = $this->flow->send();
        $count = fn (string $table): int => $this->flow->count("SELECT COUNT(*) FROM {$table}");
        $before = [$count('document_route_events'), $count('document_route_recipients'), $count('notifications')];

        $where = $this->where($route);
        self::assertSame('Head', $where['next']['stage']);
        self::assertSame('decide', $where['next']['asks']);
        self::assertSame([['profile_id' => Flow::HEAD, 'name' => 'Head Lina']], $where['next']['people']);
        self::assertSame(['waiting', 'Coordinator', ['Coordinator Rana', 'Coordinator Sami']], [$where['now']['state'], $where['now']['stage'], $where['now']['people']]);
        self::assertNull($where['take_back']);
        self::assertSame($before, [$count('document_route_events'), $count('document_route_recipients'), $count('notifications')]);

        $this->forward($route);
        $where = $this->where($route);
        self::assertNull($where['next'], 'nothing left to pass on');
        self::assertSame('Coordinator Rana', $this->where($route, Flow::HEAD)['return_to']);
        self::assertSame(['Head', ['Head Lina'], 0], [$where['now']['stage'], $where['now']['people'], $where['now']['more']]);
        self::assertTrue($where['take_back']['can']);
        // The head decides, so there is nobody to pass it on to.
        self::assertNull($this->where($route, Flow::HEAD)['next']);
    }

    public function testWhereItIsStaysWithThePeopleItReached(): void
    {
        [$submission, $route] = $this->flow->send();
        $ask = fn (int $who): int => $this->flow->routesApi()->where(Flow::request('GET', '/x', $who), ['routeId' => (string) $route['id']])->getStatusCode();
        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, (int) $route['id'], [Flow::REVIEWER], null, null);
        self::assertSame(404, $ask(Flow::REVIEWER), 'a reviewer reads the form and nothing about the route');
        self::assertSame(404, $ask(Flow::APPLICANT));
        self::assertSame(404, $ask(Flow::MEMBER));
        self::assertSame(404, $ask(Flow::HEAD), 'it has not reached them');

        // Whoever dealt with it keeps the form, its trail and, later, the decision.
        $this->forward($route);
        $read = fn (): array => Flow::body($this->flow->routesApi()->bySubject(
            Flow::request('GET', '/api/routes?subject_type=form_submission&subject_id=' . $submission, Flow::COORDINATOR)
        ))['data'] ?? [];
        self::assertSame(['issued', 'forwarded'], array_column($read()['routes'][0]['trail'], 'action'));
        $this->flow->router->act(Flow::TENANT, Flow::HEAD, $route, RouteAction::ACKNOWLEDGED, 'Too costly.', RouteVerdict::REJECTED);
        self::assertSame('rejected', $read()['routes'][0]['trail'][2]['verdict']);
        self::assertSame(['finished', 'rejected'], [$this->where($route)['now']['state'], $this->where($route)['now']['outcome']]);
        // Also once they left the role, as before.
        $this->flow->pdo->exec('UPDATE memberships SET role_id = ' . Flow::ROLE_MEMBER . ' WHERE profile_id = ' . Flow::COORDINATOR);
        self::assertSame(200, $ask(Flow::COORDINATOR));
    }

    public function testTheListOfWhatIDealtWithSaysWhereItIs(): void
    {
        [, $route] = $this->flow->send();
        $this->forward($route);
        $inbox = new DocumentRoutingInboxSource($this->flow->recipients, $this->flow->settings);
        $done = static fn (int $who): array => array_values(array_filter(
            array_map(static fn ($item): array => $item->meta, $inbox->list(Flow::TENANT, $who, false, 20, 0)),
            static fn (array $meta): bool => !$meta['open'],
        ));

        $mine = $done(Flow::COORDINATOR);
        self::assertCount(1, $mine);
        self::assertSame([true, true, 'Head', ['Head Lina']], [$mine[0]['sent_on'], $mine[0]['can_take_back'], $mine[0]['now']['stage'], $mine[0]['now']['people']]);
        // The colleague whose item it closed sees where it is, and cannot take it back.
        $theirs = $done(Flow::COORDINATOR_TWO);
        self::assertSame([false, false, 'Head'], [$theirs[0]['sent_on'], $theirs[0]['can_take_back'], $theirs[0]['now']['stage']]);

        // Taken back and sent again: only the newest one can be taken back.
        $this->takeBack($route);
        $this->forward($route);
        self::assertSame([true, false], array_column($done(Flow::COORDINATOR), 'can_take_back'));

        $this->flow->router->act(Flow::TENANT, Flow::HEAD, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);
        self::assertSame([['finished', 'approved'], ['finished', 'approved']], array_map(static fn (array $meta): array => [$meta['now']['state'], $meta['now']['outcome']], $done(Flow::COORDINATOR)));
        self::assertSame([false, false], array_column($done(Flow::COORDINATOR), 'can_take_back'));
    }

    public function testTheOneWhoStandsInSeesAndTakesBackWhatTheySent(): void
    {
        [$submission, $route] = $this->flow->send();
        $this->flow->pdo->exec(
            "INSERT INTO away_periods (tenant_id, profile_id, delegate_profile_id, starts_on, back_on, covers)
             VALUES (1, " . Flow::COORDINATOR . ", " . Flow::MEMBER . ", '2020-01-01', '2099-01-01', '[\"flows\"]')"
        );
        $this->flow->router->act(Flow::TENANT, Flow::MEMBER, $route, RouteAction::FORWARDED, null);

        $inbox = new DocumentRoutingInboxSource($this->flow->recipients, $this->flow->settings);
        $items = $inbox->list(Flow::TENANT, Flow::MEMBER, false, 20, 0);
        self::assertCount(1, $items);
        self::assertSame(1, $inbox->count(Flow::TENANT, Flow::MEMBER, false));
        self::assertSame('Coordinator Rana', $items[0]->meta['on_behalf_of']['name'] ?? null);
        self::assertTrue($items[0]->meta['can_take_back']);

        $this->takeBack($route, Flow::MEMBER);
        self::assertTrue($this->flow->holds($route, Flow::COORDINATOR), 'it goes back to the person it was for');
        self::assertFalse($this->flow->holds($route, Flow::MEMBER));
        self::assertSame(Flow::COORDINATOR, $this->flow->events->listForRoute((int) $route['id'], Flow::TENANT)[2]['on_behalf_of_profile_id']);
        self::assertSame(200, $this->flow->routesApi()->bySubject(
            Flow::request('GET', '/api/routes?subject_type=form_submission&subject_id=' . $submission, Flow::MEMBER)
        )->getStatusCode());
    }

    public function testAWithdrawnFormIsNotTakenBack(): void
    {
        [$submission, $route] = $this->flow->send();
        $this->forward($route);
        $this->flow->pdo->exec("UPDATE form_submissions SET withdrawn_at = '2026-12-22 09:00:00' WHERE id = {$submission}");
        $this->refused(fn () => $this->takeBack($route), 'withdrawn');
    }

    public function testReturningStillWorksAfterItWasTakenBack(): void
    {
        [$submission, $route] = $this->flow->send();
        $this->flow->router->sendBack(Flow::TENANT, Flow::COORDINATOR, $route, 'Say how long.', RouteResume::SENDER);
        $this->flow->resubmit($submission);
        $this->forward($route);
        $this->takeBack($route);
        $this->forward($route);
        $this->flow->router->act(Flow::TENANT, Flow::HEAD, $route, RouteAction::RETURNED, 'Look again.');
        self::assertTrue($this->flow->holds($route, Flow::COORDINATOR));
    }

    public function testTheMigrationGoesDownOnlyWhileNothingWasTakenBack(): void
    {
        $pdo = $this->flow->pdo;
        $db = Database::withFactory(static fn () => $pdo);
        $db->forceConnect();
        // The later one first, as a rollback does.
        AddRouteChangedAndReturnAsked::down($db);
        AddRouteTakenBack::up($db);
        AddRouteTakenBack::down($db);
        [, $route] = $this->flow->send();
        $this->forward($route);
        try {
            $this->takeBack($route);
            self::fail('the trail took a word it does not know');
        } catch (PDOException) {
            self::assertTrue($this->flow->holds($route, Flow::HEAD), 'and nothing of it stayed');
        }
        AddRouteTakenBack::up($db);
        $this->takeBack($route);
        $this->expectException(\RuntimeException::class);
        AddRouteTakenBack::down($db);
    }

    /** @param array<string, mixed> $route */
    private function forward(array $route): void
    {
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::FORWARDED, null);
    }

    /** @param array<string, mixed> $route */
    private function takeBack(array $route, int $who = Flow::COORDINATOR): void
    {
        $this->flow->router->act(Flow::TENANT, $who, $route, RouteAction::TAKEN_BACK, null);
    }

    /**
     * @param array<string, mixed> $route
     * @return array<string, mixed>
     */
    private function where(array $route, int $who = Flow::COORDINATOR): array
    {
        $response = $this->flow->routesApi()->where(Flow::request('GET', '/x', $who), ['routeId' => (string) $route['id']]);
        self::assertSame(200, $response->getStatusCode(), $response->getBody());

        return Flow::body($response)['data'];
    }

    /**
     * @param array<string, mixed> $route
     * @return list<array<string, mixed>>
     */
    private function trail(array $route): array
    {
        $stmt = $this->flow->pdo->query('SELECT * FROM document_route_events WHERE route_id = ' . (int) $route['id'] . ' ORDER BY id');
        self::assertNotFalse($stmt);

        return array_values($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return array<string, mixed> */
    private function progress(int $submission): array
    {
        return $this->flow->progress->forSubmission(Flow::TENANT, $this->flow->submissions->find(Flow::TENANT, $submission) ?? [], Flow::APPLICANT);
    }

    /** @param \Closure(): mixed $act */
    private function refused(\Closure $act, string $because): void
    {
        try {
            $act();
        } catch (RoutingRejectedException $e) {
            self::assertStringContainsString($because, $e->clientMessage);

            return;
        }
        self::fail('It should have been refused.');
    }

    /** @param \Closure(): mixed $act */
    private function waits(PDO $pdo, \Closure $act): void
    {
        $pdo->exec("SET statement_timeout = '300ms'");
        try {
            $act();
            self::fail('It went ahead while the other person held the route.');
        } catch (PDOException) {
            // It waited, which is the proof. Its own transaction is undone.
            self::assertFalse($pdo->inTransaction());
        } finally {
            $pdo->exec('SET statement_timeout = 0');
        }
    }

    /** A second connection to the database the first one is on, whichever the harness made. */
    private function secondConnection(PDO $first): PDO
    {
        $dsn = (string) ($_ENV['PHPUNIT_PG_DSN'] ?? getenv('PHPUNIT_PG_DSN') ?: '');
        $read = static function (string $sql) use ($first): string {
            $stmt = $first->query($sql);
            self::assertNotFalse($stmt);

            return (string) $stmt->fetchColumn();
        };
        $database = $read('SELECT current_database()');
        $schema = $read('SELECT current_schema()');
        $pdo = new PDO(
            preg_match('/\bdbname=/i', $dsn) === 1
                ? (string) preg_replace('/\bdbname=[^;]*/i', 'dbname=' . $database, $dsn)
                : rtrim($dsn, ';') . ';dbname=' . $database,
            (string) ($_ENV['PHPUNIT_PG_USER'] ?? getenv('PHPUNIT_PG_USER') ?: 'whity'),
            (string) ($_ENV['PHPUNIT_PG_PASSWORD'] ?? getenv('PHPUNIT_PG_PASSWORD') ?: 'whity_dev'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC],
        );
        $pdo->exec('SET search_path TO "' . $schema . '", public');

        return $pdo;
    }
}
