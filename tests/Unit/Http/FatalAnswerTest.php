<?php

declare(strict_types=1);

namespace Tests\Unit\Http;

use PHPUnit\Framework\TestCase;
use Whity\Http\FatalAnswer;
use Whity\Sdk\Http\Request;
use Whity\Sdk\Http\Response;

/** WHIT-2049: a request that PHP stops itself still gets a sentence and a reference. */
final class FatalAnswerTest extends TestCase
{
    protected function tearDown(): void
    {
        FatalAnswer::end();
    }

    public function testEachStopHasItsSentenceAndAReference(): void
    {
        $cases = [
            ['Maximum execution time of 30 seconds exceeded', 'en', 503, 'This took too long, so we stopped it.'],
            ['Maximum execution time of 30 seconds exceeded', 'ar', 503, 'استغرق هذا وقتًا طويلًا فأوقفناه.'],
            ['Allowed memory size of 268435456 bytes exhausted (tried to allocate 4096 bytes)', 'en', 503, 'This is too much to show at once.'],
            ['Uncaught Error: Lina Odeh', 'en', 500, 'This page has a problem.'],
        ];
        foreach ($cases as [$message, $language, $status, $sentence]) {
            $answer = $this->answer($message, $language);
            self::assertNotNull($answer);
            $body = json_decode($answer->getBody(), true);
            self::assertSame($status, $answer->getStatusCode(), $message);
            self::assertStringStartsWith($sentence, $body['error']);
            self::assertMatchesRegularExpression('/^[0-9a-f]{4}-[0-9a-f]{4}$/', $body['reference']);
            self::assertStringNotContainsString('Lina', $answer->getBody());
            self::assertContains('nosniff', $answer->getHeaders(), 'it carries what every answer carries');
        }
    }

    /** The save, the email or the payment may be done already, so nobody is told to try again. */
    public function testAfterSomethingThatChangesThingsItSaysToCheckFirst(): void
    {
        $cases = [
            ['Allowed memory size of 268435456 bytes exhausted (tried to allocate 4096 bytes)', 'en', 503, 'This was stopped. Check whether it was saved before you try again.', ['reason' => 'too_much', 'outcome' => 'unknown']],
            ['Maximum execution time of 30 seconds exceeded', 'ar', 503, 'أُوقف هذا قبل أن يكتمل. تحقق هل حُفظ قبل أن تحاول مجددًا.', ['reason' => 'took_too_long', 'outcome' => 'unknown']],
            ['Uncaught Error: Lina Odeh', 'en', 500, 'This was stopped. Check whether it was saved before you try again.', ['outcome' => 'unknown']],
        ];
        foreach ($cases as [$message, $language, $status, $sentence, $details]) {
            $answer = $this->answer($message, $language, method: 'POST');
            self::assertNotNull($answer);
            $body = json_decode($answer->getBody(), true);
            self::assertSame([$status, $sentence, $details], [$answer->getStatusCode(), $body['error'], $body['details']]);
        }
        $looked = $this->answer('Allowed memory size of 1 bytes exhausted', 'en', method: 'HEAD');
        self::assertStringStartsWith('This is too much', json_decode((string) $looked?->getBody(), true)['error']);
    }

    public function testAWarningOrAWorkerThatStopsBetweenRequestsAnswersNobody(): void
    {
        self::assertNull($this->answer('Undefined variable', 'en', E_WARNING));

        FatalAnswer::begin(new Request('GET', '/api/v1/contacts'), []);
        FatalAnswer::end();
        self::assertNull(FatalAnswer::of(['type' => E_ERROR, 'message' => 'x', 'file' => 'x.php', 'line' => 1]));
    }

    private function answer(string $message, string $language, int $type = E_ERROR, string $method = 'GET'): ?Response
    {
        $request = new Request($method, '/api/v1/contacts');
        $request->setAttribute(Request::ATTR_LANGUAGE, $language);
        FatalAnswer::begin($request, ['X-Content-Type-Options' => 'nosniff']);
        $before = ini_set('error_log', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');
        try {
            return FatalAnswer::of(['type' => $type, 'message' => $message, 'file' => 'x.php', 'line' => 1]);
        } finally {
            ini_set('error_log', (string) $before);
        }
    }
}
