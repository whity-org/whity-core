<?php

declare(strict_types=1);

namespace Tests\Core\Ai;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Ai\AiKeys;
use Whity\Core\Ai\AiUsageLedger;
use Whity\Core\Ai\AnthropicProvider;
use Whity\Core\Ai\GeminiProvider;
use Whity\Core\Ai\HostModels;
use Whity\Core\Ai\LocalProcess;
use Whity\Core\Ai\LocalRunnerProvider;
use Whity\Core\Ai\ProviderCall;
use Whity\Core\Security\EncryptedSecretStore;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Sdk\Ai\ModelMessage;
use Whity\Sdk\Ai\ModelRefused;
use Whity\Sdk\Ai\ModelReply;
use Whity\Sdk\Ai\ModelRequest;
use Whity\Sdk\Ai\Models;
use Whity\Sdk\Ai\ModelTool;

/**
 * The host's {@see Models} (WHIT-1631): which provider and key answer, the
 * tier's model, usage counted for the workspace, and tool calls handed back,
 * never run. Scripted HTTP only.
 */
final class HostModelsRealEngineTest extends TestCase
{
    private PDO $pdo;
    private FakeAiHttp $http;
    private AiKeys $keys;
    private TenantSettingsRepository $settings;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make();
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (0, 'system', 'system') ON CONFLICT DO NOTHING");
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery') ON CONFLICT DO NOTHING");
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (2, 'Example Florist', 'example-florist') ON CONFLICT DO NOTHING");
        $this->http = new FakeAiHttp();
        $this->settings = new TenantSettingsRepository($this->pdo);
        $this->keys = new AiKeys(
            new GlobalSettingsRepository($this->pdo),
            $this->settings,
            new EncryptedSecretStore(['t1' => str_repeat('test-key-ring-', 4)], 't1'),
            null,
            [],
        );
    }

    public function testAsksTheTiersModelWithTheWorkspacesKeyAndCountsTheTokens(): void
    {
        $this->keys->set(1, 'anthropic', 'sk-ant-test-workspace-000000000005678');
        $this->http->answer(200, ['content' => [['type' => 'text', 'text' => 'Hello']], 'stop_reason' => 'end_turn', 'model' => 'claude-haiku-5-5', 'usage' => ['input_tokens' => 7, 'output_tokens' => 3]]);

        $reply = $this->models(1)->ask(new ModelRequest([ModelMessage::user('Hi')], model: Models::FAST, purpose: 'whity_app.briefing', agentId: 4));

        $this->assertSame('Hello', $reply->text);
        $this->assertSame('claude-haiku-5-5', $this->http->last()['body']['model']);
        $query = $this->pdo->query('SELECT tenant_id, provider, model, key_source, purpose, agent_id, input_tokens, output_tokens FROM ai_usage');
        $this->assertNotFalse($query);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        $this->assertEquals(['tenant_id' => 1, 'provider' => 'anthropic', 'model' => 'claude-haiku-5-5', 'key_source' => 'workspace', 'purpose' => 'whity_app.briefing', 'agent_id' => 4, 'input_tokens' => 7, 'output_tokens' => 3], $row);
        $this->assertSame([], (new AiUsageLedger($this->pdo))->totals(2, '2000-01-01 00:00:00'), 'Another workspace sees none of it.');
    }

    public function testFollowsTheWorkspacesChoiceOfProvider(): void
    {
        $this->keys->set(1, 'anthropic', 'sk-ant-test-workspace-000000000005678');
        $this->keys->set(1, 'google', 'AIzaTEST-not-a-real-key-000000000000');
        $this->settings->set(1, HostModels::DEFAULT_PROVIDER_SETTING, 'google');
        $this->http->answer(200, ['candidates' => [['content' => ['parts' => [['text' => 'Hi']]], 'finishReason' => 'STOP']]]);

        $models = $this->models(1);
        $models->ask(new ModelRequest([ModelMessage::user('Hi')], model: Models::BEST));

        $this->assertStringContainsString('/models/gemini-4-carbon:generateContent', $this->http->last()['url']);
        $this->assertSame(['google', 'anthropic'], array_column($models->available(), 'provider'));
    }

    public function testWithNoKeyItSaysWhereToAddOne(): void
    {
        try {
            $this->models(2)->ask(new ModelRequest([ModelMessage::user('Hi')]));
            $this->fail('No key refuses.');
        } catch (ModelRefused $e) {
            $this->assertSame(ModelRefused::NO_KEY, $e->reason);
            $this->assertSame([], $this->http->requests);
        }
    }

    public function testToolCallsAreHandedBackNotRun(): void
    {
        $this->keys->set(1, 'anthropic', 'sk-ant-test-workspace-000000000005678');
        $this->http->answer(200, ['content' => [['type' => 'tool_use', 'id' => 't1', 'name' => 'cancel_booking', 'input' => ['id' => 9]]], 'stop_reason' => 'tool_use', 'usage' => []]);

        $reply = $this->models(1)->ask(new ModelRequest([ModelMessage::user('Cancel it')], tools: [new ModelTool('cancel_booking', 'Cancel a booking')]));

        $this->assertSame(ModelReply::TOOL_CALLS, $reply->stopReason);
        $this->assertSame('cancel_booking', $reply->toolCalls[0]->name);
        $this->assertCount(1, $this->http->requests, 'Nothing called back with a result: the caller decides, through a person.');
    }

    public function testTheLocalRunnerServesOnlyWhereTheOperatorsKeysWould(): void
    {
        $process = new class implements LocalProcess {
            public function run(array $command, string $stdin, int $timeoutSeconds): array
            {
                return ['exit' => 0, 'stdout' => 'from the server'];
            }
        };
        $local = new LocalRunnerProvider($process, 'claude -p');

        $this->assertSame('from the server', $this->models(0, $local)->ask(new ModelRequest([ModelMessage::user('Hi')]))->text);
        $notShared = $this->models(1, $local)->available();
        $this->assertSame([], $notShared);

        $this->keys->setSharing(true);
        $this->assertSame('local', $this->models(1, $local)->available()[0]['source']);
        $query = $this->pdo->query('SELECT key_source FROM ai_usage');
        $this->assertNotFalse($query);
        $this->assertSame('local', $query->fetchColumn());
    }

    private function models(int $tenantId, ?LocalRunnerProvider $local = null): HostModels
    {
        $call = new ProviderCall($this->http, 30, 0);
        $providers = [new AnthropicProvider($call), new GeminiProvider($call)];
        if ($local !== null) {
            $providers[] = $local;
        }

        return new HostModels($providers, $this->keys, new AiUsageLedger($this->pdo), $this->settings, static fn (): int => $tenantId, static fn (): ?int => null);
    }
}
