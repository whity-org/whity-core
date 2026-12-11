<?php

declare(strict_types=1);

namespace Whity\Core\Chat;

use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Chat\ConversationRefused;
use Whity\Sdk\Chat\ObjectConversations;

/**
 * The host's {@see ObjectConversations} (WHIT-1594): a plugin opens a
 * conversation on one of the workspace's things and brings people from
 * outside into it, through {@see ChatGuests}.
 *
 * The workspace is the one the call runs in. A thing's type must be one the
 * host knows: a resource type a plugin registered (`acme_orders:order`) or a
 * record kind core checks itself (`booking`).
 */
final class HostObjectConversations implements ObjectConversations
{
    private readonly \Closure $workspace;
    private readonly \Closure $knownType;

    /**
     * @param \Closure(string): bool    $knownType whether a resource type is registered
     * @param (\Closure(): ?int)|null   $workspace the call's workspace; {@see TenantContext} by default
     */
    public function __construct(
        private readonly ChatGuests $guests,
        \Closure $knownType,
        private readonly string $addedBy = 'plugin',
        ?\Closure $workspace = null,
    ) {
        $this->knownType = $knownType;
        $this->workspace = $workspace ?? static fn (): ?int => TenantContext::getTenantId();
    }

    public function open(string $type, string $id, string $label, array $staff = []): int
    {
        $tenantId = $this->tenant();
        if (!in_array($type, ChatRecordAccess::KINDS, true) && !($this->knownType)($type)) {
            throw new ConversationRefused("{$type} is not a kind of record this workspace knows.", ConversationRefused::INVALID);
        }

        return $this->run(fn (): int => $this->guests->open($tenantId, $type, $id, $label, array_values(array_map('intval', $staff)))['id']);
    }

    public function addGuest(int $conversationId, int $profileId, string $role, ?int $fromTenantId = null): void
    {
        $tenantId = $this->tenant();
        $this->run(fn () => $this->guests->addGuest($tenantId, $conversationId, $profileId, $role, $fromTenantId, $this->addedBy));
    }

    public function removeGuest(int $conversationId, int $profileId): void
    {
        $tenantId = $this->tenant();
        $this->run(fn () => $this->guests->removeGuest($tenantId, $conversationId, $profileId));
    }

    public function close(int $conversationId): void
    {
        $tenantId = $this->tenant();
        $this->run(fn () => $this->guests->close($tenantId, $conversationId));
    }

    public function find(string $type, string $id): ?int
    {
        $tenantId = $this->tenant();
        try {
            return $this->guests->find($tenantId, $type, $id);
        } catch (ChatException) {
            return null;
        }
    }

    /**
     * @template T
     * @param \Closure(): T $call
     * @return T
     */
    private function run(\Closure $call): mixed
    {
        try {
            return $call();
        } catch (ChatException $e) {
            throw new ConversationRefused($e->plain(), match ($e->status()) {
                404 => ConversationRefused::NOT_FOUND,
                403 => ConversationRefused::NOT_STAFF,
                409 => ConversationRefused::CLOSED,
                default => ConversationRefused::INVALID,
            });
        }
    }

    private function tenant(): int
    {
        $id = ($this->workspace)();
        if ($id === null || $id <= 0) {
            throw new ConversationRefused('A conversation belongs to a workspace, and this call has none.', ConversationRefused::NO_WORKSPACE);
        }

        return $id;
    }
}
