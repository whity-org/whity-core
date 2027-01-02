<?php

declare(strict_types=1);

namespace Tests\Unit\Mcp\Tools\Chat;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Whity\Core\Agent\ProposalTier;
use Whity\Mcp\Tools\Chat\ChatChanges;
use Whity\Mcp\Tools\AuthoredToolRegistry;
use Whity\Mcp\Tools\ToolDeriver;
use Whity\OpenAPI\CoreApiSchemas;

/** Only everyday work may be settled in an AI app's chat (WHIT-2352). */
final class ChatChangesTest extends TestCase
{
    /**
     * Every core operation that may be. A new one fails the test below until a
     * person has looked at it and written it here.
     */
    private const IN_THE_CHAT = [
        'patch_api_forms_id',
        'patch_api_tag_groups_id',
        'patch_api_tags_id',
        'post_api_contacts',
        'post_api_contacts_id_archive',
        'post_api_custom_fields',
        'post_api_custom_fields_id_archive',
        'post_api_forms',
        'post_api_messages_conversations',
        'post_api_messages_conversations_id_replies',
        'post_api_tag_groups',
        'post_api_tags',
    ];

    protected function tearDown(): void
    {
        ToolDeriver::clearCache();
    }

    public function testOnlyTheseOfCoresRealOperationsMayBeSettledInTheChat(): void
    {
        ToolDeriver::clearCache();
        $deriver = new ToolDeriver(CoreApiSchemas::routes(), CoreApiSchemas::components(), null, static fn (string $message): null => null);
        $in      = [];
        $writes  = 0;
        foreach ($deriver->buildAccessMap() as $name => $gate) {
            $declared = $deriver->findDeclarationByName($name) ?? [];
            $method   = strtoupper((string) ($declared['method'] ?? ''));
            if ($method === 'GET' || !$deriver->isExposed($name)) {
                continue;
            }
            $writes++;
            $undo       = $deriver->undoFor($name)?->windowSeconds;
            $permission = $gate['requiredPermission'];
            self::assertFalse($deriver->isEveryday($name), "{$name}: no core operation is marked everyday; the owner decides that");
            if (!ChatChanges::allows($method, $declared['path'] . ' ' . $name, $permission, $undo, $deriver->getToolInputSchema($name) ?? [], $deriver->answersPrivately($name))) {
                continue;
            }
            $in[] = $name;
            self::assertNotSame('DELETE', $method, $name);
            self::assertNotNull($undo, "{$name} can be undone");
            self::assertSame(ProposalTier::ORDINARY, ProposalTier::of([(string) $permission], $undo), $name);
        }
        sort($in);

        self::assertGreaterThan(400, $writes, 'the real catalogue was walked');
        self::assertSame(self::IN_THE_CHAT, $in);
    }

    /** @return iterable<string, array{string, string, ?string, array<string, mixed>, bool}> */
    public static function neverInTheChat(): iterable
    {
        yield 'a delete' => ['DELETE', '/api/tags/{id} delete_api_tags_id', 'tags:manage', [], false];
        yield 'a delete that is no DELETE' => ['', 'exams_delete_question', 'exams:write', [], false];
        yield 'no permission of its own' => ['POST', '/api/records/{id}', null, [], false];
        yield 'who can do what' => ['PATCH', '/api/people/{id}', 'users:write', [], false];
        yield 'a payment' => ['POST', '/api/accounting/payments', 'accounting:write', [], false];
        yield 'an invoice' => ['POST', '/api/accounting/invoices', 'accounting:write', [], false];
        yield 'a signature' => ['POST', '/api/papers/{id}/sign', 'papers:write', [], false];
        yield 'an account' => ['PATCH', '/api/users/{id}', 'people:write', [], false];
        yield 'an export' => ['POST', '/api/papers/export', 'papers:write', [], false];
        yield 'a refund' => ['POST', '/api/orders/{id}/refund', 'orders:write', [], false];
        yield 'the workspace’s settings' => ['PATCH', '/api/workspace/look', 'settings:manage', [], false];
        yield 'an API key' => ['POST', '/api/ai/keys', 'connections:manage', [], false];
        yield 'a webhook' => ['POST', '/api/webhooks', 'hooks:manage', [], false];
        yield 'another product' => ['POST', '/api/connections/store', 'store:write', [], false];
        yield 'a feed key' => ['POST', '/api/feed/new', 'reports:write', [], false];
        yield 'convening' => ['', 'council_convene', 'council:write', [], false];
        yield 'who belongs here' => ['POST', '/api/groups/{id}/members', 'groups:write', [], false];
        yield 'an owner' => ['POST', '/api/files/{id}/owner', 'files:write', [], false];
        yield 'a secret field' => ['POST', '/api/mail', 'mail:write', ['properties' => ['smtp' => ['properties' => ['password' => ['type' => 'string']]]]], false];
        yield 'a field marked secret' => ['POST', '/api/mail', 'mail:write', ['properties' => ['phrase' => ['type' => 'string', 'writeOnly' => true]]], false];
        yield 'a private answer' => ['POST', '/api/letters', 'letters:write', [], true];
    }

