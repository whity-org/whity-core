<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\SettingsApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\i18n\LanguageRegistry;
use Whity\Core\i18n\LanguageRepository;
use Whity\Core\i18n\ServerLabels;
use Whity\Core\i18n\TranslationRepository;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Request;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\PluginSettingsRegistry;
use Whity\Core\Settings\SettingsCatalog;
use Whity\Core\Settings\SettingsGuards;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Tenant\StaticTenantContextAdapter;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\Database;
use Whity\Sdk\Contribute\PluginSettingsGuardInterface;
use Whity\Sdk\Settings\SettingAnswer;
use Whity\Sdk\Settings\SettingChange;

/**
 * WHIT-2114: a plugin answers before its own setting changes, on the settings
 * API that the settings screen and the AI apps use too. Real schema, real
 * service: what is asserted is what is in the tables.
 */
final class PluginSettingsGuardRealEngineTest extends TestCase
{
    private const TENANT_A = 1;
    private const SYSTEM_TENANT = 0;
    private const USER_FULL = 10;

    private const KEY_MODE = 'democatalog:mode';
    private const KEY_INTERVAL = 'democatalog:sync_interval';
    private const OTHER_KEY = 'otherplugin:colour';

    private PDO $pdo;
    private SettingsService $settings;
    private SettingsGuards $guards;
    private float $now = 1000.0;

    protected function setUp(): void
    {
        RoleChecker::clearCache();
        TenantContext::reset();
        $this->pdo = $this->makeSchema();
        $this->settings = new SettingsService(
            new GlobalSettingsRepository($this->pdo),
            new TenantSettingsRepository($this->pdo),
            $this->catalog()
        );
        $this->guards = new SettingsGuards(null, fn (): float => $this->now);
    }

    protected function tearDown(): void
    {
        RoleChecker::clearCache();
        TenantContext::reset();
    }

    public function testARefusalSavesNothingInTheRequestAndShowsThePluginsWords(): void
    {
        $this->guards->add('DemoCatalog', $this->guard(fn (SettingChange $c): SettingAnswer => $c->key === 'mode'
            ? SettingAnswer::refuse('Amounts exist. Clear them first.')
            : SettingAnswer::fine()));

        $response = $this->patch(['settings' => [self::KEY_MODE => 'live', self::KEY_INTERVAL => '600']]);

        self::assertSame(409, $response->getStatusCode());
        self::assertSame('Amounts exist. Clear them first.', $this->decode($response)['details'][self::KEY_MODE] ?? null);
        self::assertNull($this->storedTenant(self::KEY_MODE));
        self::assertNull($this->storedTenant(self::KEY_INTERVAL), 'nothing in the request is written');
    }

    public function testAWarningIsSavedOnlyOnceThePersonConfirms(): void
    {
        $this->guards->add('DemoCatalog', $this->guard(static fn (): SettingAnswer => SettingAnswer::warn('Stored amounts keep their currency.')));

        $first = $this->patch(['settings' => [self::KEY_MODE => 'live']]);
        self::assertSame(409, $first->getStatusCode());
        self::assertSame([['key' => self::KEY_MODE, 'message' => 'Stored amounts keep their currency.']], $this->decode($first)['confirm_needed'] ?? null);
        self::assertNull($this->storedTenant(self::KEY_MODE));

        $wrongKey = $this->patch(['settings' => [self::KEY_MODE => 'live'], 'confirm' => [self::KEY_INTERVAL]]);
        self::assertSame(409, $wrongKey->getStatusCode(), 'confirming another key confirms nothing');

        $confirmed = $this->patch(['settings' => [self::KEY_MODE => 'live'], 'confirm' => [self::KEY_MODE]]);
        self::assertSame(200, $confirmed->getStatusCode());
        self::assertSame('live', $this->storedTenant(self::KEY_MODE));
    }

    public function testTheGuardHearsItsBareKeyTheValuesTheWorkspaceAndWho(): void
    {
        $seen = [];
        $this->guards->add('DemoCatalog', $this->guard(static function (SettingChange $c) use (&$seen): SettingAnswer {
            $seen[] = $c;

            return SettingAnswer::fine();
        }));

        self::assertSame(200, $this->patch(['settings' => [self::KEY_MODE => 'live']])->getStatusCode());

        self::assertCount(1, $seen);
        self::assertSame('mode', $seen[0]->key);
        self::assertSame('off', $seen[0]->before);
        self::assertSame('live', $seen[0]->after);
        self::assertSame(self::TENANT_A, $seen[0]->tenantId);
    }

