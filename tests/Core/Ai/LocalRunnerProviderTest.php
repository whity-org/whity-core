<?php

declare(strict_types=1);

namespace Tests\Core\Ai;

use PHPUnit\Framework\TestCase;
use Whity\Core\Ai\LocalProcess;
use Whity\Core\Ai\LocalRunnerProvider;
use Whity\Sdk\Ai\ModelMessage;
use Whity\Sdk\Ai\ModelRefused;
use Whity\Sdk\Ai\ModelRequest;
use Whity\Sdk\Ai\ModelTool;

/** The server's own Claude Code or Codex (WHIT-1631), with a scripted process. */
final class LocalRunnerProviderTest extends TestCase
{
    public function testRunsTheCommandWithoutAShellAndReadsClaudeCodesJson(): void
    {
        $process = new class implements LocalProcess {
            /** @var list<string> */
            public array $command = [];
            public string $stdin = '';

            public function run(array $command, string $stdin, int $timeoutSeconds): array
            {
                $this->command = $command;
                $this->stdin = $stdin;

                return ['exit' => 0, 'stdout' => json_encode(['type' => 'result', 'result' => 'Two bookings.', 'usage' => ['input_tokens' => 9, 'output_tokens' => 4]]) ?: ''];
            }
        };
        $provider = new LocalRunnerProvider($process, 'claude -p --output-format "json"');

        $reply = $provider->send(new ModelRequest([ModelMessage::user('Today?')], system: 'Be brief.'), 'local', '');

        $this->assertSame(['claude', '-p', '--output-format', 'json'], $process->command);
        $this->assertSame("Be brief.\n\nUser: Today?\n", $process->stdin);
        $this->assertSame('Two bookings.', $reply->text);
        $this->assertSame(9, $reply->usage->inputTokens);
    }

    public function testIsOffWithoutACommandAndRefusesTools(): void
    {
        $process = new class implements LocalProcess {
            public function run(array $command, string $stdin, int $timeoutSeconds): array
            {
                return ['exit' => 0, 'stdout' => 'plain words'];
            }
        };

        $off = new LocalRunnerProvider($process, '  ');
        $this->assertFalse($off->configured());

        $on = new LocalRunnerProvider($process, 'codex exec -');
        try {
            $on->send(new ModelRequest([ModelMessage::user('Hi')], tools: [new ModelTool('x', 'y')]), 'local', '');
            $this->fail('Tools are refused.');
        } catch (ModelRefused $e) {
            $this->assertSame(ModelRefused::NOT_AVAILABLE, $e->reason);
        }
        $this->assertSame('plain words', $on->send(new ModelRequest([ModelMessage::user('Hi')]), 'local', '')->text);
    }
}
