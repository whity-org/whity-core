<?php

declare(strict_types=1);

namespace Tests\Core\Document\Routing;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\CoordinatorFlow as Flow;
use Tests\Support\TwoConnections;
use Whity\Core\Document\Opinion\OpinionNotifier;
use Whity\Core\Document\Opinion\OpinionsInboxSource;
use Whity\Core\Document\Routing\DocumentRoutingInboxSource;
use Whity\Core\Document\Routing\RouteAction;
use Whity\Core\Document\Routing\RouteStepValueRepository;
use Whity\Core\Document\Routing\RouteTrailChain;
use Whity\Core\Document\Routing\RouteVerdict;
use Whity\Core\Document\Routing\RoutingNotifications;
use Whity\Core\Document\Routing\RoutingRejectedException;
use Whity\Core\Form\SubmissionNames;
use Whity\Core\Tenant\TenantContext;

/**
 * Changing what was sent on, and asking for it back once it is too late to
 * (WHIT-1856), on the real engine: a coordinator passes a form on with a note
 * and two values, and the head decides.
 */
final class RouteChangeSentRealEngineTest extends TestCase
{
    use TwoConnections;

    private const FIRST = ['summary' => 'Sound', 'file_no' => '7'];

    private Flow $flow;

    protected function setUp(): void
    {
        TenantContext::setTenantId(Flow::TENANT);
        $this->flow = new Flow();
        (new RoutingNotifications($this->flow->dispatcher(), $this->flow->settings, submissions: new SubmissionNames($this->flow->pdo)))
            ->subscribe($this->flow->hooks);
        $this->design();
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testTheSenderChangesTheirPartAndTheTrailKeepsBoth(): void
    {
        [$submission, $route] = $this->flow->send();
        $this->forward($route, 'First words', self::FIRST);
        $before = $this->trail($route);
        $answers = $this->flow->submissions->find(Flow::TENANT, $submission)['data'] ?? null;
        self::assertSame(['First words', self::FIRST, null, true], $this->sent($route));
        self::assertNull($this->where($route, Flow::HEAD)['changed']);

        $this->change($route, 'Better words', ['summary' => 'Sound, with one condition']);

        $after = $this->trail($route);
        $change = $after[count($after) - 1] ?? [];
        self::assertSame($before, array_slice($after, 0, -1), 'nothing before it was touched');
        self::assertSame([RouteAction::CHANGED, 'Better words', Flow::COORDINATOR], [$change['action'], $change['note'], (int) $change['actor_profile_id']]);
        $previous = RouteTrailChain::GENESIS;
        foreach ($after as $entry) {
            self::assertSame($previous, $entry['prev_hash']);
            self::assertSame(RouteTrailChain::entryHash($previous, (string) $entry['entry_body']), $entry['entry_hash']);
            $previous = $entry['entry_hash'];
        }
        // An answer taken out counts as taken out, and the first ones are still in the record.
        self::assertSame(
            ['summary' => 'Sound, with one condition', 'file_no' => ''],
            (new RouteStepValueRepository($this->flow->pdo))->valuesForRoute(Flow::TENANT, (int) $route['id'])
        );
        self::assertSame(4, $this->flow->count('SELECT COUNT(*) FROM route_step_values'));
        self::assertSame($answers, $this->flow->submissions->find(Flow::TENANT, $submission)['data'] ?? null, "the applicant’s answers are theirs");
        self::assertTrue($this->flow->holds($route, Flow::HEAD), 'it did not move');

        // The head reads that it changed, on the page and in the inbox.
        $changed = $this->where($route, Flow::HEAD)['changed'];
        self::assertSame(['Coordinator Rana', $change['occurred_at']], [$changed['by'], $changed['at']]);
        $inbox = new DocumentRoutingInboxSource($this->flow->recipients);
        self::assertSame($change['occurred_at'], $inbox->list(Flow::TENANT, Flow::HEAD, true, 20, 0)[0]->meta['changed_at']);

        // And is told once, however often it changes.
        $this->change($route, 'Final words', ['summary' => 'Sound']);
        $told = $this->told(RoutingNotifications::TYPE_CHANGED);
        self::assertSame([Flow::HEAD], array_column($told, 'to'));
        self::assertSame('Changed: Grant request from Applicant Huda', $told[0]['subject']);

        // It can still be taken back, and what was sent last is there to send again.
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::TAKEN_BACK, null);
        [$note, $values, , $can] = $this->sent($route);
        self::assertSame(['Final words', 'Sound', false], [$note, $values['summary'], $can]);
        $this->refused(fn () => $this->change($route, 'Again', self::FIRST), 'Only the person who sent it on');
        $this->forward($route, 'Final words', ['summary' => 'Sound']);
        self::assertNull($this->where($route, Flow::HEAD)['changed'], 'a new sending was not changed');
        $this->flow->router->act(Flow::TENANT, Flow::HEAD, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);
        self::assertSame('completed', $this->flow->submissions->find(Flow::TENANT, $submission)['state'] ?? null);
    }