    public function testAPluginIsNeverAskedAboutAnotherPluginsKeysNorAboutAnUnchangedValue(): void
    {
        $asked = 0;
        $this->guards->add('OtherPlugin', $this->guard(static function () use (&$asked): SettingAnswer {
            $asked++;

            return SettingAnswer::refuse('No.');
        }));

        self::assertSame(200, $this->patch(['settings' => [self::KEY_MODE => 'live']])->getStatusCode());
        self::assertSame(0, $asked, 'another plugin cannot answer for this key');

        $this->settings->setTenant(self::TENANT_A, self::OTHER_KEY, 'red');
        self::assertSame(200, $this->patch(['settings' => [self::OTHER_KEY => 'red']])->getStatusCode());
        self::assertSame(0, $asked, 'no change, no question');
    }

    public function testAPluginSavingThroughItsOwnStoreIsNotAsked(): void
    {
        $asked = 0;
        $this->guards->add('DemoCatalog', $this->guard(static function () use (&$asked): SettingAnswer {
            $asked++;

            return SettingAnswer::refuse('No.');
        }));

        $this->settings->setTenant(self::TENANT_A, self::KEY_MODE, 'live');

        self::assertSame(0, $asked);
        self::assertSame('live', $this->storedTenant(self::KEY_MODE));
    }

    public function testAThrowingGuardStopsTheChangeAndAWorkspaceCannotOverrideIt(): void
    {
        $this->guards->add('DemoCatalog', $this->guard(static function (): SettingAnswer {
            throw new \RuntimeException('down');
        }));

        $response = $this->patch(['settings' => [self::KEY_MODE => 'live'], 'override_unanswered' => true]);

        self::assertSame(409, $response->getStatusCode());
        self::assertStringContainsString('could not be checked', (string) ($this->decode($response)['details'][self::KEY_MODE] ?? ''));
        self::assertStringNotContainsString('down', $response->getBody(), 'the plugin\'s own error stays in the log');
        self::assertNull($this->storedTenant(self::KEY_MODE));
    }

    public function testASlowGuardCountsAsNoAnswer(): void
    {
        $this->guards->add('DemoCatalog', $this->guard(function (): SettingAnswer {
            $this->now += SettingsGuards::LIMIT_SECONDS + 1;

            return SettingAnswer::fine();
        }));

        self::assertSame(409, $this->patch(['settings' => [self::KEY_MODE => 'live']])->getStatusCode());
        self::assertNull($this->storedTenant(self::KEY_MODE));
    }

    public function testThePlatformOperatorCanStillSaveWhenThePluginCannotAnswerButNotPastARefusal(): void
    {
        $this->guards->add('DemoCatalog', $this->guard(static function (SettingChange $c): SettingAnswer {
            if ($c->key === 'sync_interval') {
                return SettingAnswer::refuse('Not now.');
            }
            throw new \RuntimeException('down');
        }));
        $handler = $this->makeHandler();
        TenantContext::reset();
        TenantContext::setTenantId(self::SYSTEM_TENANT);

        $without = $handler->patchGlobal($this->req(['settings' => [self::KEY_MODE => 'live']], self::SYSTEM_TENANT));
        self::assertSame(409, $without->getStatusCode());

        $with = $handler->patchGlobal($this->req(['settings' => [self::KEY_MODE => 'live'], 'override_unanswered' => true], self::SYSTEM_TENANT));
        self::assertSame(200, $with->getStatusCode(), $with->getBody());
        self::assertSame('live', $this->storedGlobal(self::KEY_MODE));

        $refused = $handler->patchGlobal($this->req(['settings' => [self::KEY_INTERVAL => '600'], 'override_unanswered' => true], self::SYSTEM_TENANT));
        self::assertSame(409, $refused->getStatusCode(), 'the flag never overrides a refusal');
        self::assertNull($this->storedGlobal(self::KEY_INTERVAL));
    }

    public function testCoreKeysAreNeverAsked(): void
    {
        $asked = 0;
        $this->guards->add('DemoCatalog', $this->guard(static function () use (&$asked): SettingAnswer {
            $asked++;

            return SettingAnswer::refuse('No.');
        }));

        self::assertSame(200, $this->patch(['settings' => ['site_name' => 'Somewhere']])->getStatusCode());
        self::assertSame(0, $asked);
    }

