<?php

declare(strict_types=1);

namespace Tests\Core\Form;

use PHPUnit\Framework\TestCase;
use Tests\Support\CoordinatorFlow as Flow;
use Whity\Api\FormSubmissionsApiHandler;
use Whity\Core\Form\FormUploadRepository;
use Whity\Core\Form\SubmissionBrief;
use Whity\Core\Request;
use Whity\Core\Tenant\TenantContext;
use Whity\Storage\StorageDriverInterface;

/**
 * What an AI app is given when it reads form responses (WHIT-2354): short rows
 * with a total, questions beside their answers, and never a drawn signature.
 * Everyone else keeps the full answer.
 */
final class SubmissionBriefRealEngineTest extends TestCase
{
    private Flow $flow;

    protected function setUp(): void
    {
        TenantContext::setTenantId(Flow::TENANT);
        $this->flow = new Flow();
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testAnAppReadsShortRowsATotalAndWhereTheNextPageStarts(): void
    {
        $ids = [];
        for ($i = 0; $i < 25; $i++) {
            $ids[] = $this->big();
        }

        [$text, $body] = $this->read('list', '');
        self::assertCount(SubmissionBrief::LIST_LIMIT, $body['data']);
        self::assertSame(25, $body['total']);
        self::assertSame(20, $body['next_offset']);
        self::assertLessThan(10_000, mb_strlen($text));
        self::assertSame('Grant request', $body['data'][0]['form']);
        self::assertArrayNotHasKey('data', $body['data'][0]);
        self::assertArrayNotHasKey('answers', $body['data'][0]);

        [, $last] = $this->read('list', '&offset=20');
        self::assertCount(5, $last['data']);
        self::assertArrayNotHasKey('next_offset', $last);
        self::assertSame(array_reverse($ids), [...array_column($body['data'], 'id'), ...array_column($last['data'], 'id')]);

        [, $asked] = $this->read('list', '&answers=subject&limit=2');
        self::assertSame([['key' => 'subject', 'question' => 'Subject', 'answer' => 'Orbit study']], $asked['data'][0]['answers']);
    }

    public function testOneResponseIsTheQuestionsAndAnswersWithoutDefinitionsOrDrawings(): void
    {
        $id = $this->big();

        [$text, $body] = $this->read('show', '', $id);
        self::assertLessThan(15_000, mb_strlen($text));
        self::assertStringNotContainsString('strokes', $text);
        self::assertArrayNotHasKey('fields', $body['data']);
        $answers = array_column($body['data']['answers'], 'answer', 'key');
        self::assertSame('Orbit study', $answers['subject']);
        self::assertSame('Yes, all of it', $answers['agreed']);
        self::assertSame(['name' => 'Lina Nasser', 'signed_at' => '2026-12-01T08:00:00Z', 'drawn' => true], $answers['signature']);
        self::assertStringContainsString('answers=part_0 gives it in full', $answers['part_0']);
        self::assertSame(['budget'], $body['data']['not_answered']);
        self::assertFalse($body['data']['form_changed_since']);

        [, $one] = $this->read('show', '&answers=part_0', $id);
        self::assertSame(['part_0'], array_column($one['data']['answers'], 'key'));
        self::assertSame(4000, mb_strlen($one['data']['answers'][0]['answer']));

        [, $arabic] = $this->read('show', '&answers=agreed', $id, 'ar');
        self::assertSame('نعم، كله', $arabic['data']['answers'][0]['answer']);
    }

    public function testAPersonKeepsTheFullAnswerAndAnAppCanAskForIt(): void
    {
        $id = $this->big();

        [, $person] = $this->read('show', '', $id, 'en', 'user');
        self::assertArrayHasKey('fields', $person['data']);
        self::assertArrayHasKey('strokes', $person['data']['data']['signature']['drawing']);
        [, $list] = $this->read('list', '', null, 'en', 'user');
        self::assertArrayHasKey('data', $list['data'][0]);
        self::assertArrayNotHasKey('total', $list);

        [, $full] = $this->read('show', '&view=full', $id);
        self::assertSame($person['data'], $full['data']);
    }

    public function testAQuestionTheFormDoesNotHaveIsRefusedWithTheOnesItHas(): void
    {
        $id = $this->big();
        foreach ([$this->ask('show', '&answers=nothing', $id), $this->ask('list', '&answers=nothing')] as $response) {
            self::assertSame(422, $response->getStatusCode());
            self::assertStringContainsString('subject, budget', $response->getBody());
        }
    }

    /** A response the size of a real application: long texts and a drawn signature. */
    private function big(): int
    {
        $f = $this->flow;
        if (count($f->fields->listForForm(Flow::TENANT, $f->formId)) === 2) {
            for ($i = 0; $i < 30; $i++) {
                $f->fields->create(Flow::TENANT, $f->formId, "part_{$i}", 'textarea', ['en' => "Part {$i}"], str_repeat('Help. ', 40), false, [], [], null, null, null);
            }
            $f->fields->create(Flow::TENANT, $f->formId, 'agreed', 'select', ['en' => 'Agreed'], null, false, [['value' => 'y', 'label' => ['en' => 'Yes, all of it', 'ar' => 'نعم، كله']]], [], null, null, null);
            $f->fields->create(Flow::TENANT, $f->formId, 'signature', 'signature', ['en' => 'Signature'], null, false, [], [], null, null, null);
        }
        [$id] = $f->send();
        $data = ['subject' => 'Orbit study', 'agreed' => 'y', 'signature' => [
            'name' => 'Lina Nasser', 'signed_at' => '2026-12-01T08:00:00Z',
            'drawing' => ['w' => 600, 'h' => 200, 'strokes' => [array_fill(0, 4000, [100, 100])]],
        ]];
        for ($i = 0; $i < 30; $i++) {
            $data["part_{$i}"] = str_repeat('word', 1000);
        }
        $f->submissions->replaceValues(Flow::TENANT, $id, $data);

        return $id;
    }

    /** @return array{0: string, 1: array<string, mixed>} */
    private function read(string $what, string $more, ?int $id = null, string $language = 'en', string $type = 'mcp'): array
    {
        $response = $this->ask($what, $more, $id, $language, $type);
        self::assertSame(200, $response->getStatusCode(), $response->getBody());

        return [$response->getBody(), Flow::body($response)];
    }

    private function ask(string $what, string $more, ?int $id = null, string $language = 'en', string $type = 'mcp'): \Whity\Core\Response
    {
        $f = $this->flow;
        $handler = new FormSubmissionsApiHandler($f->forms, $f->fields, $f->submissions, $f->issuer, new FormUploadRepository($f->pdo), $this->createStub(StorageDriverInterface::class));
        $request = Flow::request('GET', '/api/form-submissions' . ($id === null ? '' : "/{$id}") . "?form_id={$f->formId}{$more}", Flow::COORDINATOR);
        $request->user = (object) ['profile_id' => Flow::COORDINATOR, 'type' => $type];
        $request->setAttribute(Request::ATTR_LANGUAGE, $language);

        return $what === 'show' ? $handler->show($request, ['id' => (string) $id]) : $handler->list($request);
    }
}