    public function testNobodyButTheSenderChangesIt(): void
    {
        [, $route] = $this->flow->send();
        $this->refused(fn () => $this->change($route, 'x', self::FIRST), 'Only the person who sent it on');
        $this->forward($route, null, self::FIRST);
        foreach ([Flow::COORDINATOR_TWO, Flow::HEAD, Flow::APPLICANT, Flow::REVIEWER, Flow::MEMBER] as $person) {
            $this->refused(fn () => $this->change($route, 'x', self::FIRST, $person), 'Only the person who sent it on');
            self::assertNull($this->flow->recipients->whereabouts()->sent(Flow::TENANT, $person, (int) $route['id']));
        }
        $act = fn (int $who): int => $this->flow->routesApi()->act(
            Flow::request('POST', '/x', $who, ['action' => 'changed', 'note' => 'x', 'values' => self::FIRST]),
            ['routeId' => (string) $route['id']],
        )->getStatusCode();
        self::assertSame(404, $act(Flow::MEMBER));
        self::assertSame(422, $act(Flow::HEAD));
        self::assertCount(2, $this->trail($route));
        self::assertSame(201, $act(Flow::COORDINATOR));
    }

    public function testAnotherWorkspaceReachesNothing(): void
    {
        [, $route] = $this->flow->send();
        $this->forward($route, 'First words', self::FIRST);
        $id = (int) $route['id'];
        $where = $this->flow->recipients->whereabouts();
        foreach ([RouteAction::CHANGED, RouteAction::RETURN_ASKED] as $action) {
            $this->refused(fn () => $this->flow->router->act(Flow::OTHER, Flow::COORDINATOR, $route, $action, 'x'), '');
        }
        $this->change($route, 'Better words', self::FIRST);
        self::assertNull($where->sent(Flow::OTHER, Flow::COORDINATOR, $id));
        self::assertNull($where->changed(Flow::OTHER, $id));
        self::assertSame([], $where->changedAt(Flow::OTHER, [$id]));
        self::assertNull($where->returnAsked(Flow::OTHER, $id));
        self::assertSame([], $this->flow->recipients->holdersNow(Flow::OTHER, $id));
        self::assertSame(['title' => null, 'applicant' => null], (new SubmissionNames($this->flow->pdo))->of(Flow::OTHER, (int) $route['subject_id']));
    }

    public function testOnceTheHeadDecidedNothingIsChanged(): void
    {
        [, $route] = $this->flow->send();
        $this->forward($route, null, self::FIRST);
        $this->flow->router->act(Flow::TENANT, Flow::HEAD, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);
        $trail = $this->trail($route);
        $this->refused(fn () => $this->change($route, 'Late', self::FIRST), 'Head Lina has already worked on this');
        self::assertSame($trail, $this->trail($route));
        self::assertNull($this->where($route)['sent']);
        // It ended there, so nobody is left to ask.
        self::assertFalse($this->where($route)['can_ask_return']);
        $this->refused(fn () => $this->askReturn($route), 'nobody to ask');
    }

