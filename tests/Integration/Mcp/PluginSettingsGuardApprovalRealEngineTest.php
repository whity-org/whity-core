<?php

declare(strict_types=1);

namespace Tests\Integration\Mcp;

use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\AgentProposalsApiHandler;
use Whity\Api\SettingsApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Auth\TokenValidator;
use Whity\Core\Agent\AgentProposalRepository;
use Whity\Core\i18n\LanguageRegistry;
use Whity\Core\i18n\LanguageRepository;
use Whity\Core\i18n\ServerLabels;
use Whity\Core\i18n\TranslationRepository;
use Whity\Core\Request;
use Whity\Core\Router;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\PluginSettingsRegistry;
use Whity\Core\Settings\SettingsCatalog;
use Whity\Core\Settings\SettingsGuards;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Tenant\StaticTenantContextAdapter;
use Whity\Core\Tenant\TenantContext;
use Whity\Mcp\Auth\AgentScopeGrant;
use Whity\Mcp\Auth\McpPrincipal;
use Whity\Mcp\Tools\ToolDeriver;
use Whity\Mcp\Tools\ToolsCallHandler;
use Whity\Sdk\Contribute\PluginSettingsGuardInterface;
use Whity\Sdk\Settings\SettingAnswer;
use Whity\Sdk\Settings\SettingChange;

/**
 * WHIT-2114 through the Approvals page: an AI app asks to change a plugin's
 * setting and sends `confirm` itself; a person approves. Core runs the saved
 * request as the AI app (an agent principal), so the AI's own `confirm` never
 * counts, even after the approval: the run ends with the sentence that a
 * person must make the change on the settings page, and nothing is saved.
 */
final class PluginSettingsGuardApprovalRealEngineTest extends TestCase
{
    private const TENANT = 1;
    private const RANA = 10;
    private const KEY = 'democatalog:mode';

    private \PDO $pdo;
    private ToolsCallHandler $toolsCall;
    private AgentProposalsApiHandler $inbox;
    private AgentProposalRepository $proposals;

    protected function setUp(): void
    {
        ToolDeriver::clearCache();
        RoleChecker::clearCache();
        TenantContext::reset();
        TenantContext::setTenantId(self::TENANT);

        $this->pdo = SchemaFromMigrations::make();
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery')");
        $this->pdo->prepare("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                             VALUES (?, 'Rana', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)")->execute([self::RANA]);
        SchemaFromMigrations::syncSequences($this->pdo);

        $plugins = new PluginSettingsRegistry();
        $plugins->register('DemoCatalog', [
            'mode' => ['type' => 'enum', 'options' => ['off', 'live'], 'default' => 'off', 'admin' => true],
        ]);
        $settings = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo), new SettingsCatalog($plugins));
        $guards = new SettingsGuards();
        $guards->add('DemoCatalog', new class implements PluginSettingsGuardInterface {
            public function settingChanging(SettingChange $change): SettingAnswer
            {
                return SettingAnswer::warn('Stored amounts keep their currency.');
            }
        });

        $roles = $this->createStub(RoleChecker::class);
        $roles->method('hasPermissionForProfile')->willReturn(true);
        $labelsPdo = new \PDO('sqlite::memory:');
        $handler = new SettingsApiHandler(
            $settings,
            $roles,
            new ServerLabels(new LanguageRegistry(new LanguageRepository($labelsPdo), new TranslationRepository($labelsPdo), new StaticTenantContextAdapter())),
            guards: $guards,
        );

        $router = new Router('');
        $router->registerUnversioned('PATCH', '/api/settings', static fn (Request $request): \Whity\Sdk\Http\Response => $handler->patch($request), null, null, 'settings:write');
        $deriver = new ToolDeriver([[
            'method' => 'PATCH', 'path' => '/api/settings', 'requiredPermission' => 'settings:write',
            'schema' => ['summary' => 'Change workspace settings', 'tags' => ['settings'], 'request' => ['type' => 'object', 'properties' => [
                'settings' => ['type' => 'object'],
                'confirm' => ['type' => 'array', 'items' => ['type' => 'string']],
                'override_unanswered' => ['type' => 'boolean'],
            ], 'required' => ['settings']]],
        ]], [], $router, static fn (string $m): null => null);

        $tokens = $this->createStub(TokenValidator::class);
        $tokens->method('validateBearerForMcp')->willReturn(
            new McpPrincipal(self::RANA, self::RANA, self::TENANT, AgentScopeGrant::AGENT_KIND, ['tools:call'], 'jti-settings-assistant'),
        );
        $this->proposals = new AgentProposalRepository($this->pdo);
        $this->toolsCall = new ToolsCallHandler($deriver, $router, $roles, $tokens, proposals: $this->proposals);
        $this->inbox = new AgentProposalsApiHandler($this->proposals, $this->toolsCall);
    }

    protected function tearDown(): void
    {
        ToolDeriver::clearCache();
        RoleChecker::clearCache();
        TenantContext::reset();
    }

    public function testAnApprovedAiRequestCannotConfirmAWarningAndEndsWithTheSettingsPageSentence(): void
    {
        $asked = ($this->toolsCall)(['name' => 'patch_api_settings', 'arguments' => [
            'settings' => [self::KEY => 'live'],
            'confirm' => [self::KEY],
            'override_unanswered' => true,
        ]], 'bearer');
        $proposal = json_decode($asked['content'][0]['text'], true)['proposal'] ?? null;
        self::assertIsArray($proposal, 'the AI app\'s write waits for a person');
        $id = (int) $proposal['id'];

        $request = new Request('POST', '/api/me/agent-proposals', ['Content-Type' => 'application/json'], '');
        $request->user = (object) ['profile_id' => self::RANA];
        $approved = $this->inbox->approve($request, ['id' => (string) $id]);

        self::assertSame(200, $approved->getStatusCode(), $approved->getBody());
        $result = $this->proposals->find($id, self::TENANT)['result'] ?? null;
        $text = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        self::assertStringContainsString('A person must make this change on the settings page', $text, 'the run ends with the sentence, not stuck');
        self::assertStringContainsString('Stored amounts keep their currency.', $text, 'the approver reads the plugin\'s words');
        $stored = $this->pdo->query("SELECT COUNT(*) FROM tenant_settings WHERE setting_key = '" . self::KEY . "'");
        self::assertNotFalse($stored);
        self::assertSame(0, (int) $stored->fetchColumn(), 'nothing was saved: the AI\'s own confirm does not count');
    }
}
