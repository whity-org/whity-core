<?php

declare(strict_types=1);

namespace Tests\Api;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\RecipientProfiles;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\DisplayPreferencesApiHandler;
use Whity\Auth\TokenValidator;
use Whity\Core\Dashboard\ListOrders;
use Whity\Core\EasyMode\EasyModeStart;
use Whity\Core\EasyMode\HostEasyMode;
use Whity\Core\Request;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Tenant\TenantContext;
use Whity\Mcp\McpExposure;
use Whity\OpenAPI\CoreApiSchemas;

/**
 * Real-engine tests for {@see DisplayPreferencesApiHandler}: defaults, changes
 * stored per person, validation with no write, and the 401 fail-closed.
 */
final class DisplayPreferencesApiHandlerRealEngineTest extends TestCase
{
    private const CALLER = 101;
    private const OTHER = 202;
    private const ROLE = 9001;

    /** What every workspace starts with: full, and nobody asked. */
    private const UNASKED = ['askAppMode' => true, 'appModeStart' => 'full', 'appModeAsked' => false, 'appModeOwn' => false, 'inboxOrder' => null, 'responsesOrder' => null];

    private PDO $pdo;
    private SettingsService $settings;

    /** @var array<int, list<array{plugin: string, startsEasy: list<string>, own: bool}>> what plugins say, by workspace */
    private array $plugins = [];

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        RecipientProfiles::seed($this->pdo);
        $this->settings = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
    }

    /** @param array<string, mixed>|null $claims */
    private function handler(?array $claims): DisplayPreferencesApiHandler
    {
        $tv = $this->createMock(TokenValidator::class);
        $tv->method('validateAccessToken')->willReturn($claims);

        return new DisplayPreferencesApiHandler($tv, $this->pdo, $this->easyModeStart(), new ListOrders($this->pdo, $this->settings));
    }

    private function easyModeStart(): EasyModeStart
    {
        return new EasyModeStart($this->pdo, $this->settings, fn (int $tenantId): array => $this->plugins[$tenantId] ?? []);
    }

    private function authed(): DisplayPreferencesApiHandler
    {
        return $this->handler(['profile_id' => self::CALLER, 'active_tenant_id' => 1]);
    }

    private function put(string $json): Request
    {
        return new Request('PUT', '/api/me/display-preferences', [], $json);
    }

    /** @return array<string, mixed> */
    private function data(\Whity\Core\Response $response): array
    {
        $body = json_decode($response->getBody(), true);
        self::assertIsArray($body);
        self::assertIsArray($body['data']);

        return $body['data'];
    }

    public function testDefaultsAreStandardWithTechnicalDetailsOff(): void
    {
        $response = $this->authed()->get(new Request('GET', '/api/me/display-preferences'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['textSize' => 'standard', 'showTechnicalDetails' => false, 'animations' => 'full', 'contrast' => 'standard', 'appMode' => null] + self::UNASKED, $this->data($response));
    }

    public function testAChangeIsStoredAndReachesOnlyThatPerson(): void
    {
        $response = $this->authed()->update($this->put('{"textSize":"larger","showTechnicalDetails":true}'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['textSize' => 'larger', 'showTechnicalDetails' => true, 'animations' => 'full', 'contrast' => 'standard', 'appMode' => null] + self::UNASKED, $this->data($response));

        $other = $this->handler(['profile_id' => self::OTHER, 'active_tenant_id' => 1])
            ->get(new Request('GET', '/api/me/display-preferences'));
        self::assertSame(['textSize' => 'standard', 'showTechnicalDetails' => false, 'animations' => 'full', 'contrast' => 'standard', 'appMode' => null] + self::UNASKED, $this->data($other));
    }

    /** WHIT-2151: the order of their lists is the person's, in the workspace they chose it in. */
    public function testTheOrderOfAListIsKeptForThisPersonInThisWorkspace(): void
    {
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery')");
        $data = $this->data($this->authed()->update($this->put('{"inboxOrder":"oldest"}')));
        self::assertSame(['oldest', null], [$data['inboxOrder'], $data['responsesOrder']]);
        $data = $this->data($this->authed()->update($this->put('{"inboxOrder":"newest","responsesOrder":"oldest"}')));
        self::assertSame(['newest', 'oldest'], [$data['inboxOrder'], $data['responsesOrder']]);

        self::assertSame(422, $this->authed()->update($this->put('{"textSize":"larger","inboxOrder":"sideways"}'))->getStatusCode());
        self::assertSame('standard', $this->data($this->authed()->get(new Request('GET', '/api/me/display-preferences')))['textSize'], 'refused whole');
        $other = $this->handler(['profile_id' => self::OTHER, 'active_tenant_id' => 1])->get(new Request('GET', '/api/me/display-preferences'));
        self::assertNull($this->data($other)['inboxOrder']);
    }

    public function testChangingOneLeavesTheOther(): void
    {
        $this->authed()->update($this->put('{"textSize":"larger"}'));
        $response = $this->authed()->update($this->put('{"showTechnicalDetails":true}'));

        self::assertSame(['textSize' => 'larger', 'showTechnicalDetails' => true, 'animations' => 'full', 'contrast' => 'standard', 'appMode' => null] + self::UNASKED, $this->data($response));
    }

    public function testAnimationsAreStoredAndLeaveTheRest(): void
    {
        $this->authed()->update($this->put('{"textSize":"larger"}'));
        $response = $this->authed()->update($this->put('{"animations":"calm"}'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['textSize' => 'larger', 'showTechnicalDetails' => false, 'animations' => 'calm', 'contrast' => 'standard', 'appMode' => null] + self::UNASKED, $this->data($response));

        $off = $this->authed()->update($this->put('{"animations":"off"}'));
        self::assertSame('off', $this->data($off)['animations']);

        // WHIT-1225: Higher contrast is each person's own, beside the rest.
        $high = $this->authed()->update($this->put('{"contrast":"high"}'));
        self::assertSame(200, $high->getStatusCode());
        self::assertSame('high', $this->data($high)['contrast']);
        self::assertSame('larger', $this->data($high)['textSize']);
        self::assertSame(422, $this->authed()->update($this->put('{"contrast":"max"}'))->getStatusCode());
    }

    public function testTheAppModeIsUnchosenUntilThePersonChoosesAndIsTheirsAlone(): void
    {
        $easy = $this->authed()->update($this->put('{"appMode":"easy"}'));
        self::assertSame(200, $easy->getStatusCode());
        self::assertSame(['textSize' => 'standard', 'showTechnicalDetails' => false, 'animations' => 'full', 'contrast' => 'standard', 'appMode' => 'easy'] + self::UNASKED, $this->data($easy));

        $other = $this->handler(['profile_id' => self::OTHER, 'active_tenant_id' => 1])
            ->get(new Request('GET', '/api/me/display-preferences'));
        self::assertNull($this->data($other)['appMode']);

        // The same person in another workspace keeps it.
        $elsewhere = $this->handler(['profile_id' => self::CALLER, 'active_tenant_id' => 2])
            ->get(new Request('GET', '/api/me/display-preferences'));
        self::assertSame('easy', $this->data($elsewhere)['appMode']);

        // Leaving is an answer of its own, not "hasn't chosen".
        self::assertSame('full', $this->data($this->authed()->update($this->put('{"appMode":"full"}')))['appMode']);
    }

    public function testAWorkspaceDecidesWhatItsOwnPeopleStartWithAndWhetherTheyAreAsked(): void
    {
        $this->memberships();
        self::assertSame(['full', false], $this->start(1));

        $this->settings->setTenant(1, SettingsRegistry::EASY_MODE_START, 'easy');
        self::assertSame(['easy', false], $this->start(1));
        self::assertSame(['full', false], $this->start(2), 'each workspace says so for itself');

        // For some roles: only those who hold one of them there.
        $this->settings->setTenant(1, SettingsRegistry::EASY_MODE_START, 'roles:' . self::ROLE . ',999');
        self::assertSame(['easy', false], $this->start(1));
        $this->settings->setTenant(1, SettingsRegistry::EASY_MODE_START, 'roles:999');
        self::assertSame(['full', false], $this->start(1));

        // The answer holds everywhere, so one workspace that asks is enough.
        $this->settings->setTenant(2, SettingsRegistry::EASY_MODE_ASK, 'true');
        self::assertSame(['full', true], $this->start(1));

        // One setting on the installation asks everybody, and a workspace can still say no.
        $this->settings->setTenant(2, SettingsRegistry::EASY_MODE_ASK, 'false');
        self::assertSame(['full', false], $this->start(1));
        $this->settings->setGlobal(SettingsRegistry::EASY_MODE_ASK, 'true');
        self::assertSame(['full', true], $this->start(1));
    }

    public function testCustomersAndTheSystemWorkspaceAreNeverAsked(): void
    {
        $this->memberships();
        $this->settings->setGlobal(SettingsRegistry::EASY_MODE_ASK, 'true');
        $this->settings->setGlobal(SettingsRegistry::EASY_MODE_START, 'easy');
        self::assertSame(['easy', true], $this->start(1));
        self::assertSame(['full', false], $this->start(0));

        $this->pdo->exec("UPDATE memberships SET kind = 'customer' WHERE profile_id = " . self::CALLER . ' AND tenant_id = 1');
        self::assertSame(['full', false], $this->start(1));
    }

    public function testDoNotAskMeAgainIsKeptAndCanBeTurnedBackOn(): void
    {
        $answered = $this->data($this->authed()->update($this->put('{"appMode":"easy","askAppMode":false}')));
        self::assertSame(['easy', false], [$answered['appMode'], $answered['askAppMode']]);
        // Changing the mode later doesn't start the question again.
        self::assertFalse($this->data($this->authed()->update($this->put('{"appMode":"full"}')))['askAppMode']);
        self::assertTrue($this->data($this->authed()->update($this->put('{"askAppMode":true}')))['askAppMode']);
    }

    public function testAPluginsRolesStartInEasyModeUntilTheWorkspaceSaysOtherwise(): void
    {
        $this->memberships();
        $this->plugins = [1 => [['plugin' => 'EasySchool', 'startsEasy' => ['counter'], 'own' => false]]];
        self::assertSame(['full', false], $this->start(1), 'a role of the same name that is not the plugin\'s');

        $this->pdo->exec("UPDATE roles SET plugin_key = 'EasySchool' WHERE id = " . self::ROLE);
        self::assertSame(['easy', false], $this->start(1));
        self::assertSame(['full', false], $this->start(2), 'only where the plugin is on');

        $this->settings->setTenant(1, SettingsRegistry::EASY_MODE_START, 'full');
        self::assertSame(['full', false], $this->start(1));
    }

    public function testWhereAPluginBringsItsOwnEasyModeCoreStaysOut(): void
    {
        $this->memberships();
        $this->settings->setGlobal(SettingsRegistry::EASY_MODE_ASK, 'true');
        $this->settings->setGlobal(SettingsRegistry::EASY_MODE_START, 'easy');
        $this->plugins = [1 => [['plugin' => 'EasySchool', 'startsEasy' => [], 'own' => true]]];

        self::assertSame(['full', false], $this->start(1));
        self::assertSame(['easy', true], $this->start(2));
        $own = fn (int $tenantId): mixed => $this->data($this->handler(['profile_id' => self::CALLER, 'active_tenant_id' => $tenantId])->get(new Request('GET', '/api/me/display-preferences')))['appModeOwn'];
        self::assertSame([true, false], [$own(1), $own(2)]);
    }

    public function testAPluginReadsAPersonsModeAndHandsOverAnAnswerOnce(): void
    {
        $this->memberships();
        $easyMode = new HostEasyMode($this->pdo, $this->easyModeStart());
        try {
            self::assertFalse($easyMode->adopt(self::CALLER, 'easy'), 'no workspace');
            TenantContext::setTenantId(1);
            self::assertSame('full', $easyMode->of(self::CALLER));
            self::assertFalse($easyMode->adopt(self::OTHER, 'easy'), 'not in this workspace');

            self::assertTrue($easyMode->adopt(self::CALLER, 'easy', true));
            self::assertSame('easy', $easyMode->of(self::CALLER));
            self::assertFalse($this->data($this->authed()->get(new Request('GET', '/api/me/display-preferences')))['askAppMode']);

            self::assertFalse($easyMode->adopt(self::CALLER, 'full'), 'an answer they have is never changed');
            self::assertSame('easy', $easyMode->of(self::CALLER));
            $this->expectException(\InvalidArgumentException::class);
            $easyMode->adopt(self::CALLER, 'large');
        } finally {
            TenantContext::reset();
        }
    }

    /** The caller works in two workspaces, with a role in each. */
    private function memberships(): void
    {
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Learnco', 'learnco')");
        $this->pdo->exec('INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES
            (' . self::ROLE . ", 'counter', '', 1, CURRENT_TIMESTAMP), (9002, 'teacher', '', 2, CURRENT_TIMESTAMP)");
        $this->pdo->exec('INSERT INTO memberships (profile_id, tenant_id, role_id, is_primary, status, created_at) VALUES
            (' . self::CALLER . ', 1, ' . self::ROLE . ", true, 'active', CURRENT_TIMESTAMP), (" . self::CALLER . ", 2, 9002, false, 'active', CURRENT_TIMESTAMP)");
    }

    /** @return array{string, bool} */
    private function start(int $tenantId): array
    {
        $data = $this->data($this->handler(['profile_id' => self::CALLER, 'active_tenant_id' => $tenantId])
            ->get(new Request('GET', '/api/me/display-preferences')));

        return [$data['appModeStart'], $data['appModeAsked']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidBodies')]
    public function testAnInvalidBodyIsRefusedWithNoWrite(string $json): void
    {
        $response = $this->authed()->update($this->put($json));

        self::assertSame(422, $response->getStatusCode());
        $current = $this->authed()->get(new Request('GET', '/api/me/display-preferences'));
        self::assertSame(['textSize' => 'standard', 'showTechnicalDetails' => false, 'animations' => 'full', 'contrast' => 'standard', 'appMode' => null] + self::UNASKED, $this->data($current));
    }

    /** @return array<string, array{string}> */
    public static function invalidBodies(): array
    {
        return [
            'unknown size'      => ['{"textSize":"huge"}'],
            'non-boolean'       => ['{"showTechnicalDetails":"yes"}'],
            'unknown mode'      => ['{"appMode":"simple","textSize":"larger"}'],
            'asking is a yes'   => ['{"askAppMode":"no","textSize":"larger"}'],
            'unknown motion'    => ['{"animations":"fast"}'],
            'one bad motion'    => ['{"animations":"none","textSize":"larger"}'],
            'one bad, one good' => ['{"textSize":"huge","showTechnicalDetails":true}'],
            'nothing'           => ['{}'],
            'not json'          => ['nope'],
        ];
    }

    public function testAPersonsDisplayPreferencesAreNotAnAgentTool(): void
    {
        $found = 0;
        foreach (CoreApiSchemas::routes() as $route) {
            if ($route['path'] === '/api/me/display-preferences') {
                $found++;
                self::assertFalse(McpExposure::exposes($route), $route['method']);
            }
        }
        self::assertSame(2, $found);
    }

    public function testNoSessionIsRefused(): void
    {
        self::assertSame(401, $this->handler(null)->get(new Request('GET', '/api/me/display-preferences'))->getStatusCode());
        self::assertSame(401, $this->handler(null)->update($this->put('{"textSize":"larger"}'))->getStatusCode());
    }
}