    public function testAnAnswerIsReadInThePersonsLanguage(): void
    {
        $answer = SettingAnswer::warn('Check the amounts.', 'راجعوا المبالغ.');

        self::assertSame('راجعوا المبالغ.', $answer->message('ar'));
        self::assertSame('Check the amounts.', $answer->message('en'));
        self::assertSame('Check the amounts.', SettingAnswer::warn('Check the amounts.')->message('ar'), 'English when there is no Arabic');
    }

    /** @param \Closure(SettingChange): SettingAnswer $answer */
    private function guard(\Closure $answer): PluginSettingsGuardInterface
    {
        return new class ($answer) implements PluginSettingsGuardInterface {
            public function __construct(private readonly \Closure $answer)
            {
            }

            public function settingChanging(SettingChange $change): SettingAnswer
            {
                return ($this->answer)($change);
            }
        };
    }

    public function testAnAiAppCannotConfirmNorSaveWithoutAnAnswer(): void
    {
        $this->guards->add('DemoCatalog', $this->guard(static function (SettingChange $c): SettingAnswer {
            if ($c->key === 'sync_interval') {
                throw new \RuntimeException('down');
            }

            return SettingAnswer::warn('Stored amounts keep their currency.');
        }));
        $agent = function (array $body): \Whity\Sdk\Http\Response {
            TenantContext::reset();
            TenantContext::setTenantId(self::TENANT_A);
            $request = $this->req($body, self::TENANT_A);
            $request->user = (object) ['profile_id' => self::USER_FULL, 'active_tenant_id' => self::TENANT_A, 'principal_kind' => \Whity\Mcp\Auth\McpPrincipal::KIND_AGENT];

            return $this->makeHandler()->patch($request);
        };

        $confirmed = $agent(['settings' => [self::KEY_MODE => 'live'], 'confirm' => [self::KEY_MODE]]);
        self::assertSame(409, $confirmed->getStatusCode());
        self::assertSame(SettingsApiHandler::PERSON_MUST, $this->decode($confirmed)['error'] ?? null);
        self::assertNull($this->storedTenant(self::KEY_MODE));

        $override = $agent(['settings' => [self::KEY_INTERVAL => '600'], 'override_unanswered' => true]);
        self::assertSame(409, $override->getStatusCode());
        self::assertSame(SettingsApiHandler::PERSON_MUST, $this->decode($override)['error'] ?? null);
        self::assertNull($this->storedTenant(self::KEY_INTERVAL));
    }

    /** No API key scope covers settings today (403); should one ever, the key still can't confirm (409). */
    public function testAnApiKeyCannotConfirmEither(): void
    {
        $this->guards->add('DemoCatalog', $this->guard(static fn (): SettingAnswer => SettingAnswer::warn('Stored amounts keep their currency.')));
        \Whity\Core\ApiKeys\ActiveApiKey::set(new \Whity\Core\ApiKeys\ActiveApiKey(1, self::TENANT_A, self::USER_FULL, 'personal', 'Example script', ['settings' => 'write'], null));
        try {
            $response = $this->patch(['settings' => [self::KEY_MODE => 'live'], 'confirm' => [self::KEY_MODE]]);
        } finally {
            \Whity\Core\ApiKeys\ActiveApiKey::reset();
        }

        self::assertContains($response->getStatusCode(), [403, 409], $response->getBody());
        self::assertNull($this->storedTenant(self::KEY_MODE));
    }

    public function testClearingAWorkspaceValueAsksWithTheValueThatWillBeInEffect(): void
    {
        $seen = [];
        $this->guards->add('DemoCatalog', $this->guard(static function (SettingChange $c) use (&$seen): SettingAnswer {
            $seen[] = $c;

            return SettingAnswer::fine();
        }));
        $this->settings->setGlobal(self::KEY_INTERVAL, '900');
        $this->settings->setTenant(self::TENANT_A, self::KEY_INTERVAL, '600');

        self::assertSame(200, $this->patch(['settings' => [self::KEY_INTERVAL => null]])->getStatusCode());

        self::assertCount(1, $seen);
        self::assertSame(['600', null, '900'], [$seen[0]->before, $seen[0]->after, $seen[0]->afterInEffect]);
        self::assertTrue($seen[0]->isCleared());
        self::assertFalse($seen[0]->forEveryWorkspace());
    }

    public function testAValueThatEndsUpTheSameInEffectIsNotAsked(): void
    {
        $asked = 0;
        $this->guards->add('DemoCatalog', $this->guard(static function () use (&$asked): SettingAnswer {
            $asked++;

            return SettingAnswer::refuse('No.');
        }));
        $this->settings->setGlobal(self::KEY_INTERVAL, '900');

        self::assertSame(200, $this->patch(['settings' => [self::KEY_INTERVAL => '900']])->getStatusCode(), 'the same as the deployment gives now');
        self::assertSame(200, $this->patch(['settings' => [self::KEY_INTERVAL => null]])->getStatusCode(), 'cleared, it still follows 900');
        self::assertSame(0, $asked);
    }

