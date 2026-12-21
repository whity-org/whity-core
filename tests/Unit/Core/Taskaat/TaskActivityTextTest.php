<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Taskaat;

use PHPUnit\Framework\TestCase;
use Whity\Core\Taskaat\TaskActivityText;

/**
 * Taskaat's get_task_activity answers in text (WHIT-1695). The samples are built exactly as
 * Taskaat's MCP server writes them: a `# Agent sessions — <title>` heading, a blank line and a
 * `▸ Session[ by <actor>] · <state> · opened <timestamp>` line per session, newest first, and
 * `  [<type>] <body>` per entry, oldest first.
 */
final class TaskActivityTextTest extends TestCase
{
    public function testSessionsAndEntriesAreReadNewestFirst(): void
    {
        $parsed = TaskActivityText::parse(
            "# Agent sessions — Count the shelves\n"
            . "\n▸ Session by Amro Saleh · awaiting_input · opened 2026-12-20T09:15:02.123456+00:00\n"
            . "  [progress] Counted twice.\n"
            . "  [question] Which shelf first?\n"
            . "\n▸ Session · stale · opened 2026-12-18T16:40:00+00:00\n"
            . "  [action] Opened the stock sheet.",
        );

        self::assertNotNull($parsed);
        self::assertSame([
            'actor' => 'Amro Saleh',
            'state' => 'awaiting_input',
            'opened_at' => '2026-12-20T09:15:02.123456+00:00',
            'activity' => [['type' => 'progress', 'body' => 'Counted twice.'], ['type' => 'question', 'body' => 'Which shelf first?']],
        ], $parsed['sessions'][0]);
        self::assertNull($parsed['sessions'][1]['actor']);
        self::assertSame(
            [['question', 'Which shelf first?', 'Amro Saleh'], ['progress', 'Counted twice.', 'Amro Saleh'], ['action', 'Opened the stock sheet.', null]],
            array_map(static fn (array $a): array => [$a['type'], $a['body'], $a['actor']], $parsed['activity']),
        );
        self::assertArrayHasKey('created_at', $parsed['activity'][0]);
        self::assertSame('2026-12-18T16:40:00+00:00', $parsed['activity'][2]['session_opened_at']);
        self::assertSame('stale', $parsed['activity'][2]['session_state']);
    }

    public function testAnEntryOverSeveralLinesKeepsItsLinesAndCrlfIsRead(): void
    {
        $parsed = TaskActivityText::parse(
            "# Agent sessions — Count the shelves\r\n\r\n▸ Session by Awss Haddad · active · opened 2026-12-20T09:15:02+00:00\r\n"
            . "  [result] Shelves A to C done.\r\nShelf D still to count.\r\n\r\nAsk Emad about E.\r\n  [progress]   \r\n",
        );

        self::assertNotNull($parsed);
        self::assertSame(
            ["Shelves A to C done.\nShelf D still to count.\n\nAsk Emad about E."],
            array_column($parsed['activity'], 'body'),
        );
    }

    public function testAnActorWithTheSeparatorInItsNameIsKeptWhole(): void
    {
        $parsed = TaskActivityText::parse("# Agent sessions — T\n\n▸ Session by Stock · assistant · complete · opened 2026-12-20T09:15:02+00:00\n  [result] Done.");

        self::assertNotNull($parsed);
        self::assertSame('Stock · assistant', $parsed['activity'][0]['actor']);
        self::assertSame('complete', $parsed['activity'][0]['session_state']);
    }

    public function testNothingLoggedIsAnEmptyThread(): void
    {
        self::assertSame(['sessions' => [], 'activity' => []], TaskActivityText::parse('No agent sessions on "Count the shelves" yet.'));
    }

    public function testOtherTextIsNotAnActivityAnswer(): void
    {
        self::assertNull(TaskActivityText::parse('Task not found.'));
        self::assertNull(TaskActivityText::parse(''));
        self::assertNull(TaskActivityText::parse('{"sessions":[]}'));
        self::assertTrue(TaskActivityText::isMissingTask("Task not found.\n"));
        self::assertFalse(TaskActivityText::isMissingTask('Logged progress on "Task not found". Session state: active.'));
    }
}
