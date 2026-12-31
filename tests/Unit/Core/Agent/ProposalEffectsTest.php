<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Agent;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Whity\Core\Agent\ProposalEffects;

/** WHIT-2294: "it costs nothing" is said only where core knows it. */
final class ProposalEffectsTest extends TestCase
{
    private const DAY = 86400;

    /** @return iterable<string, array{string, ?string, ?string, array<string, mixed>, list<string>, ?int, array{string, string, string}}> money, message, deletes */
    public static function calls(): iterable
    {
        $task = ['project_id' => 'SHOP', 'text' => 'Order the sign'];
        yield 'a new task'                    => ['taskaat_create_task', null, null, $task, ['tasks:write'], null, ['no', 'unknown', 'no']];
        yield 'one with an argument we don\'t know' => ['taskaat_create_task', null, null, $task + ['relay_context' => 'x'], ['tasks:write'], null, ['unknown', 'unknown', 'unknown']];
        yield 'a task that waits for others'  => ['taskaat_update_task', null, null, ['task_id' => 'SHOP-1', 'blocked_by' => ['SHOP-2'], 'enforce_blocked_by' => true], ['tasks:write'], null, ['no', 'unknown', 'no']];
        yield 'a task a runner may start'     => ['taskaat_update_task', null, null, ['task_id' => 'SHOP-1', 'agent_ready' => true], ['tasks:write'], null, ['unknown', 'unknown', 'unknown']];
        yield 'or that word in a text'        => ['taskaat_update_task', null, null, ['task_id' => 'SHOP-1', 'agent_ready' => 'false'], ['tasks:write'], null, ['unknown', 'unknown', 'unknown']];
        yield 'and one it may not'            => ['taskaat_update_task', null, null, ['task_id' => 'SHOP-1', 'agent_ready' => false], ['tasks:write'], null, ['no', 'unknown', 'no']];
        yield 'what done means, over the old' => ['taskaat_set_output_contract', null, null, ['task_id' => 'SHOP-1', 'contract' => ['rules' => []]], ['tasks:write'], null, ['no', 'unknown', 'unknown']];
        yield 'a plugin\'s own tool'          => ['lessons_publish', null, null, [], ['lessons:manage'], self::DAY, ['unknown', 'unknown', 'unknown']];
        yield 'a tag'                         => ['post_api_tags', '/api/tags', 'POST', [], ['tags:write'], self::DAY, ['no', 'no', 'no']];
        yield 'a tag with no undo'            => ['post_api_tags', '/api/tags', 'POST', [], ['tags:write'], null, ['unknown', 'unknown', 'unknown']];
        yield 'a contact, which webhooks hear' => ['post_api_contacts', '/api/contacts', 'POST', [], ['contacts:write'], self::DAY, ['no', 'unknown', 'no']];
        yield 'archiving a contact'           => ['post_api_contacts_id_archive', '/api/contacts/{id:\d+}/archive', 'POST', ['id' => 1], ['contacts:write'], self::DAY, ['no', 'unknown', 'unknown']];
        yield 'a payment'                     => ['post_api_accounting_payments', '/api/accounting/payments', 'POST', [], ['accounting:write'], null, ['yes', 'unknown', 'unknown']];
        yield 'an order to a supplier'        => ['x', '/api/inventory/purchase-orders/{id:\d+}/submit', 'POST', ['id' => 1], ['inventory:write'], null, ['yes', 'yes', 'unknown']];
        yield 'an invoice by email'           => ['x', '/api/accounting/invoices/{id:\d+}/send', 'POST', ['id' => 1], ['accounting:write'], null, ['unknown', 'yes', 'unknown']];
        yield 'deleting'                      => ['x', '/api/tags/{id:\d+}', 'DELETE', ['id' => 1], ['tags:write'], self::DAY, ['no', 'no', 'yes']];
        yield 'no permission named'           => ['x', '/api/other', 'POST', [], [], self::DAY, ['unknown', 'unknown', 'unknown']];
    }

    /**
     * @param array<string, mixed>            $arguments
     * @param list<string>                    $permissions
     * @param array{string, string, string}   $expected
     */
    #[DataProvider('calls')]
    public function testWhatOneCallDoes(string $tool, ?string $path, ?string $method, array $arguments, array $permissions, ?int $undo, array $expected): void
    {
        self::assertSame($expected, array_values(ProposalEffects::of($tool, $path, $method, $arguments, $permissions, $undo)));
    }

    public function testPriorityIsReadOnlyWhereTheFieldIsKnown(): void
    {
        self::assertTrue(ProposalEffects::isHighPriority('taskaat_create_task', ['priority' => 'rush']));
        self::assertFalse(ProposalEffects::isHighPriority('taskaat_create_task', ['priority' => 'low']));
        self::assertFalse(ProposalEffects::isHighPriority('lessons_publish', ['priority' => 'high']));
    }
}
