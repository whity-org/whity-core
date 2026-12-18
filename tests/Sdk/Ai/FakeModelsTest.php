<?php

declare(strict_types=1);

namespace Tests\Sdk\Ai;

use PHPUnit\Framework\TestCase;
use Whity\Sdk\Ai\ModelEvent;
use Whity\Sdk\Ai\ModelMessage;
use Whity\Sdk\Ai\ModelPart;
use Whity\Sdk\Ai\ModelRefused;
use Whity\Sdk\Ai\ModelReply;
use Whity\Sdk\Ai\ModelRequest;
use Whity\Sdk\Testing\FakeModels;

/** SDK 1.222: a plugin's tests ask a scripted model (WHIT-1631). */
final class FakeModelsTest extends TestCase
{
    public function testAnswersInOrderAndRefusesWhenTheScriptRunsOut(): void
    {
        $models = (new FakeModels())->answers('Two bookings.')->callsTool('make_booking', ['when' => '10:00']);
        $request = new ModelRequest([ModelMessage::user('Today?')], purpose: 'acme.summary');

        $this->assertSame('Two bookings.', $models->ask($request)->text);
        $events = [];
        $reply = $models->stream($request, static function (ModelEvent $e) use (&$events): void {
            $events[] = $e->type;
        });
        $this->assertSame(ModelReply::TOOL_CALLS, $reply->stopReason);
        $this->assertSame([ModelEvent::TOOL_CALL], $events);
        $this->assertSame(ModelPart::TOOL_CALL, ModelMessage::fromReply($reply)->parts[0]->type);
        $this->assertCount(2, $models->requests());

        $this->expectException(ModelRefused::class);
        $models->ask($request);
    }

    public function testARequestRefusesWhatIsNotARequest(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ModelRequest([ModelMessage::user('Hi')], provider: 'openai');
    }
}