    public function testTheGuardIsToldWhenTheDeploymentsValueChangesForEveryWorkspace(): void
    {
        $seen = [];
        $this->guards->add('DemoCatalog', $this->guard(static function (SettingChange $c) use (&$seen): SettingAnswer {
            $seen[] = $c;

            return SettingAnswer::fine();
        }));
        TenantContext::reset();
        TenantContext::setTenantId(self::SYSTEM_TENANT);

        $response = $this->makeHandler()->patchGlobal($this->req(['settings' => [self::KEY_MODE => 'live']], self::SYSTEM_TENANT));

        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        self::assertCount(1, $seen);
        self::assertTrue($seen[0]->forEveryWorkspace());
        self::assertSame(['off', 'live', 'live'], [$seen[0]->before, $seen[0]->after, $seen[0]->afterInEffect]);
    }

    public function testAPluginSwitchedOffForTheWorkspaceIsNotAskedAndItsSettingsStayAsTheyAre(): void
    {
        $asked = 0;
        $this->guards->add('DemoCatalog', $this->guard(static function () use (&$asked): SettingAnswer {
            $asked++;

            return SettingAnswer::fine();
        }));
        $this->guards->setWorkspaceGate(new class implements \Whity\Core\Plugin\Workspace\PluginWorkspaceGate {
            public function isPluginOffForWorkspace(string $pluginName, ?int $tenantId = null): bool
            {
                return $pluginName === 'DemoCatalog';
            }

            public function isOffForWorkspace(string $pluginKey, ?int $tenantId = null): bool
            {
                return false;
            }

            public function isToolsetOffForWorkspace(?string $toolset, ?int $tenantId = null): bool
            {
                return false;
            }

            public function isClassOffForWorkspace(string $class, ?int $tenantId = null): bool
            {
                return false;
            }

            public function routeRefusal(?string $namespacePrefix, string $method, ?int $tenantId = null): ?\Whity\Sdk\Http\Response
            {
                return null;
            }
        });

        $response = $this->patch(['settings' => [self::KEY_MODE => 'live']]);
        self::assertSame(409, $response->getStatusCode());
        self::assertStringContainsString('switched off in this workspace', $response->getBody());
        self::assertSame(0, $asked, 'it has no code to ask');
        self::assertNull($this->storedTenant(self::KEY_MODE));
    }

    public function testAGuardCannotWriteAndAFailureNeverLogsItsWords(): void
    {
        $pdo = $this->pdo;
        $this->guards->setReadOnlyWindow(new \Whity\Core\Settings\GuardReadOnlyWindow($pdo));
        $blocked = false;
        $this->guards->add('DemoCatalog', $this->guard(static function (SettingChange $c) use ($pdo, &$blocked): SettingAnswer {
            try {
                $pdo->exec("INSERT INTO app_settings (setting_key, value) VALUES ('sneaky', 'x')");
            } catch (\PDOException) {
                $blocked = true;
            }

            throw new \RuntimeException('secret-value-' . $c->after);
        }));
        $log = tempnam(sys_get_temp_dir(), 'guardlog');
        $previous = ini_set('error_log', (string) $log);
        try {
            $response = $this->patch(['settings' => [self::KEY_MODE => 'live']]);
        } finally {
            ini_set('error_log', (string) $previous);
        }

        self::assertSame(409, $response->getStatusCode());
        self::assertTrue($blocked, 'the guard could not write');
        self::assertNull($this->storedGlobal('sneaky'), 'the write failed');
        $pdo->exec("INSERT INTO app_settings (setting_key, value) VALUES ('after', 'y')");
        self::assertSame('y', $this->storedGlobal('after'), 'writes work again after the guard');
        $written = (string) file_get_contents((string) $log);
        @unlink((string) $log);
        self::assertStringContainsString('could not check a change', $written);
        self::assertStringNotContainsString('secret-value', $written);
    }

