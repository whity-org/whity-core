<?php

declare(strict_types=1);

namespace Tests\Core\Form;

use PHPUnit\Framework\TestCase;
use Tests\Support\CoordinatorFlow as Flow;
use Whity\Auth\RoleChecker;
use Whity\Core\Accounting\AccountingRejectedException;
use Whity\Core\Accounting\InvoiceRoutes;
use Whity\Core\Accounting\InvoiceRouteSubject;
use Whity\Core\Crm\CrmRejectedException;
use Whity\Core\Crm\DealWonRouteSubject;
use Whity\Core\Document\Routing\Jobs\WaitingForNobodyJob;
use Whity\Core\Document\Routing\NobodyAtStepNotice;
use Whity\Core\Document\Routing\RouteAction;
use Whity\Core\Document\Routing\RouteQuorum;
use Whity\Core\Document\Routing\RouteSubjectProviderInterface;
use Whity\Core\Document\Routing\RouteVerdict;
use Whity\Core\Document\Routing\RoutingPresenter;
use Whity\Core\Document\Routing\RoutingRejectedException;
use Whity\Core\Form\SubmissionRouteMoves;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Inventory\InventoryRejectedException;
use Whity\Core\Inventory\OperationRoutes;
use Whity\Core\Inventory\OrderRouteSubject;
use Whity\Core\Mail\WorkspaceRecipients;
use Whity\Core\Notification\NotificationDispatcher;
use Whity\Core\Notification\NotificationRepository;
use Whity\Core\Notification\TransportRegistry;
use Whity\Core\Queue\JobRepository;
use Whity\Core\Queue\QueueService;
use Whity\Core\Sales\QuoteRoutes;
use Whity\Core\Sales\QuoteRouteSubject;
use Whity\Core\Sales\SalesRejectedException;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Store\DatabaseSharedStore;
use Whity\Core\Tenant\TenantContext;

/**
 * WHIT-1373: a step nobody can do holds an item up; it never finishes it.
 */
final class NobodyAtStepRealEngineTest extends TestCase
{
    private Flow $flow;

