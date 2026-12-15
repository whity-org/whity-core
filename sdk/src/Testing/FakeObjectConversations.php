<?php

declare(strict_types=1);

namespace Whity\Sdk\Testing;

use Whity\Sdk\Chat\ConversationRefused;
use Whity\Sdk\Chat\ObjectConversations;

/**
 * Conversations on things, in memory, for a plugin's tests (WHIT-1594). It
 * keeps the host's promises: one conversation per thing, a customer has no
 * workspace and everyone else has one, nobody joins a closed conversation,
 * and the same refusals. Staff and workspaces are whatever {@see self::staff()}
 * says.
 */
final class FakeObjectConversations implements ObjectConversations
{
    /** @var array<int, array{type: string, id: string, label: string, staff: list<int>, guests: array<int, array{role: string, from: int|null}>, closed: bool}> */
    public array $conversations = [];
    /** @var array<int, list<int>> workspace id => its staff */
    private array $staff = [];
    private int $next = 1;

    /** @param int $tenantId the workspace the calls run in */
    public function __construct(private readonly ?int $tenantId = 1)
    {
    }

    /** @param list<int> $profileIds */
    public function staff(int $tenantId, array $profileIds): self
    {
        $this->staff[$tenantId] = $profileIds;

        return $this;
    }

    public function open(string $type, string $id, string $label, array $staff = []): int
    {
        $tenantId = $this->workspace();
        if (preg_match('/^[a-z][a-z0-9_]{0,39}(:[a-z][a-z0-9_]{0,39})?$/', $type) !== 1 || preg_match('/^[A-Za-z0-9_.-]{1,40}$/', $id) !== 1
            || trim($label) === '' || mb_strlen(trim($label)) > 120) {
            throw new ConversationRefused('A conversation is about a record: its type and its id, and has a name.', ConversationRefused::INVALID);
        }
        foreach ($staff as $pid) {
            if (!in_array($pid, $this->staff[$tenantId] ?? [], true)) {
                throw new ConversationRefused('That person is not in this workspace.', ConversationRefused::NOT_STAFF);
            }
        }
        $found = $this->find($type, $id);
        if ($found !== null) {
            $this->conversations[$found]['staff'] = array_values(array_unique([...$this->conversations[$found]['staff'], ...$staff]));

            return $found;
        }
        $new = $this->next++;
        $this->conversations[$new] = ['type' => $type, 'id' => $id, 'label' => trim($label), 'staff' => array_values(array_unique($staff)), 'guests' => [], 'closed' => false];

        return $new;
    }

    public function addGuest(int $conversationId, int $profileId, string $role, ?int $fromTenantId = null): void
    {
        $tenantId = $this->workspace();
        $c = $this->conversations[$conversationId] ?? throw new ConversationRefused('No such conversation here.', ConversationRefused::NOT_FOUND);
        if (!in_array($role, self::ROLES, true) || ($role === self::CUSTOMER) !== ($fromTenantId === null) || $fromTenantId === $tenantId) {
            throw new ConversationRefused('A customer takes part for themselves; anyone else for another workspace.', ConversationRefused::INVALID);
        }
        if ($c['closed']) {
            throw new ConversationRefused('This conversation is closed.', ConversationRefused::CLOSED);
        }
        if ($fromTenantId !== null && !in_array($profileId, $this->staff[$fromTenantId] ?? [], true)) {
            throw new ConversationRefused('That person does not work for that workspace.', ConversationRefused::NOT_STAFF);
        }
        $this->conversations[$conversationId]['guests'][$profileId] ??= ['role' => $role, 'from' => $fromTenantId];
    }

    public function removeGuest(int $conversationId, int $profileId): void
    {
        $this->workspace();
        if (!isset($this->conversations[$conversationId])) {
            throw new ConversationRefused('No such conversation here.', ConversationRefused::NOT_FOUND);
        }
        unset($this->conversations[$conversationId]['guests'][$profileId]);
    }

    public function close(int $conversationId): void
    {
        $this->workspace();
        if (!isset($this->conversations[$conversationId])) {
            throw new ConversationRefused('No such conversation here.', ConversationRefused::NOT_FOUND);
        }
        $this->conversations[$conversationId]['closed'] = true;
    }

    public function find(string $type, string $id): ?int
    {
        $this->workspace();
        foreach ($this->conversations as $cid => $c) {
            if ($c['type'] === $type && $c['id'] === $id) {
                return $cid;
            }
        }

        return null;
    }

    private function workspace(): int
    {
        return $this->tenantId ?? throw new ConversationRefused('This runs in a workspace.', ConversationRefused::NO_WORKSPACE);
    }
}
