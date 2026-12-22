<?php

declare(strict_types=1);

namespace Tests\Core\Privacy;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\AuditLogApiHandler;
use Whity\Api\FormResponsesApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\Delegation\AwayService;
use Whity\Core\Delegation\DelegationRepository;
use Whity\Core\Document\DocumentPeople;
use Whity\Core\Document\Opinion\RouteOpinionRepository;
use Whity\Core\Document\Routing\RouteRecipientRepository;
use Whity\Core\Form\FormFieldRepository;
use Whity\Core\Form\FormRepository;
use Whity\Core\Form\FormSubmissionRepository;
use Whity\Core\Messaging\ConversationRepository;
use Whity\Core\Privacy\PrivatePeople;
use Whity\Core\Request;
use Whity\Core\Tenant\TenantContext;
use Whity\Mcp\Auth\McpCallerScope;

/**
 * Names on a record (WHIT-1735): a connected AI app that can open the record
 * reads "A private person" where it names a learner of Learnco. Everybody else
 * reads the name, and what is stored or sent keeps it.
 */
final class PrivatePeopleNamesRealEngineTest extends TestCase
{
    private const TEACHER = 10;
    private const LEARNER = 11;
    private const ADDRESS = 'lina@learnco.example';

    private PDO $pdo;

    protected function setUp(): void
    {
        McpCallerScope::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Learnco', 'learnco')");
        $this->pdo->exec("INSERT INTO roles (id, name, description, tenant_id, private_set_by, created_at) VALUES (100, 'teacher', '', 1, NULL, CURRENT_TIMESTAMP), (101, 'learner', '', 1, 'admin', CURRENT_TIMESTAMP)");
        foreach ([self::TEACHER => ['Tala Teacher', 'tala@learnco.example', 100], self::LEARNER => ['Lina Learner', self::ADDRESS, 101]] as $id => [$name, $email, $role]) {
            $this->pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES ({$id}, '{$name}', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
            $this->pdo->exec("INSERT INTO profile_emails (profile_id, email, is_primary, verified) VALUES ({$id}, '{$email}', TRUE, TRUE)");
            $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, is_primary) VALUES ({$id}, 1, {$role}, 'active', TRUE)");
        }
        TenantContext::reset();
        TenantContext::setTenantId(1);
    }

    protected function tearDown(): void
    {
        McpCallerScope::reset();
        TenantContext::reset();
    }

    public function testNamesReadByProfileId(): void
    {
        $away = new AwayService($this->pdo);
        $this->pdo->exec("INSERT INTO away_periods (tenant_id, profile_id, delegate_profile_id, starts_on, back_on, covers, created_at, updated_at) VALUES (1, 11, 10, '2026-12-01', '2026-12-30', '[\"flows\"]', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        $reads = [
            'a document' => fn (): array => (new DocumentPeople($this->pdo))->names(1, [10, 11]),
            'opinions' => fn (): array => (new RouteOpinionRepository($this->pdo))->namesShown(1, [10, 11]),
            'the inbox' => fn (): array => [10 => (new RouteRecipientRepository($this->pdo))->memberName(1, 10), 11 => (new RouteRecipientRepository($this->pdo))->memberName(1, 11)],
            'away periods' => static function () use ($away): array {
                $row = $away->listForTenant(1)[0];

                return [10 => $row['delegate']['name'], 11 => $row['profile']['name']];
            },
            'delegations' => function (): array {
                $row = ['tenant_id' => 1, 'grantor_profile_id' => 10, 'permission' => 'x:y', 'grantee_type' => 'profile', 'grantee_id' => 11, 'ou_id' => null];
                $names = (new DelegationRepository($this->pdo))->namesFor([$row])['people'];

                return [10 => $names['1:10'], 11 => $names['1:11']];
            },
        ];
        foreach ($reads as $what => $read) {
            self::assertEquals([10 => 'Tala Teacher', 11 => 'Lina Learner'], $read(), $what);
            self::assertEquals([10 => 'Tala Teacher', 11 => PrivatePeople::NAME], self::asAiApp($read), $what);
        }
        self::assertSame('Lina Learner', self::asAiApp(fn (): array => (new RouteOpinionRepository($this->pdo))->names(1, [11]))[11], 'a notice names her');
    }

