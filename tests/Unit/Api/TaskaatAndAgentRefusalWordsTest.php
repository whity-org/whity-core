<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Whity\Core\Agent\AgentDefinition;
use Whity\Core\Taskaat\TaskaatException;

/** #3480: what Taskaat and the agent checks refuse has a code, and the screens have words for it. */
final class TaskaatAndAgentRefusalWordsTest extends TestCase
{
    public function testTheScreensHaveWordsForEveryTaskaatCode(): void
    {
        $words = self::read('/web/components/tasks/use-tasks-refusal.ts');
        foreach ((new \ReflectionClass(TaskaatException::class))->getConstants() as $code) {
            self::assertStringContainsString("        {$code}: t('refused.", $words, $code);
        }
    }

    public function testTheScreensHaveWordsForEveryAgentCode(): void
    {
        $words = self::read('/web/components/agents/use-agent-refusal.ts');
        $codes = [];
        foreach (['/src/Api/AgentsApiHandler.php', '/src/Api/MyAgentsApiHandler.php', '/src/Core/Agent/AgentDefinition.php'] as $file) {
            preg_match_all("/'code' => '(agent_[a-z_]+)'/", self::read($file), $found);
            array_push($codes, ...$found[1]);
        }
        self::assertGreaterThan(6, count(array_unique($codes)));
        foreach (array_unique($codes) as $code) {
            self::assertStringContainsString("      {$code}: t('agentRefused.", $words, $code);
        }
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, int|string> $why
     */
    #[DataProvider('definitions')]
    public function testTheFirstThingWrongInAnAgentHasACode(array $input, array $why): void
    {
        self::assertSame($why, AgentDefinition::validate($input)[2]);
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, int|string>}> */
    public static function definitions(): iterable
    {
        yield 'nothing wrong' => [['name' => 'Planner'], []];
        yield 'no name' => [['name' => ' '], ['code' => 'agent_no_name']];
        yield 'too long' => [
            ['name' => 'Planner', 'instructions_ar' => str_repeat('ا', AgentDefinition::INSTRUCTIONS_MAX + 1)],
            ['code' => 'agent_too_long', 'field' => 'instructions_ar', 'max' => AgentDefinition::INSTRUCTIONS_MAX],
        ];
        yield 'anything else' => [['name' => 'Planner', 'tone' => 'loud'], ['code' => 'agent_invalid']];
    }

    private static function read(string $file): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . $file);
    }
}
