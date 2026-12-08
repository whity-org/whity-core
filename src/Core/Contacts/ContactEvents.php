<?php

declare(strict_types=1);

namespace Whity\Core\Contacts;

use Whity\Core\Hooks\HookManager;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Sdk\Hooks\Events;

/**
 * Says that a contact was added or changed (SDK 1.192, WHIT-1505). Call it once
 * the change is saved. Someone who can't be told never undoes the change.
 */
final class ContactEvents
{
    public function __construct(private readonly HookManager $hooks)
    {
    }

    public function created(int $tenantId, int $contactId, ?int $actor): void
    {
        $this->tell(Events::CONTACTS_CONTACT_CREATED, $tenantId, $contactId, $actor);
    }

    public function updated(int $tenantId, int $contactId, ?int $actor): void
    {
        $this->tell(Events::CONTACTS_CONTACT_UPDATED, $tenantId, $contactId, $actor);
    }

    private function tell(string $event, int $tenantId, int $contactId, ?int $actor): void
    {
        $payload = ['tenant_id' => $tenantId, 'contact_id' => $contactId, 'acting_profile_id' => $actor];
        $this->hooks->dispatch($event, $payload);
        try {
            $this->hooks->dispatchAsync($event . '.async', $payload);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[contacts] ' . $event . '.async could not be queued', $e);
        }
    }
}