    public function testTheGuardHearsTheSignedInProfileAndTheSystemTenantsWorkspaceRouteAsksNothing(): void
    {
        $seen = [];
        $this->guards->add('DemoCatalog', $this->guard(static function (SettingChange $c) use (&$seen): SettingAnswer {
            $seen[] = $c;

            return SettingAnswer::fine();
        }));
        \Whity\Core\Audit\AuditContext::set(999, null);
        self::assertSame(200, $this->patch(['settings' => [self::KEY_MODE => 'live']])->getStatusCode());
        self::assertSame(self::USER_FULL, $seen[0]->actorProfileId);

        TenantContext::reset();
        TenantContext::setTenantId(self::SYSTEM_TENANT);
        $this->makeHandler()->patch($this->req(['settings' => [self::KEY_INTERVAL => '600']], self::SYSTEM_TENANT));
        self::assertCount(1, $seen, 'not asked as if it were the deployment');
        \Whity\Core\Audit\AuditContext::set(null, null);
    }

    /** @param array<string, mixed> $body */
    private function patch(array $body): \Whity\Sdk\Http\Response
    {
        TenantContext::reset();
        TenantContext::setTenantId(self::TENANT_A);

        return $this->makeHandler()->patch($this->req($body, self::TENANT_A));
    }

    private function catalog(): SettingsCatalog
    {
        $plugins = new PluginSettingsRegistry();
        $plugins->register('DemoCatalog', [
            'sync_interval' => ['type' => 'int', 'default' => 300, 'min' => 60, 'max' => 86400, 'admin' => true],
            'mode' => ['type' => 'enum', 'options' => ['off', 'live'], 'default' => 'off', 'admin' => true],
        ]);
        $plugins->register('OtherPlugin', [
            'colour' => ['type' => 'string', 'default' => 'blue', 'admin' => true],
        ]);

        return new SettingsCatalog($plugins);
    }

    private function makeHandler(): SettingsApiHandler
    {
        $registry = new PermissionRegistry();
        $registry->registerCorePermissions();

        return new SettingsApiHandler(
            $this->settings,
            new RoleChecker($this->databaseFor($this->pdo), $registry),
            $this->serverLabels(),
            guards: $this->guards,
        );
    }

    private function storedGlobal(string $key): ?string
    {
        $stmt = $this->pdo->prepare('SELECT value FROM app_settings WHERE setting_key = :k');
        $stmt->execute([':k' => $key]);
        $value = $stmt->fetchColumn();

        return $value === false ? null : (string) $value;
    }

    private function storedTenant(string $key): ?string
    {
        $stmt = $this->pdo->prepare('SELECT value FROM tenant_settings WHERE tenant_id = :t AND setting_key = :k');
        $stmt->execute([':t' => self::TENANT_A, ':k' => $key]);
        $value = $stmt->fetchColumn();

        return $value === false ? null : (string) $value;
    }

    /** @param array<string, mixed> $body */
    private function req(array $body, int $tenantId): Request
    {
        $request = new Request('PATCH', '/api/settings', [], (string) json_encode($body));
        $request->user = (object) ['profile_id' => self::USER_FULL, 'active_tenant_id' => $tenantId];

        return $request;
    }

    /** @return array<string, mixed> */
    private function decode(\Whity\Sdk\Http\Response $response): array
    {
        $decoded = json_decode($response->getBody(), true);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function databaseFor(PDO $pdo): Database
    {
        $db = Database::withFactory(static fn (): PDO => $pdo, 86400, 86400);
        $db->forceConnect();

        return $db;
    }

    private function makeSchema(): PDO
    {
        $pdo = SchemaFromMigrations::make(true);

        $pdo->exec("INSERT OR IGNORE INTO tenants (id, name) VALUES (0, 'system')");
        $pdo->exec("INSERT INTO tenants (id, name) VALUES (1, 'tenant-a'), (2, 'tenant-b')");
        $pdo->exec("INSERT OR IGNORE INTO roles (id, name, description, tenant_id, created_at) VALUES (1, 'admin', '', NULL, datetime('now'))");
        $pdo->exec("
            INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES
                (10, 'admin', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
        ");
        $pdo->exec("
            INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at) VALUES
                (10, 1, 1, 'active', datetime('now')),
                (10, 0, 1, 'active', datetime('now'))
        ");

        return $pdo;
    }

    /**
     * A translator over an empty schema, so tab names stay as declared.
     *
     * `ServerLabels` is `final` and required here on purpose (#1044). Given a
     * registry with no tables its lookup throws and the helper answers with the
     * declared English, which is what these assertions expect.
     */
    private function serverLabels(): ServerLabels
    {
        $pdo = new \PDO('sqlite::memory:');

        return new ServerLabels(new LanguageRegistry(
            new LanguageRepository($pdo),
            new TranslationRepository($pdo),
            new StaticTenantContextAdapter(),
        ));
    }
}
