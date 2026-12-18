<?php

declare(strict_types=1);

namespace Tests\Core\Ai;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Ai\AiKeys;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Security\EncryptedSecretStore;
use Whity\Core\Security\SecretLocations;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\TenantSettingsRepository;

/**
 * The providers' keys (WHIT-1631): encrypted, write-only, audited without the
 * value, and resolved workspace first, then the operator's when shared, then
 * the environment. The keys below are not keys.
 */
final class AiKeysRealEngineTest extends TestCase
{
    private const OPERATOR_KEY = 'sk-ant-test-operator-0000000000001234';
    private const WORKSPACE_KEY = 'sk-ant-test-workspace-000000000005678';

    private PDO $pdo;
    /** @var list<array{action: string, options: array<string, mixed>}> */
    private array $audited = [];

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make();
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (0, 'system', 'system') ON CONFLICT DO NOTHING");
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery') ON CONFLICT DO NOTHING");
    }

    public function testAKeyIsStoredEncryptedAndOnlyItsLastFourCanBeRead(): void
    {
        $keys = $this->keys();
        $keys->set(null, 'anthropic', self::OPERATOR_KEY);

        $query = $this->pdo->query("SELECT value FROM app_settings WHERE setting_key = 'ai.anthropic.key_encrypted'");
        $this->assertNotFalse($query);
        $stored = (string) $query->fetchColumn();
        $this->assertNotSame('', $stored);
        $this->assertStringNotContainsString(self::OPERATOR_KEY, $stored);
        $this->assertSame(['has_key' => true, 'last4' => '1234', 'source' => 'instance'], $keys->status(null, 'anthropic'));
    }

    public function testSettingReplacingAndRemovingAreAuditedWithoutTheValue(): void
    {
        $keys = $this->keys();
        $keys->set(1, 'google', 'AIzaTEST-not-a-real-key-000000000000');
        $keys->set(1, 'google', 'AIzaTEST-not-a-real-key-111111111111');
        $this->assertTrue($keys->remove(1, 'google'));
        $this->assertFalse($keys->remove(1, 'google'));

        $this->assertSame(['ai.key.set', 'ai.key.rotated', 'ai.key.removed'], array_column($this->audited, 'action'));
        $this->assertSame(['provider' => 'google', 'scope' => 'workspace'], $this->audited[0]['options']['metadata']);
        $this->assertStringNotContainsString('AIza', (string) json_encode($this->audited));
        $this->assertSame(['has_key' => false, 'last4' => null, 'source' => null], $keys->status(1, 'google'));
    }

    public function testAWorkspaceUsesItsOwnKeyThenTheOperatorsOnlyWhenShared(): void
    {
        $keys = $this->keys(['ANTHROPIC_API_KEY' => 'sk-ant-test-environment-00000000009999']);
        $keys->set(null, 'anthropic', self::OPERATOR_KEY);

        $this->assertNull($keys->resolve(1, 'anthropic'), 'Not shared: the operator\'s key is the operator\'s money.');
        $this->assertSame('instance', $keys->resolve(0, 'anthropic')['source'] ?? null, 'The system workspace always may.');

        $keys->setSharing(true);
        $this->assertSame(['key' => self::OPERATOR_KEY, 'source' => 'instance'], $keys->resolve(1, 'anthropic'));

        $keys->set(1, 'anthropic', self::WORKSPACE_KEY);
        $ownKey = $keys->resolve(1, 'anthropic');
        $this->assertSame(['key' => self::WORKSPACE_KEY, 'source' => 'workspace'], $ownKey);

        $keys->remove(null, 'anthropic');
        $keys->remove(1, 'anthropic');
        $fromEnvironment = $keys->resolve(1, 'anthropic');
        $this->assertNotNull($fromEnvironment);
        $this->assertSame('environment', $fromEnvironment['source']);
        $this->assertSame(['has_key' => true, 'last4' => '9999', 'source' => 'environment'], $keys->status(null, 'anthropic'));
    }

    public function testGeminiReadsEitherEnvironmentNameAndSharingCanComeFromTheEnvironment(): void
    {
        $keys = $this->keys(['GOOGLE_API_KEY' => 'AIzaTEST-env-not-a-real-key-0000000', 'WHITY_AI_SHARE_INSTANCE_KEYS' => 'true']);

        $this->assertTrue($keys->sharesInstanceKeys());
        $this->assertSame('environment', $keys->resolve(1, 'google')['source'] ?? null);
    }

    public function testRefusesSomethingThatIsNotAKey(): void
    {
        $this->assertNotNull(AiKeys::invalid('anthropic', 'short'));
        $this->assertNotNull(AiKeys::invalid('anthropic', 'sk-ant-has a space in it 000000'));
        $this->assertNotNull(AiKeys::invalid('openai', self::OPERATOR_KEY));
        $this->assertNull(AiKeys::invalid('anthropic', self::OPERATOR_KEY));
    }

    public function testEveryStoredKeyIsOnTheRotationList(): void
    {
        $labels = array_map(static fn ($ref): string => $ref->key, SecretLocations::all());

        $this->assertContains('ai.anthropic.key_encrypted', $labels);
        $this->assertContains('ai.google.key_encrypted', $labels);
        $this->assertContains('ai.%.key_encrypted', $labels);
    }

    /** @param array<string, string> $env */
    private function keys(array $env = []): AiKeys
    {
        $audit = new class ($this->audited) implements AuditLoggerInterface {
            /** @param list<array{action: string, options: array<string, mixed>}> $log */
            public function __construct(private array &$log) // @phpstan-ignore property.onlyWritten (read through the reference)
            {
            }

            public function record(string $action, array $options = []): void
            {
                $this->log[] = ['action' => $action, 'options' => $options];
            }
        };

        return new AiKeys(
            new GlobalSettingsRepository($this->pdo),
            new TenantSettingsRepository($this->pdo),
            new EncryptedSecretStore(['t1' => str_repeat('test-key-ring-', 4)], 't1'),
            $audit,
            $env,
        );
    }
}