    public function testAFormsAnswers(): void
    {
        $this->pdo->exec("INSERT INTO forms (id, tenant_id, form_key, name, status) VALUES (70, 1, 'leave', '{\"en\":\"Leave\"}', 'published')");
        $this->pdo->exec("INSERT INTO form_submissions (id, tenant_id, form_id, form_version, submitted_by_profile_id, data, submitted_at, created_at) VALUES (5, 1, 70, 1, 11, '{}', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        $submissions = new FormSubmissionRepository($this->pdo);
        $shown = static fn (): mixed => $submissions->shown(1, $submissions->listForTenant(1, 70, null, 10, 0))[0]['submitted_by_name'];

        self::assertSame('Lina Learner', $shown());
        self::assertSame(PrivatePeople::NAME, self::asAiApp($shown));
        self::assertSame('Lina Learner', self::asAiApp(static fn (): mixed => $submissions->find(1, 5)['submitted_by_name'] ?? null), 'the printout and the approved document name her');

        $export = fn (): string => (new FormResponsesApiHandler(new FormRepository($this->pdo), new FormFieldRepository($this->pdo), $submissions))
            ->export($this->get('/api/forms/70/responses/export'), ['id' => '70'])->getBody();
        self::assertStringContainsString('Lina Learner', $export());
        self::assertStringNotContainsString('Lina', self::asAiApp($export));
    }

    public function testAConversation(): void
    {
        $this->pdo->exec("INSERT INTO conversations (id, tenant_id, channel, contact_name, contact_address, customer_profile_id, status, last_message_at, created_at, updated_at) VALUES (7, 1, 'email', 'Lina Learner', '" . self::ADDRESS . "', 11, 'open', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        $conversations = new ConversationRepository($this->pdo);
        $shown = static fn (): string => (string) json_encode($conversations->shown(1, $conversations->list(1, [], null, 10)));

        self::assertStringContainsString(self::ADDRESS, $shown());
        $toAnApp = self::asAiApp($shown);
        self::assertStringNotContainsString('Lina', $toAnApp);
        self::assertStringNotContainsString(self::ADDRESS, $toAnApp);
        self::assertSame(self::ADDRESS, self::asAiApp(static fn (): mixed => $conversations->find(1, 7)['contact_address'] ?? null), 'a reply still goes to her');
    }

    public function testTheAuditLog(): void
    {
        foreach ([
            [11, 'form.submitted', 'form', 70, ['title' => 'Leave']],
            [10, 'user.updated', 'user', 11, ['previous_display_name' => 'Lina L.']],
            [10, 'mail.sent', 'mail', 3, ['to' => ['Lina <' . self::ADDRESS . '>']]],
            [10, 'group.member_added', 'group', 4, ['profile_id' => 11, 'name' => 'Lina Learner']],
            [10, 'form.published', 'form', 70, ['title' => 'Leave']],
        ] as [$actor, $action, $type, $target, $metadata]) {
            $insert = $this->pdo->prepare("INSERT INTO audit_log (tenant_id, actor_user_id, action, target_type, target_id, metadata, ip_address, created_at) VALUES (1, ?, ?, ?, ?, ?, '192.0.2.7', CURRENT_TIMESTAMP)");
            $insert->execute([$actor, $action, $type, $target, json_encode($metadata)]);
        }
        $roles = $this->createStub(RoleChecker::class);
        $roles->method('hasPermissionForProfile')->willReturn(true);
        $api = new AuditLogApiHandler($this->pdo, $roles);
        $list = fn (): string => $api->list($this->get('/api/audit-logs?source=audit'))->getBody();
        $facets = fn (): string => $api->facets($this->get('/api/audit-logs/facets'))->getBody();
        $export = function () use ($api): string {
            $stream = fopen('php://memory', 'w+b');
            self::assertNotFalse($stream);
            $api->writeNdjsonExport($stream, 1, ['technical' => '1']);
            rewind($stream);

            return (string) stream_get_contents($stream);
        };

        foreach (['list' => $list, 'filters' => $facets, 'export' => $export] as $what => $read) {
            self::assertStringContainsString('Lina', $read(), $what);
            $toAnApp = self::asAiApp($read);
            self::assertStringNotContainsStringIgnoringCase('lina', $toAnApp, $what);
            self::assertStringContainsString('Tala Teacher', $toAnApp, $what);
        }

        $rows = array_column(json_decode(self::asAiApp($list), true)['data'], null, 'action');
        self::assertCount(5, $rows, 'every event is still there');
        self::assertSame(PrivatePeople::NAME, $rows['form.submitted']['actor']['name']);
        self::assertNull($rows['form.submitted']['ipAddress']);
        self::assertSame(PrivatePeople::NAME, $rows['user.updated']['target']['name']);
        self::assertSame(['title' => 'Leave'], $rows['form.published']['metadata'], 'an event about nobody private is whole');
        self::assertSame('192.0.2.7', $rows['form.published']['ipAddress']);
    }

    private static function asAiApp(callable $call): mixed
    {
        return McpCallerScope::runAs((object) ['profile_id' => self::TEACHER], $call);
    }

    private function get(string $path): Request
    {
        $request = new Request('GET', $path);
        $request->user = (object) ['profile_id' => self::TEACHER, 'tenant_id' => 1];

        return $request;
    }
}