    public function testWhatIsRefusedChangesNothing(): void
    {
        [, $route] = $this->flow->send();
        $this->forward($route, 'First words', self::FIRST);
        $trail = $this->trail($route);
        $this->refused(fn () => $this->change($route, ' ', ['file_no' => '8']), 'Fill in');
        $this->refused(fn () => $this->change($route, 'First words', self::FIRST), 'already sent');
        $this->refused(fn () => $this->change($route, 'x', self::FIRST + ['budget' => '900']), 'does not ask for');
        $this->refused(fn () => $this->change($route, 'x', self::FIRST + ['supervisor' => (string) Flow::STRANGER]), 'in this workspace');
        // Naming somebody the head’s stage leaves out would change who gets it.
        $this->refused(fn () => $this->change($route, 'x', self::FIRST + ['supervisor' => (string) Flow::HEAD]), 'Who gets it depends on');
        $this->refused(fn () => $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::CHANGED, 'x', RouteVerdict::APPROVED), 'no decision');
        self::assertSame($trail, $this->trail($route));
        self::assertSame(2, $this->flow->count('SELECT COUNT(*) FROM route_step_values'));
    }

    public function testOnceSomebodyWorkedOnItTheyAreAskedToReturnItOnce(): void
    {
        // Two people decide, and both have to: one has answered, and the other still has it.
        $this->design(['rule_kind' => 'explicit', 'rule_config' => ['profile_ids' => [Flow::HEAD, Flow::MEMBER]], 'decision_quorum' => 'all']);
        [, $route] = $this->flow->send();
        $this->forward($route, null, self::FIRST);
        self::assertFalse($this->where($route)['can_ask_return'], 'it can be taken back');
        $this->refused(fn () => $this->askReturn($route), 'you can take it back yourself');

        $this->flow->router->act(Flow::TENANT, Flow::HEAD, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);
        $this->refused(fn () => $this->change($route, 'Late', self::FIRST), 'Head Lina');
        self::assertTrue($this->where($route)['can_ask_return']);
        $this->refused(fn () => $this->askReturn($route, Flow::HEAD), 'Only the person who sent it on');
        $this->askReturn($route);

        $told = $this->told(RoutingNotifications::TYPE_RETURN_ASKED);
        self::assertSame([Flow::MEMBER], array_column($told, 'to'));
        self::assertMatchesRegularExpression('/\p{Arabic}/u', $told[0]['data']['bodyAr']);
        self::assertTrue($this->flow->holds($route, Flow::MEMBER), 'whether to return it is theirs to decide');
        $seen = $this->where($route, Flow::MEMBER)['return_asked'];
        self::assertSame(['Coordinator Rana', false], [$seen['by'], $seen['mine']]);
        self::assertTrue($this->where($route)['return_asked']['mine']);
        self::assertFalse($this->where($route)['can_ask_return']);
        $this->refused(fn () => $this->askReturn($route), 'already asked');

        $this->flow->router->act(Flow::TENANT, Flow::MEMBER, $route, RouteAction::RETURNED, 'Here you are.');
        self::assertTrue($this->flow->holds($route, Flow::COORDINATOR));
        self::assertNull($this->where($route)['return_asked'], 'answered');
        $this->refused(fn () => $this->askReturn($route), 'already with you');
    }

    /** A decision is about what the person saw: they look at a change before they decide. */
    public function testADecisionMadeOnWhatChangedSinceIsRefusedUntilTheyLook(): void
    {
        [$submission, $route] = $this->flow->send();
        $id = (int) $route['id'];
        $this->forward($route, 'First words', ['summary' => 'Sound', 'supervisor' => (string) Flow::MEMBER]);
        $seen = $this->flow->router->state(Flow::TENANT, $id);
        // Other acts and notes change nothing the head read.
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::NOTED, 'A remark');
        $this->change($route, 'Better words', ['summary' => 'Sound, with one condition', 'supervisor' => (string) Flow::MEMBER]);
        $trail = $this->trail($route);

        $act = fn (array $body): \Whity\Core\Response => $this->flow->routesApi()->act(Flow::request('POST', '/x', Flow::HEAD, $body), ['routeId' => (string) $id]);
        foreach ([
            ['action' => 'acknowledged', 'verdict' => 'approved'],
            ['action' => 'acknowledged', 'verdict' => 'rejected', 'note' => 'No.'],
            ['action' => 'returned', 'note' => 'Why?'],
        ] as $body) {
            $refused = $act($body + ['seen' => $seen]);
            self::assertSame(409, $refused->getStatusCode());
            self::assertStringContainsString('Look at it first.', Flow::body($refused)['error']);
            self::assertSame($trail[count($trail) - 1]['occurred_at'] ?? null, Flow::body($refused)['changed_at']);
        }
        self::assertSame($trail, $this->trail($route));
        self::assertTrue($this->flow->holds($route, Flow::HEAD));

        // What differs, for the page to mark.
        $changed = $this->where($route, Flow::HEAD)['changed'];
        self::assertSame(['before' => 'First words', 'after' => 'Better words'], $changed['note']);
        self::assertSame([['key' => 'summary', 'before' => 'Sound', 'after' => 'Sound, with one condition']], $changed['values']);

        // Read again, the state is new, and the same decision goes through.
        $_GET = ['subject_type' => 'form_submission', 'subject_id' => (string) $submission];
        try {
            $read = Flow::body($this->flow->routesApi()->bySubject(Flow::request('GET', '/x', Flow::HEAD)))['data']['routes'][0]['state'];
        } finally {
            $_GET = [];
        }
        self::assertGreaterThan($seen, $read);
        self::assertSame(422, $act(['action' => 'acknowledged', 'verdict' => 'approved', 'seen' => 'x'])->getStatusCode());
        self::assertSame(201, $act(['action' => 'acknowledged', 'verdict' => 'approved', 'seen' => $read])->getStatusCode());
    }

    public function testTakenBackAndSentAgainIsLookedAtAgainToo(): void
    {
        [, $route] = $this->flow->send();
        $this->forward($route, 'First words', self::FIRST);
        $seen = $this->flow->router->state(Flow::TENANT, (int) $route['id']);
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::TAKEN_BACK, null);
        $this->forward($route, 'Other words', self::FIRST);
        $approve = fn (?int $state) => $this->flow->router->act(Flow::TENANT, Flow::HEAD, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED, seen: $state);
        $this->refused(static fn () => $approve($seen), 'sent to you again');
        $approve($this->flow->router->state(Flow::TENANT, (int) $route['id']));
        self::assertFalse($this->flow->holds($route, Flow::HEAD));
    }

    /** Clients from before it send nothing, and act as they did. */
    public function testWithoutAStateNothingIsCompared(): void
    {
        [, $route] = $this->flow->send();
        $this->forward($route, 'First words', self::FIRST);
        $this->change($route, 'Better words', self::FIRST);
        $status = $this->flow->routesApi()->act(
            Flow::request('POST', '/x', Flow::HEAD, ['action' => 'acknowledged', 'verdict' => 'approved']),
            ['routeId' => (string) $route['id']],
        )->getStatusCode();
        self::assertSame(201, $status);
    }

    /** One of two deciders answering is no reason for the other to look again. */
    public function testAColleaguesOwnDecisionNeverStopsAnother(): void
    {
        $this->design(['rule_kind' => 'explicit', 'rule_config' => ['profile_ids' => [Flow::HEAD, Flow::MEMBER]], 'decision_quorum' => 'all']);
        [, $route] = $this->flow->send();
        $this->forward($route, null, self::FIRST);
        $seen = $this->flow->router->state(Flow::TENANT, (int) $route['id']);
        foreach ([Flow::HEAD, Flow::MEMBER] as $person) {
            $this->flow->router->act(Flow::TENANT, $person, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED, seen: $seen);
        }
        self::assertSame([], $this->flow->recipients->holdersNow(Flow::TENANT, (int) $route['id']));
    }

    /** Asking for an opinion and sending back for changes are about what was read, too. */
    public function testAskingAndSendingBackLookFirst(): void
    {
        $this->design([
            'decision' => false, 'opinion_role_id' => Flow::ROLE_REVIEWER, 'opinion_days' => 7, 'allow_send_back' => true,
        ]);
        [, $route] = $this->flow->send();
        $id = (int) $route['id'];
        $this->forward($route, 'First words', self::FIRST);
        $seen = $this->flow->router->state(Flow::TENANT, $id);
        $this->change($route, 'Better words', self::FIRST);
        $ask = fn (?int $state) => $this->flow->opinions->ask(Flow::TENANT, Flow::HEAD, $id, [Flow::REVIEWER], null, null, $state);
        $back = fn (?int $state) => $this->flow->router->act(Flow::TENANT, Flow::HEAD, $route, RouteAction::SENT_BACK, 'More, please.', seen: $state);
        $this->refused(static fn () => $ask($seen), 'Look at it first.');
        $this->refused(static fn () => $back($seen), 'Look at it first.');
        self::assertSame(0, $this->flow->count('SELECT COUNT(*) FROM route_opinions'));
        $now = $this->flow->router->state(Flow::TENANT, $id);
        $ask($now);
        $back($now);
        self::assertFalse($this->flow->holds($route, Flow::HEAD));
    }

    /** Two connections: a decision that waited for the change is refused by it, never written over it. */
    public function testADecisionThatWaitedForTheChangeIsRefused(): void
    {
        $a = $this->flow->pdo;
        if ($a->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            self::markTestSkipped('Needs PostgreSQL: a row lock between two connections.');
        }
        $b = $this->secondConnection($a);
        $other = $this->flow->routerOn($b);
        [, $route] = $this->flow->send();
        $this->forward($route, null, self::FIRST);
        $seen = $other->state(Flow::TENANT, (int) $route['id']);
        $approve = static fn () => $other->act(Flow::TENANT, Flow::HEAD, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED, seen: $seen);

        $a->beginTransaction();
        $this->change($route, 'Better words', self::FIRST);
        // Not committed: the decision has to wait, whatever it saw.
        $this->waits($b, $approve);
        $a->commit();

        $this->refused($approve, 'Look at it first.');
        self::assertTrue($this->flow->holds($route, Flow::HEAD));
    }

    /** Two connections: whoever holds the route first wins, and the other is told what happened. */
    public function testChangingAndDecidingNeverCross(): void
    {
        $a = $this->flow->pdo;
        if ($a->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            self::markTestSkipped('Needs PostgreSQL: a row lock between two connections.');
        }
        $b = $this->secondConnection($a);
        $other = $this->flow->routerOn($b);
        [, $route] = $this->flow->send();
        $this->forward($route, null, self::FIRST);

        $a->beginTransaction();
        $this->change($route, 'Better words', self::FIRST);
        $this->waits($b, static fn () => $other->act(Flow::TENANT, Flow::HEAD, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED));
        $a->commit();

        $a->beginTransaction();
        $this->flow->router->act(Flow::TENANT, Flow::HEAD, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);
        $change = static fn () => $other->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::CHANGED, 'Late', values: self::FIRST);
        $this->waits($b, $change);
        $a->commit();
        $this->refused($change, 'Head Lina');
    }

    /** WHIT-1869: the form's own Arabic name, in the Inbox and in what the notices say. */
    public function testAnArabicReaderGetsTheFormsArabicName(): void
    {
        [$submission, $route] = $this->flow->send();
        $this->flow->pdo->prepare('UPDATE forms SET name = :name')->execute([':name' => '{"en":"Grant request","ar":"طلب منحة"}']);
        $names = new SubmissionNames($this->flow->pdo);
        self::assertSame([$submission => ['ar' => 'طلب منحة', 'en' => 'Grant request']], $names->forms(Flow::TENANT, [$submission, 0]));
        self::assertSame([], $names->forms(Flow::OTHER, [$submission]));
        self::assertSame('A title of its own', SubmissionNames::inArabic('A title of its own', ['en' => 'Grant request', 'ar' => 'طلب منحة']));

        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, (int) $route['id'], [Flow::REVIEWER], null, null);
        $opinions = (new OpinionsInboxSource($this->flow->opinionRows, $names))->list(Flow::TENANT, Flow::REVIEWER, true, 10, 0);
        self::assertSame(['Grant request', 'طلب منحة'], [$opinions[0]->title, $opinions[0]->meta['names']['ar'] ?? null]);
        $asked = array_values(array_filter($this->told(OpinionNotifier::REQUESTED), static fn (array $n): bool => $n['to'] === Flow::REVIEWER))[0];
        self::assertSame('مطلوب رأيك: طلب منحة: Orbit study', $asked['data']['subjectAr']);

        $this->forward($route, null, self::FIRST);
        $told = array_values(array_filter($this->told(RoutingNotifications::TYPE_AWAITING), static fn (array $n): bool => $n['to'] === Flow::HEAD))[0];
        self::assertSame(['Grant request from Applicant Huda is waiting for you', 'بانتظارك: طلب منحة من Applicant Huda'], [$told['subject'], $told['data']['subjectAr']]);
        $inbox = (new DocumentRoutingInboxSource($this->flow->recipients, $this->flow->settings, $names))->list(Flow::TENANT, Flow::HEAD, true, 10, 0);
        self::assertSame(['Grant request', 'طلب منحة'], [$inbox[0]->title, $inbox[0]->meta['names']['ar'] ?? null]);
    }

    public function testANoticeSaysWhichApplicationItIs(): void
    {
        [, $route] = $this->flow->send();
        $this->forward($route, null, self::FIRST);
        $told = array_values(array_filter($this->told(RoutingNotifications::TYPE_AWAITING), static fn (array $n): bool => $n['to'] === Flow::HEAD))[0];
        self::assertSame('Grant request from Applicant Huda is waiting for you', $told['subject']);
        self::assertSame('بانتظارك: Grant request من Applicant Huda', $told['data']['subjectAr']);
        self::assertStringContainsString('«Orbit study»', $told['data']['bodyAr']);
        $body = $this->flow->pdo->query("SELECT body FROM notifications WHERE type = 'document.routing.awaiting' ORDER BY id DESC LIMIT 1");
        self::assertNotFalse($body);
        self::assertSame('“Orbit study”. It is in your inbox.', $body->fetchColumn());

        // A reviewer is told which application, never who applied.
        [, $second] = $this->flow->send();
        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, (int) $second['id'], [Flow::REVIEWER], null, null);
        $asked = $this->told('document.opinion.requested')[0];
        self::assertStringContainsString('Grant request: Orbit study', $asked['subject']);
        self::assertStringNotContainsString('Huda', (string) json_encode($asked, JSON_UNESCAPED_UNICODE));
    }

    /** One engine serves many requests, so a person a refused act named is not left out of the next route. */
    public function testAPersonNamedInARefusedActIsStillAskedOnTheNextRoute(): void
    {
        $id = $this->flow->template(['exclude_named_in' => ['supervisor'], 'inputs' => [
            ['key' => 'supervisor', 'label' => 'Supervisor', 'label_ar' => null, 'type' => 'person', 'required' => false],
        ]], 'Leaves the supervisor out', ['exclude_named_in' => ['supervisor']]);
        $this->flow->formId = $this->flow->form($id, 'leaves_out');
        [, $route] = $this->flow->send();
        [, $waiting] = $this->flow->send();
        $refuse = function (int $named) use ($route): void {
            try {
                $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::ACKNOWLEDGED, null, values: ['supervisor' => (string) $named]);
                self::fail('a stage that collects opinions is passed on, not acknowledged');
            } catch (RoutingRejectedException) {
            }
        };

        $refuse(Flow::COORDINATOR_TWO);
        [, $next] = $this->flow->send();
        self::assertTrue($this->flow->holds($next, Flow::COORDINATOR_TWO));

        $refuse(Flow::HEAD);
        $preview = $this->flow->router->previewForward(Flow::TENANT, Flow::COORDINATOR, $waiting);
        self::assertSame([Flow::HEAD], array_map(static fn ($member): int => $member->profileId, $preview['stops'][0]['members'] ?? []));
    }

    /** @param array<string, mixed> $head */
    private function design(array $head = []): void
    {
        $id = $this->flow->template(['inputs' => [
            ['key' => 'summary', 'label' => 'Summary', 'label_ar' => null, 'required' => true],
            ['key' => 'file_no', 'label' => 'File number', 'label_ar' => null, 'required' => false],
            ['key' => 'supervisor', 'label' => 'Supervisor', 'label_ar' => null, 'type' => 'person', 'required' => false],
        ]], 'With values ' . count($head), $head + ['exclude_named_in' => ['supervisor']]);
        $this->flow->formId = $this->flow->form($id, 'with_values_' . count($head));
    }

    /**
     * @param array<string, mixed> $route
     * @return array{0: ?string, 1: array<string, string>, 2: ?string, 3: bool}
     */
    private function sent(array $route): array
    {
        $sent = $this->where($route)['sent'];

        return [$sent['note'], $sent['values'], $sent['changed_at'], $sent['can_change']];
    }

    /**
     * @param array<string, mixed> $route
     * @param array<string, string> $values
     */
    private function forward(array $route, ?string $note = null, array $values = []): void
    {
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::FORWARDED, $note, values: $values);
    }

    /**
     * @param array<string, mixed> $route
     * @param array<string, string> $values
     */
    private function change(array $route, ?string $note, array $values = [], int $who = Flow::COORDINATOR): void
    {
        $this->flow->router->act(Flow::TENANT, $who, $route, RouteAction::CHANGED, $note, values: $values);
    }

    /** @param array<string, mixed> $route */
    private function askReturn(array $route, int $who = Flow::COORDINATOR): void
    {
        $this->flow->router->act(Flow::TENANT, $who, $route, RouteAction::RETURN_ASKED, null);
    }

    /** @return list<array{type: string, to: int, subject: string, data: array<string, mixed>}> */
    private function told(string $type): array
    {
        return array_values(array_filter($this->flow->notices(), static fn (array $n): bool => $n['type'] === $type));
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
}
