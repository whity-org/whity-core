<?php

declare(strict_types=1);

namespace Tests\Core\Document\RouteTemplate;

use Database\Migrations\AddGuidedReviewToRouteTemplates;
use PHPUnit\Framework\TestCase;
use Tests\Support\CoordinatorFlow as Flow;
use Whity\Api\DocumentRouteTemplatesApiHandler;
use Whity\Api\FormSubmissionsApiHandler;
use Whity\Core\Document\Routing\RoutingRuleRegistry;
use Whity\Core\Document\RouteTemplate\GuidedReview;
use Whity\Core\Document\RouteTemplate\RouteTemplateGraph;
use Whity\Core\Form\FormUploadRepository;
use Whity\Core\Response;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\Database;
use Whity\Storage\LocalStorageDriver;

/**
 * WHIT-1857: the easy review pages are off until an admin turns them on for a
 * route template, and only a template they can show may have them.
 */
final class GuidedReviewRealEngineTest extends TestCase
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

    public function testNothingIsGuidedUntilSomebodyTurnsItOn(): void
    {
        [$submission, $route] = $this->flow->send();

        self::assertFalse($this->read($submission)['routes'][0]['guided']);
        // A template that existed before the column did.
        self::assertSame(0, $this->flow->count('SELECT COUNT(*) FROM document_route_templates WHERE guided_review'));
        self::assertFalse($this->template((int) $route['template_id'])['guided_review']);
    }

    public function testTurningItOnReachesRoutesAlreadyRunningAndTurningItOffTakesItAway(): void
    {
        [$submission, $route] = $this->flow->send();
        $id = (int) $route['template_id'];

        $on = $this->patch($id, ['guided_review' => true]);
        self::assertSame(200, $on->getStatusCode(), $on->getBody());
        self::assertTrue(Flow::body($on)['data']['guided_review']);
        self::assertTrue($this->read($submission)['routes'][0]['guided']);
        self::assertTrue($this->read($submission, Flow::COORDINATOR_TWO)['routes'][0]['guided']);

        // Renaming it says nothing about the pages, so it keeps them.
        self::assertTrue(Flow::body($this->patch($id, ['name' => 'Ethics review']))['data']['guided_review']);

        self::assertFalse(Flow::body($this->patch($id, ['guided_review' => false]))['data']['guided_review']);
        self::assertFalse($this->read($submission)['routes'][0]['guided']);
    }

    public function testATemplateThePagesCannotShowIsRefusedWithTheReason(): void
    {
        $id = $this->flow->template(['first_act_closes' => false, 'opinion_role_id' => null], 'Everybody reviews');

        $refused = $this->patch($id, ['guided_review' => true, 'name' => 'Renamed']);

        self::assertSame(422, $refused->getStatusCode());
        self::assertStringContainsString(GuidedReview::message(GuidedReview::ALL_MUST_ACT), $refused->getBody());
        // Refused as a whole: the name in the same request is not saved either.
        self::assertSame('Everybody reviews', $this->template($id)['name']);
        self::assertSame(422, $this->patch($id, ['guided_review' => 'yes'])->getStatusCode());
        self::assertSame(200, $this->patch($id, ['guided_review' => false])->getStatusCode());
        self::assertSame(
            [['code' => GuidedReview::ALL_MUST_ACT, 'position' => 1]],
            Flow::body($this->templatesApi()->show(Flow::request('GET', '/api/v1/document-route-templates/' . $id, Flow::HEAD), ['id' => (string) $id]))['data']['guided_problems'],
        );
    }

    public function testACertificateIsSignedByHandOnlyWhereSomebodyTurnedItOn(): void
    {
        [, $route] = $this->flow->send();
        $id = (int) $route['template_id'];
        // Nothing that was there before has one.
        self::assertSame(0, $this->flow->count('SELECT COUNT(*) FROM route_certificates'));
        self::assertFalse($this->template($id)['certificate_by_hand']);

        self::assertSame(422, $this->patch($id, ['certificate_by_hand' => true])->getStatusCode(), 'Easy review is off.');
        self::assertSame(422, $this->patch($id, ['guided_review' => true, 'certificate_by_hand' => true])->getStatusCode(), 'No final document.');
        self::assertFalse($this->template($id)['guided_review'], 'Refused as a whole.');

        $this->flow->pdo->exec("INSERT INTO document_route_template_steps (tenant_id, template_id, position, rule_kind, rule_config, label, kind)
            VALUES (" . Flow::TENANT . ", {$id}, 3, 'finalise', '{}', 'Certificate', 'finalise')");
        self::assertSame(422, $this->patch($id, ['certificate_by_hand' => 'yes'])->getStatusCode());
        $on = $this->patch($id, ['guided_review' => true, 'certificate_by_hand' => true]);
        self::assertSame(200, $on->getStatusCode(), $on->getBody());
        self::assertTrue(Flow::body($on)['data']['certificate_by_hand']);
        self::assertTrue(Flow::body($this->patch($id, ['name' => 'Ethics review']))['data']['certificate_by_hand']);

        // Nothing here makes a PDF, so the stage goes again before anything is sent.
        $this->flow->pdo->exec("DELETE FROM document_route_template_steps WHERE template_id = {$id} AND kind = 'finalise'");
        self::assertSame(0, $this->flow->count('SELECT COUNT(*) FROM route_certificates'), 'The one already running ends as it began.');
        $this->flow->send(Flow::MEMBER);
        self::assertSame(1, $this->flow->count('SELECT COUNT(*) FROM route_certificates'));
        $this->patch($id, ['certificate_by_hand' => false]);
        $this->flow->send(Flow::MEMBER);
        self::assertSame(1, $this->flow->count('SELECT COUNT(route_id) FROM route_certificates'));
    }

    public function testARunningRouteKeepsItsOwnShapeWhenTheTemplateIsRedrawnOrDeleted(): void
    {
        [$submission, $route] = $this->flow->send();
        $id = (int) $route['template_id'];
        $this->patch($id, ['guided_review' => true]);

        // Redrawn into something the pages can't show: this route didn't change.
        $this->flow->pdo->exec('UPDATE document_route_template_steps SET first_act_closes = FALSE WHERE tenant_id = ' . Flow::TENANT . ' AND template_id = ' . $id);
        self::assertTrue($this->read($submission)['routes'][0]['guided']);

        // A route started from the new drawing falls back by itself.
        [$later] = $this->flow->send(Flow::MEMBER);
        self::assertFalse($this->read($later)['routes'][0]['guided']);

        $this->flow->templates->delete($id, Flow::TENANT);
        self::assertFalse($this->read($submission)['routes'][0]['guided']);
    }

    public function testAnotherWorkspaceCanNeitherTurnItOnNorSeeIt(): void
    {
        [$submission, $route] = $this->flow->send();
        $id = (int) $route['template_id'];

        TenantContext::reset();
        TenantContext::setTenantId(Flow::OTHER);
        self::assertSame(404, $this->patch($id, ['guided_review' => true], Flow::STRANGER)->getStatusCode());
        self::assertSame(404, $this->flow->routesApi()->bySubject($this->subject($submission, Flow::STRANGER))->getStatusCode());

        TenantContext::reset();
        TenantContext::setTenantId(Flow::TENANT);
        self::assertFalse($this->template($id)['guided_review']);

        // The flag belongs to the workspace's own template, never to another's with that id.
        $this->patch($id, ['guided_review' => true]);
        $steps = $this->flow->steps->listForRoute((int) $route['id'], Flow::TENANT);
        self::assertTrue((new GuidedReview($this->flow->templates))->appliesTo(Flow::TENANT, $route, $steps, []));
        self::assertFalse((new GuidedReview($this->flow->templates))->appliesTo(Flow::OTHER, $route, $steps, []));
    }

    public function testTheAnswersComeWithTheirSectionsAndTheQuestionsNotAsked(): void
    {
        $f = $this->flow;
        $form = $f->form((int) $f->template([], 'Sections'), 'sections_form');
        $f->forms->update(Flow::TENANT, $form, ['sections' => [['key' => 'people', 'title' => ['en' => 'The people']]]]);
        $add = static fn (string $key, string $type, ?array $when): int => $f->fields->create(
            Flow::TENANT, $form, $key, $type, ['en' => $key], null, false, [], [], null, 'people', null, $when
        );
        $add('children', 'checkbox', null);
        $add('consent', 'text', ['field' => 'children', 'equals' => true]);
        $row = $f->forms->find(Flow::TENANT, $form) ?? throw new \LogicException('no form');
        $sent = (int) $f->issuer->submit(Flow::TENANT, Flow::APPLICANT, $row, $f->fields->listForForm(Flow::TENANT, $form), ['subject' => 'Orbit', 'children' => false])['submission']['id'];

        $handler = new FormSubmissionsApiHandler($f->forms, $f->fields, $f->submissions, $f->issuer, new FormUploadRepository($f->pdo), new LocalStorageDriver(sys_get_temp_dir()));
        $content = $handler->contentForReviewer(Flow::TENANT, $sent);

        self::assertNotNull($content);
        self::assertSame([null, 'people'], array_column($content['sections'], 'key'));
        self::assertSame(['children', 'consent'], $content['sections'][1]['field_keys']);
        self::assertSame(['en' => 'The people'], $content['sections'][1]['title']);
        self::assertSame(['consent'], $content['hidden']);
        self::assertNull($handler->contentForReviewer(Flow::OTHER, $sent));
    }

    public function testOnlyFormsAreGuided(): void
    {
        [, $route] = $this->flow->send();
        $this->patch((int) $route['template_id'], ['guided_review' => true]);
        $steps = $this->flow->steps->listForRoute((int) $route['id'], Flow::TENANT);
        $guided = new GuidedReview($this->flow->templates);

        self::assertTrue($guided->appliesTo(Flow::TENANT, $route, $steps, []));
        self::assertFalse($guided->appliesTo(Flow::TENANT, ['subject_type' => 'document'] + $route, $steps, []));
        self::assertFalse($guided->appliesTo(Flow::TENANT, ['template_id' => null] + $route, $steps, []));
    }

    public function testTheMigrationCanBeUndoneAndRunAgain(): void
    {
        if ($this->flow->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            self::markTestSkipped('The migration is PostgreSQL.');
        }
        $db = Database::withFactory(fn (): \PDO => $this->flow->pdo);
        $db->forceConnect();
        AddGuidedReviewToRouteTemplates::down($db);
        AddGuidedReviewToRouteTemplates::up($db);
        AddGuidedReviewToRouteTemplates::up($db);

        self::assertSame(0, $this->flow->count('SELECT COUNT(*) FROM document_route_templates WHERE guided_review'));
    }

    public function testATemplateChosenForApprovalsInTheSettingsIsNotDeleted(): void
    {
        [, $route] = $this->flow->send();
        $id = (int) $route['template_id'];
        $delete = fn (): Response => $this->templatesApi()->destroy(
            Flow::request('DELETE', '/api/v1/document-route-templates/' . $id, Flow::HEAD),
            ['id' => (string) $id]
        );

        $this->flow->settings->setTenant(Flow::TENANT, SettingsRegistry::ACCOUNTING_BILL_ROUTE_TEMPLATE_ID, (string) $id);
        $refused = $delete();
        self::assertSame(409, $refused->getStatusCode());
        self::assertSame('route_in_use', Flow::body($refused)['details']['code'] ?? null);
        self::assertNotNull($this->flow->templates->findById($id, Flow::TENANT));

        $this->flow->settings->setTenant(Flow::TENANT, SettingsRegistry::ACCOUNTING_BILL_ROUTE_TEMPLATE_ID, '0');
        self::assertSame(200, $delete()->getStatusCode());
    }

    /** @return array<string, mixed> */
    private function read(int $submission, int $by = Flow::COORDINATOR): array
    {
        $response = $this->flow->routesApi()->bySubject($this->subject($submission, $by));
        self::assertSame(200, $response->getStatusCode(), $response->getBody());

        return Flow::body($response)['data'];
    }

    private function subject(int $submission, int $by): \Whity\Core\Request
    {
        return Flow::request('GET', '/api/v1/routes?subject_type=form_submission&subject_id=' . $submission, $by);
    }

    /** @return array<string, mixed> */
    private function template(int $id): array
    {
        return $this->flow->templates->findById($id, Flow::TENANT) ?? throw new \LogicException('no template');
    }

    /** @param array<string, mixed> $body */
    private function patch(int $id, array $body, int $by = Flow::HEAD): Response
    {
        return $this->templatesApi()->update(Flow::request('PATCH', '/api/v1/document-route-templates/' . $id, $by, $body), ['id' => (string) $id]);
    }

    private function templatesApi(): DocumentRouteTemplatesApiHandler
    {
        return new DocumentRouteTemplatesApiHandler(
            $this->flow->templates,
            new RouteTemplateGraph(new RoutingRuleRegistry()),
            $this->flow->settings,
        );
    }
}