    /** @param array<string, mixed> $schema */
    #[DataProvider('neverInTheChat')]
    public function testAnUndoDoesNotLetTheseIn(string $method, string $address, ?string $permission, array $schema, bool $private): void
    {
        self::assertFalse(ChatChanges::allows($method, $address, $permission, 1800, $schema, $private));
        self::assertNotNull(ChatChanges::never($method, $address, $permission, 1800, $schema, $private));
        self::assertFalse(ChatChanges::allows($method, $address, $permission, 1800, $schema, $private, true), 'nor does a mark');
    }

    public function testAMarkLetsInWhatIsOnlyCheckedFirst(): void
    {
        self::assertSame(ProposalTier::CHECK_FIRST, ProposalTier::of(['exams:write'], null));
        self::assertFalse(ChatChanges::allows('', 'exams_add_question', 'exams:write', null, [], false));
        self::assertTrue(ChatChanges::allows('', 'exams_add_question', 'exams:write', null, [], false, true));
    }

    public function testARoutesMarkIsRefusedWhereItIsRead(): void
    {
        ToolDeriver::clearCache();
        $warned = [];
        $route  = static fn (string $method, string $path, ?string $permission, mixed $mark, array $mcp = []): array => [
            'method' => $method, 'path' => $path, 'requiredPermission' => $permission, 'schema' => ['summary' => 'x', 'tags' => ['exams'], 'mcp' => ['expose' => true, 'everyday' => $mark] + $mcp],
        ];
        $deriver = new ToolDeriver([
            $route('POST', '/api/exams', 'exams:write', true),
            $route('PATCH', '/api/exams/{id}', 'exams:write', false),
            $route('PATCH', '/api/exams/{id}/title', 'exams:write', 'yes'),
            $route('GET', '/api/exams', 'exams:read', true),
            $route('DELETE', '/api/exams/{id}', 'exams:write', true),
            $route('POST', '/api/staff', 'users:write', true),
            $route('POST', '/api/exams/{id}/refund', 'exams:write', true),
            $route('POST', '/api/exams/open', null, true),
            $route('POST', '/api/exams/letter', 'exams:write', true, ['answersPrivately' => true]),
        ], [], null, static function (string $message) use (&$warned): void {
            $warned[] = $message;
        });

        $marked = array_values(array_filter(array_column($deriver->deriveTools(), 'name'), $deriver->isEveryday(...)));
        $warned = array_values(array_filter($warned, static fn (string $message): bool => str_contains($message, 'everyday')));
        ToolDeriver::clearCache();

        self::assertSame(['post_api_exams'], $marked);
        self::assertCount(7, $warned, implode("\n", $warned));
        self::assertStringContainsString("DELETE /api/exams/{id} can't be marked everyday: it deletes", implode("\n", $warned));
    }

    public function testAToolsMarkIsRefusedWhereItIsReadAndTheToolStaysUsable(): void
    {
        $registry = new AuthoredToolRegistry();
        $add      = static fn (string $name, string $permission, array $more): ?string => $registry->register([
            'name' => $name, 'description' => 'x', 'inputSchema' => ['type' => 'object'], 'requiredPermission' => $permission, 'handler' => static fn (): string => 'x',
        ] + $more, 'Plugins\\Exams\\Exams');

        self::assertNull($add('exams_add_question', 'exams:write', ['everyday' => true]));
        self::assertSame([], $registry->drainWarnings());
        self::assertTrue($registry->isEveryday('exams_add_question'));

        foreach ([['exams_rename', 'exams:write', []], ['exams_hire', 'users:write', ['everyday' => true]], ['exams_refund', 'exams:write', ['everyday' => true]],
            ['exams_odd', 'exams:write', ['everyday' => 'yes']], ['exams_look', 'exams:read', ['everyday' => true, 'annotations' => ['readOnlyHint' => true]]]] as [$name, $permission, $more]) {
            self::assertNull($add($name, $permission, $more), 'it is still a tool');
            self::assertFalse($registry->isEveryday($name), $name);
            self::assertCount($more === [] ? 0 : 1, $registry->drainWarnings(), $name);
        }
        self::assertFalse($registry->isEveryday('nobody_has_this'));
    }

    public function testAChangeThatCanNotBeUndoneIsNotEverydayWork(): void
    {
        self::assertTrue(ChatChanges::allows('POST', '/api/notes', 'notes:write', 1800, [], false));
        self::assertFalse(ChatChanges::allows('POST', '/api/notes', 'notes:write', null, [], false));
        self::assertFalse(ChatChanges::allows('POST', '/api/notes/{id}/publish', 'notes:publish', 1800, [], false));
    }

    public function testAFieldTheCallSendsCanPutItOut(): void
    {
        self::assertFalse(ChatChanges::sendsMore(['form_key' => 'orders', 'name' => 'Orders', 'fields' => [['label' => 'Size']]]));
        foreach ([['public_requires_sign_in' => false], ['fields' => [['edit_permission' => 'x']]], ['ownerProfileId' => 4], ['api_key' => 'x'], ['linkConfirmed' => true]] as $sent) {
            self::assertTrue(ChatChanges::sendsMore($sent), (string) json_encode($sent));
        }
    }
}
