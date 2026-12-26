<?php

declare(strict_types=1);

namespace Tests\Core\Ai;

use PHPUnit\Framework\TestCase;
use Whity\Core\Ai\LocalProcess;
use Whity\Core\Ai\LocalRunnerProvider;
use Whity\Core\Ai\ProcLocalProcess;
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

        $this->assertSame(['claude', '-p', '--output-format', 'json', '--strict-mcp-config', '--tools', ''], $process->command);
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

    public function testACommandThatNamesItsToolsAndAnyOtherProgramRunAsWritten(): void
    {
        foreach ([
            '/usr/bin/claude -p --tools "" --strict-mcp-config' => ['/usr/bin/claude', '-p', '--tools', '', '--strict-mcp-config'],
            'codex exec -' => ['codex', 'exec', '-'],
        ] as $command => $words) {
            $process = new class implements LocalProcess {
                /** @var list<string> */
                public array $command = [];

                public function run(array $command, string $stdin, int $timeoutSeconds): array
                {
                    $this->command = $command;

                    return ['exit' => 0, 'stdout' => 'ok'];
                }
            };
            (new LocalRunnerProvider($process, $command))->send(new ModelRequest([ModelMessage::user('Hi')]), 'local', '');
            $this->assertSame($words, $process->command);
        }
    }

    /** WHIT-2081: the server's own settings and folder are not the program's business. */
    public function testTheProgramStartsInANewEmptyFolderWithoutTheServersSettings(): void
    {
        putenv('WHITY_TEST_SETTING=not-for-the-program');
        putenv('ANTHROPIC_MODEL=its-own');
        try {
            $run = static fn (): array => (new ProcLocalProcess())->run(
                [PHP_BINARY, '-r', '$found = count(scandir(".")); mkdir("left/behind", 0700, true); touch("left/behind/file");'
                    . ' echo json_encode([getenv("WHITY_TEST_SETTING"), getenv("ANTHROPIC_MODEL"), $found, stream_get_contents(STDIN), getcwd()]);'],
                'Hello',
                30,
            );
            $answer = $run();
            $again = $run();
        } finally {
            putenv('WHITY_TEST_SETTING');
            putenv('ANTHROPIC_MODEL');
        }

        $this->assertSame(0, $answer['exit']);
        $said = json_decode($answer['stdout'], true);
        $this->assertIsArray($said);
        $folder = array_pop($said);
        $this->assertSame([false, 'its-own', 2, 'Hello'], $said, 'only . and .. in the folder');
        $this->assertIsString($folder);
        $this->assertDirectoryDoesNotExist($folder);
        $next = json_decode($again['stdout'], true);
        $this->assertIsArray($next);
        $this->assertNotSame($folder, array_pop($next), 'a new folder each time');
    }
}
