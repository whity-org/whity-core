<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Plugin;

use PHPUnit\Framework\TestCase;
use Whity\Core\Plugin\HostLiveUpdates;
use Whity\Core\Realtime\PluginLiveTopics;
use Whity\Core\Realtime\RealtimeHub;

/**
 * #2862: a plugin's nudge goes to its own topic in the workspace the call runs
 * in, carries only {plugin, topic, scope}, and is a courtesy: no workspace, no
 * hub or a refused topic sends nothing, while a topic the plugin never
 * declared is a mistake it hears about.
 */
final class HostLiveUpdatesTest extends TestCase
{
    /** @var list<array{topics: list<string>, data: array<string, mixed>}> */
    private array $sent = [];

    public function testANudgeGoesToThePluginsTopicInThisWorkspaceOnly(): void
    {
        $this->live(7)->changed('results', 42);

        self::assertCount(1, $this->sent);
        self::assertSame(['https://realtime.whity.invalid/workspaces/7/plugins/exam_board/topics/results'], $this->sent[0]['topics']);
        self::assertSame(['plugin' => 'exam_board', 'topic' => 'results', 'scope' => '42'], $this->sent[0]['data']);
    }

    public function testWithoutAScopeTheNudgeSaysOnlyWhichTopic(): void
    {
        $this->live(7)->changed('results');

        self::assertSame(['plugin' => 'exam_board', 'topic' => 'results'], $this->sent[0]['data']);
    }

    public function testNothingIsSentOutsideAWorkspace(): void
    {
        $this->live(null)->changed('results');
        $this->live(0)->changed('results');

        self::assertSame([], $this->sent);
    }

    public function testNothingIsSentWithoutAHubOrForATopicTheHostLeftOut(): void
    {
        $topics = $this->topics();
        (new HostLiveUpdates('exam_board', ['results' => 'exams:read'], static fn (): ?RealtimeHub => null, static fn (): PluginLiveTopics => $topics, static fn (): int => 7))->changed('results');
        $this->live(7, declared: ['results' => 'exams:read', 'refused' => 'billing:read'])->changed('refused');

        self::assertSame([], $this->sent);
    }

    public function testATopicThePluginDidNotDeclareIsAMistake(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->live(7)->changed('somebody_elses');
    }

    public function testAScopeIsAnIdNeverWords(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->live(7)->changed('results', 'The exam of Amro Saleh failed');
    }

    /** @param array<string, string> $declared */
    private function live(?int $workspace, array $declared = ['results' => 'exams:read']): HostLiveUpdates
    {
        $hub = new RealtimeHub('a_test_secret_of_at_least_32_characters', function (array $topics, string $data): void {
            $this->sent[] = ['topics' => $topics, 'data' => (array) json_decode($data, true)];
        });
        $topics = $this->topics();

        return new HostLiveUpdates('exam_board', $declared, static fn (): RealtimeHub => $hub, static fn (): PluginLiveTopics => $topics, static fn (): ?int => $workspace);
    }

    private function topics(): PluginLiveTopics
    {
        $topics = new PluginLiveTopics();
        $topics->registerPlugin('exam_board', ['results' => 'exams:read', 'refused' => 'billing_plus:read'], ['exams:read'], static fn (): bool => false, static fn (): bool => true);

        return $topics;
    }
}
