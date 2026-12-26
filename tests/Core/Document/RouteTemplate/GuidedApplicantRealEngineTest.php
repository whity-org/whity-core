<?php

declare(strict_types=1);

namespace Tests\Core\Document\RouteTemplate;

use PHPUnit\Framework\TestCase;
use Tests\Support\CoordinatorFlow as Flow;
use Whity\Api\FormSubmissionsApiHandler;
use Whity\Core\Document\Routing\RouteAction;
use Whity\Core\Document\Routing\RouteVerdict;
use Whity\Core\Document\RouteTemplate\RouteCertificateRepository;
use Whity\Core\Form\FormUploadRepository;
use Whity\Core\Response;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Tenant\TenantContext;
use Whity\Storage\LocalStorageDriver;

/** What the applicant reads on their own easy page (WHIT-1867), and what they never do. */
final class GuidedApplicantRealEngineTest extends TestCase
{
    private Flow $flow;
    private int $template;

    protected function setUp(): void
    {
        $this->flow = new Flow();
        TenantContext::setTenantId(Flow::TENANT);
        $this->template = $this->flow->template([], 'Guided');
        $this->flow->formId = $this->flow->form($this->template, 'guided_form');
        // The workspace names reviewers elsewhere; these pages never do.
        $this->flow->settings->setTenant(Flow::TENANT, SettingsRegistry::FORMS_SHOW_REVIEWER_NAMES, 'true');
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testNobodyIsNamedFromTheFirstDayToTheCertificate(): void
    {
        $this->turn(true, true);
        [$submission, $route] = $this->flow->send();
        $router = $this->flow->router;
        $router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::SENT_BACK, 'Say when it starts.');
        $mine = $this->mine($submission);
        self::assertTrue($mine['progress']['can_resubmit']);
        self::assertSame(['Say when it starts.'], array_column($mine['progress']['notes'], 'note'));

        $this->flow->resubmit($submission);
        $router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::FORWARDED, 'Fine.');
        $router->act(Flow::TENANT, Flow::HEAD, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);
        $mine = $this->mine($submission);
        self::assertSame(['in progress', null], [$mine['state'], $mine['progress']['certificate']]);
        self::assertStringNotContainsStringIgnoringCase('approved', json_encode($mine['progress'], JSON_THROW_ON_ERROR));

        (new RouteCertificateRepository($this->flow->pdo))->tell(Flow::TENANT, (int) $route['id'], Flow::HEAD, 'Room 4');
        $mine = $this->mine($submission);
        self::assertSame(['completed', 'Room 4'], [$mine['state'], $mine['progress']['certificate']['place'] ?? null]);
        self::assertSame(['done', 'done'], array_column($mine['progress']['stages'], 'status'));
    }

    public function testItComesWithTheFormsOwnSections(): void
    {
        $this->turn(true, false);
        [$submission] = $this->flow->send();
        $mine = $this->mine($submission);

        self::assertSame(['headline', 'sections', 'hidden', 'references'], array_keys($mine['reading']));
        self::assertSame([['subject', 'budget']], array_column($mine['reading']['sections'], 'field_keys'));
        self::assertSame([true], array_column($this->listed(Flow::APPLICANT), 'easy'));
    }

    public function testOffItIsThePageTheyAlwaysHad(): void
    {
        [$submission, $route] = $this->flow->send();
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::FORWARDED, null);
        $body = json_decode($this->show($submission, Flow::APPLICANT)->getBody(), true, flags: JSON_THROW_ON_ERROR)['data'];

        self::assertSame([false, null], [$body['progress']['easy'], $body['reading']]);
        self::assertTrue($body['progress']['shows_reviewers']);
        self::assertSame(['Coordinator Rana'], $body['progress']['stages'][0]['reviewers']);
        self::assertSame([false], array_column($this->listed(Flow::APPLICANT), 'easy'));
    }

    public function testItIsNobodyElses(): void
    {
        $this->turn(true, true);
        [$submission] = $this->flow->send();
        foreach ([Flow::COORDINATOR, Flow::HEAD, Flow::STRANGER] as $other) {
            self::assertSame(404, $this->show($submission, $other)->getStatusCode());
            self::assertSame([], $this->listed($other));
        }
        TenantContext::reset();
        TenantContext::setTenantId(Flow::OTHER);
        self::assertSame(404, $this->show($submission, Flow::APPLICANT)->getStatusCode());
        self::assertSame([], $this->flow->progress->easyOnes(Flow::OTHER, [$submission]));
    }

    /** @return array<string, mixed> read as the applicant, with nobody's name in it */
    private function mine(int $submission): array
    {
        $response = $this->show($submission, Flow::APPLICANT);
        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        $body = json_decode($response->getBody(), true, flags: JSON_THROW_ON_ERROR)['data'];
        self::assertTrue($body['progress']['easy']);
        self::assertFalse($body['progress']['shows_reviewers']);
        foreach (['Rana', 'Lina', 'Reviewer'] as $name) {
            self::assertStringNotContainsString($name, $response->getBody());
        }

        return $body;
    }

    private function show(int $submission, int $by): Response
    {
        return $this->api()->showMine(Flow::request('GET', '/x', $by), ['id' => (string) $submission]);
    }

    /** @return list<array<string, mixed>> */
    private function listed(int $by): array
    {
        return Flow::body($this->api()->listMine(Flow::request('GET', '/x', $by)))['data'];
    }

    private function api(): FormSubmissionsApiHandler
    {
        $f = $this->flow;

        return new FormSubmissionsApiHandler($f->forms, $f->fields, $f->submissions, $f->issuer, new FormUploadRepository($f->pdo), new LocalStorageDriver(sys_get_temp_dir()), $f->progress);
    }

    private function turn(bool $guided, bool $certificate): void
    {
        $this->flow->templates->update($this->template, Flow::TENANT, 'Guided', null, $guided, $certificate);
    }
}
