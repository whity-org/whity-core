<?php

declare(strict_types=1);

namespace Tests\Unit\Mcp\Tools\Chat;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Whity\Core\Agent\ProposalTier;
use Whity\Mcp\Tools\Chat\ChatChanges;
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