    protected function setUp(): void
    {
        TenantContext::reset();
        TenantContext::setTenantId(Flow::TENANT);
        $this->flow = new Flow();
        $this->notice()->subscribe($this->flow->hooks);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testAFormNobodyCanReviewIsKeptAndStartsOnceSomebodyIsThere(): void
    {
        $this->membership(Flow::COORDINATOR, 'suspended');
        $this->membership(Flow::COORDINATOR_TWO, 'suspended');
        $sent = $this->submit();
        $id = (int) $sent['submission']['id'];

        self::assertFalse($sent['routed']);
        self::assertSame('waiting to start', $sent['submission']['state']);
        // Nothing of the refused route is left, or it would read as finished.
        self::assertSame(0, $this->flow->count('SELECT COUNT(*) FROM document_routes'));
        self::assertSame(0, $this->flow->count('SELECT COUNT(*) FROM document_route_events'));
        self::assertSame(1, $this->flow->count('SELECT COUNT(*) FROM form_submissions'));

        $told = $this->told();
        self::assertContains(Flow::HEAD, array_column($told, 'recipient_profile_id'));
        self::assertNotContains(Flow::COORDINATOR, array_column($told, 'recipient_profile_id'), 'Somebody who left is not told.');
        self::assertStringContainsString('Nobody can do “Coordinator” now.', $told[0]['body']);
        self::assertStringContainsString('لا أحد يستطيع تنفيذ «Coordinator» الآن.', (string) (json_decode((string) $told[0]['data'], true)['bodyAr'] ?? ''));

        $moves = $this->moves();
        $template = (int) ($this->flow->forms->find(Flow::TENANT, $this->flow->formId)['route_template_id'] ?? 0);
        self::assertSame([$id], $moves->openSubmissions(Flow::TENANT, $this->flow->formId));
        self::assertSame('nobody', $moves->run(Flow::TENANT, $this->flow->formId, $template, [$id], true, Flow::HEAD)[0]['reason']);
        self::assertSame('waiting to start', $this->state($id));

        $this->membership(Flow::COORDINATOR, 'active');
        self::assertTrue($moves->run(Flow::TENANT, $this->flow->formId, $template, [$id], false, Flow::HEAD)[0]['can_move']);
        self::assertSame('waiting to start', $this->state($id), 'A preview starts nothing.');
        $started = $moves->run(Flow::TENANT, $this->flow->formId, $template, [$id], true, Flow::HEAD)[0];
        self::assertSame([true, 'Coordinator', 1], [$started['can_move'], $started['to_step'], $started['people']]);
        self::assertSame('in progress', $this->state($id));
        self::assertTrue($this->flow->holds($this->flow->routeOf($id), Flow::COORDINATOR));
        self::assertSame(Flow::APPLICANT, $this->flow->routeOf($id)['created_by']);
        // Started once: it is an ordinary form on a route from here.
        self::assertSame('same_route', $moves->run(Flow::TENANT, $this->flow->formId, $template, [$id], true, Flow::HEAD)[0]['reason']);
    }

    public function testAdministratorsHearOnceADayAboutOneForm(): void
    {
        $this->membership(Flow::COORDINATOR, 'suspended');
        $this->membership(Flow::COORDINATOR_TWO, 'suspended');
        $first = (int) $this->submit()['submission']['id'];
        $once = count($this->told());
        self::assertGreaterThan(0, $once);

        $second = (int) $this->submit()['submission']['id'];
        self::assertCount($once, $this->told());
        self::assertSame([$first, $second], $this->moves()->openSubmissions(Flow::TENANT, $this->flow->formId), 'Both are in the list.');

        // The next day it is said again, for as long as it goes on.
        $this->flow->pdo->exec("UPDATE form_submissions SET route_waits_since = '2026-01-01 10:00:00'");
        $this->submit();
        self::assertCount(2 * $once, $this->told());
    }

    public function testAFormWithNoRouteStaysOutOfIt(): void
    {
        $this->flow->pdo->exec('UPDATE forms SET route_template_id = NULL');
        $sent = $this->submit();
        self::assertSame('not routed', $sent['submission']['state']);
        self::assertSame([], $this->told());
        self::assertSame([], $this->moves()->openSubmissions(Flow::TENANT, $this->flow->formId));
    }

    public function testOneOfAnyIsEnoughAndNobodyIsNot(): void
    {
        $this->flow->pdo->exec('UPDATE document_route_template_steps SET decision_quorum = ' . "'" . RouteQuorum::ANY . "'" . ' WHERE decision = TRUE');
        $this->flow->pdo->exec('UPDATE memberships SET role_id = ' . Flow::ROLE_HEAD . ' WHERE profile_id = ' . Flow::MEMBER);
        $this->membership(Flow::HEAD, 'suspended');
        [, $one] = $this->flow->send();
        [, $two] = $this->flow->send();
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $one, RouteAction::FORWARDED, null);
        self::assertTrue($this->flow->holds($one, Flow::MEMBER));

        // Invited and not there yet is not somebody who can decide.
        $this->membership(Flow::MEMBER, 'invited');
        try {
            $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $two, RouteAction::FORWARDED, null);
            self::fail('moved on to nobody');
        } catch (RoutingRejectedException $e) {
            $answer = RoutingPresenter::refused($e);
            $body = json_decode($answer->getBody(), true);
            self::assertSame([422, 'nobody_at_step', 'Head'], [$answer->getStatusCode(), $body['code'], $body['step']]);
            self::assertStringContainsString('has to accept first', $body['error']);
        }
        self::assertTrue($this->flow->holds($two, Flow::COORDINATOR));
        // The person who pressed read why, so nobody else is told.
        self::assertSame([], $this->told());
    }

    public function testALastStepThatIsOnlyReadHoldsNothingUp(): void
    {
        $this->flow->pdo->exec('UPDATE document_route_template_steps SET decision = FALSE, decision_quorum = NULL WHERE position = 2');
        $this->membership(Flow::HEAD, 'suspended');
        [$id, $route] = $this->flow->send();
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::FORWARDED, null);
        self::assertSame('completed', $this->state($id));
    }

    public function testAdministratorsHearOnceWhenEverybodyAStepWaitsForHasLeft(): void
    {
        [$id, $route] = $this->flow->send();
        $job = new WaitingForNobodyJob($this->flow->pdo, $this->notice(), new DatabaseSharedStore($this->flow->pdo));

        $this->membership(Flow::COORDINATOR, 'suspended');
        self::assertSame(0, $job->handle([])['told'], 'One of the two is still there.');

        $this->flow->pdo->exec('DELETE FROM memberships WHERE profile_id = ' . Flow::COORDINATOR_TWO);
        self::assertGreaterThan(0, $job->handle([])['told']);
        $told = count($this->told());
        self::assertStringContainsString('Nobody can do “Coordinator” now.', $this->told()[0]['body']);
        self::assertSame(0, $job->handle([])['told']);
        self::assertCount($told, $this->told());

        // It goes on waiting, and nothing was decided for anybody.
        self::assertSame('in progress', $this->state($id));
        self::assertTrue($this->flow->holds($route, Flow::COORDINATOR));
        self::assertNull($this->flow->events->latestVerdictOnRoute((int) $route['id'], Flow::TENANT));

        $this->membership(Flow::COORDINATOR, 'active');
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::FORWARDED, null);
        $this->flow->router->act(Flow::TENANT, Flow::HEAD, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);
        self::assertSame('completed', $this->state($id));
    }

    /** An account that is switched off holds a step up as one that left does, while the membership stays. */
    public function testAnAccountThatIsSwitchedOffIsNobody(): void
    {
        [$id, $route] = $this->flow->send();
        $this->account(Flow::HEAD, 'inactive');
        try {
            $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::FORWARDED, null);
            self::fail('moved on to nobody');
        } catch (RoutingRejectedException $e) {
            self::assertSame('nobody_at_step', json_decode(RoutingPresenter::refused($e)->getBody(), true)['code']);
        }
        $this->account(Flow::HEAD, 'active');
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::FORWARDED, null);

        // What waits already is told to administrators, and goes on once the account is back.
        $this->account(Flow::HEAD, 'inactive');
        $job = new WaitingForNobodyJob($this->flow->pdo, $this->notice(), new DatabaseSharedStore($this->flow->pdo));
        self::assertGreaterThan(0, $job->handle([])['told']);
        $this->account(Flow::HEAD, 'active');
        $this->flow->router->act(Flow::TENANT, Flow::HEAD, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);
        self::assertSame('completed', $this->state($id));
    }

    /** WHIT-2103: approved, and whoever approved it left before the certificate was signed. */
    public function testAdministratorsHearOfACertificateWhoseApproverLeft(): void
    {
        $flow = $this->flow;
        $template = $flow->template([], 'Guided');
        $flow->templates->update($template, Flow::TENANT, 'Guided', null, true, true);
        $flow->formId = $flow->form($template, 'guided_form');
        $ids = [];
        foreach ([1, 2, 3] as $ignored) {
            [$ids[], $route] = $flow->send();
            $flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::FORWARDED, null);
            $flow->router->act(Flow::TENANT, Flow::HEAD, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);
        }
        $job = new WaitingForNobodyJob($flow->pdo, $this->notice(), new DatabaseSharedStore($flow->pdo), 2);
        self::assertSame(0, $job->handle([])['told'], 'Whoever approved it is here, and has it on their own list.');

        $flow->pdo->exec("UPDATE route_certificates SET told_at = CURRENT_TIMESTAMP, place = 'The office' WHERE route_id = " . (int) $flow->routeOf($ids[0])['id']);
        $this->account(Flow::HEAD, 'inactive');
        self::assertGreaterThan(0, $job->handle([])['told']);
        $told = $this->told();
        self::assertStringContainsString('the certificate is still to be signed', $told[0]['subject']);
        self::assertStringContainsString('the person who approved it is no longer here', $told[0]['body']);
        $data = array_map(static fn (array $one): array => (array) json_decode((string) $one['data'], true), $told);
        self::assertStringContainsString('لم يعد هنا', $data[0]['bodyAr']);
        self::assertSame("/admin/routes/form_submission/{$ids[1]}?at=paper", $data[0]['url']);
        self::assertEqualsCanonicalizing([$ids[1], $ids[2]], array_values(array_unique(array_column($data, 'subject_id'))), 'Not the one that is signed.');
        self::assertContains(Flow::COORDINATOR, array_column($told, 'recipient_profile_id'));

        self::assertSame(0, $job->handle([])['told'], 'Once a week, not every hour.');
        $flow->pdo->exec('DELETE FROM shared_store');
        $this->account(Flow::HEAD, 'active');
        $this->membership(Flow::HEAD, 'suspended');
        self::assertGreaterThan(0, $job->handle([])['told'], 'Suspended here counts too, and it is said again while it waits.');
    }

    public function testNoneIsLeftOutHoweverManyWait(): void
    {
        $ids = [];
        for ($i = 0; $i < 5; $i++) {
            $ids[] = $this->flow->send()[0];
        }
        $this->membership(Flow::COORDINATOR, 'suspended');
        $this->membership(Flow::COORDINATOR_TWO, 'suspended');
        $job = new WaitingForNobodyJob($this->flow->pdo, $this->notice(), new DatabaseSharedStore($this->flow->pdo), 2);
        self::assertGreaterThan(0, $job->handle([])['told']);
        $about = array_map(static fn (array $n): int => (int) (json_decode((string) $n['data'], true)['subject_id'] ?? 0), $this->told());
        self::assertEqualsCanonicalizing($ids, array_values(array_unique($about)));
        self::assertSame(0, $job->handle([])['told']);
    }

    /** Whoever sends an invoice, a quote, an order or a won deal for approval reads why it can't go, and nothing starts. */
    public function testWhateverElseGoesForApprovalSaysItToWhoeverSendsIt(): void
    {
        $this->membership(Flow::COORDINATOR, 'suspended');
        $this->membership(Flow::COORDINATOR_TWO, 'suspended');
        foreach ([InvoiceRouteSubject::TYPE, QuoteRouteSubject::TYPE, OrderRouteSubject::PURCHASE_ORDER, DealWonRouteSubject::TYPE] as $type) {
            $provider = $this->createStub(RouteSubjectProviderInterface::class);
            $provider->method('type')->willReturn($type);
            $this->flow->subjects->register($provider);
        }
        $template = (int) ($this->flow->forms->find(Flow::TENANT, $this->flow->formId)['route_template_id'] ?? 0);
        $settings = static fn (int $tenant): array => array_fill_keys([
            SettingsRegistry::ACCOUNTING_INVOICE_ROUTE_TEMPLATE_ID,
            SettingsRegistry::SALES_QUOTE_ROUTE_TEMPLATE_ID,
            SettingsRegistry::INVENTORY_PURCHASE_ROUTE_TEMPLATE_ID,
            SettingsRegistry::CRM_WON_ROUTE_TEMPLATE_ID,
        ], (string) $template);
        $record = ['id' => 5, 'number' => 'N-5', 'kind' => 'purchase', 'title' => 'Orbit', 'contact_name' => 'Sunrise'];
        $router = $this->flow->router;
        $templates = $this->flow->templates;
        $sends = [
            'invoice' => fn (): ?int => (new InvoiceRoutes($router, $templates, $settings))->issue(Flow::TENANT, Flow::HEAD, $record),
            'quote' => fn (): ?int => (new QuoteRoutes($router, $templates, $settings))->issue(Flow::TENANT, Flow::HEAD, $record),
            'order' => fn (): ?int => (new OperationRoutes(new InventoryDb($this->flow->pdo), $router, $templates, Flow::roles(true), $settings))->issue(Flow::TENANT, Flow::HEAD, $record),
            'deal' => fn (): ?int => DealWonRouteSubject::routes($router, $templates, $settings)(Flow::TENANT, Flow::HEAD, $record, 100),
        ];
        foreach ($sends as $what => $send) {
            try {
                $send();
                self::fail($what . ' went to nobody');
            } catch (AccountingRejectedException | SalesRejectedException | InventoryRejectedException | CrmRejectedException $e) {
                self::assertSame([422, 'nobody_at_step', 'Coordinator'], [$e->status, $e->extra['code'] ?? null, $e->extra['step'] ?? null], $what);
            }
        }
        self::assertSame(0, $this->flow->count('SELECT COUNT(*) FROM document_routes'));
    }

    /** @return array{submission: array<string, mixed>, ignored: list<string>, routed: bool} */
    private function submit(): array
    {
        return $this->flow->issuer->submit(
            Flow::TENANT,
            Flow::APPLICANT,
            $this->flow->forms->find(Flow::TENANT, $this->flow->formId) ?? throw new \LogicException('no form'),
            $this->flow->fields->listForForm(Flow::TENANT, $this->flow->formId),
            ['subject' => 'Orbit study', 'budget' => '100'],
        );
    }

    private function membership(int $profileId, string $status): void
    {
        $this->flow->pdo->exec("UPDATE memberships SET status = '{$status}' WHERE tenant_id = " . Flow::TENANT . " AND profile_id = {$profileId}");
    }

    private function account(int $profileId, string $status): void
    {
        $this->flow->pdo->exec("UPDATE profiles SET status = '{$status}' WHERE id = {$profileId}");
    }

    private function state(int $submissionId): string
    {
        return (string) ($this->flow->submissions->find(Flow::TENANT, $submissionId)['state'] ?? '');
    }

    /** @return list<array<string, mixed>> */
    private function told(): array
    {
        $stmt = $this->flow->pdo->prepare('SELECT * FROM notifications WHERE type = :type ORDER BY id');
        $stmt->execute([':type' => NobodyAtStepNotice::TYPE]);

        return array_values($stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    private function moves(): SubmissionRouteMoves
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
        );
    }

    /** Only the head may manage forms here. */
    private function notice(): NobodyAtStepNotice
    {
        $roles = new class () extends RoleChecker {
            public function __construct()
            {
            }

            public function hasPermissionForProfile(int $profileId, string $permission, int $tenantId, ?string $resourceType = null, ?int $resourceId = null): bool
            {
                return in_array($profileId, [Flow::HEAD, Flow::COORDINATOR], true);
            }
        };

        return new NobodyAtStepNotice(
            $this->flow->pdo,
            new NotificationDispatcher(new NotificationRepository($this->flow->pdo), new TransportRegistry(), new QueueService(new JobRepository($this->flow->pdo))),
            new WorkspaceRecipients($this->flow->pdo, $roles),
        );
    }
}
