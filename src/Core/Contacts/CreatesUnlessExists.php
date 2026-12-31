<?php

declare(strict_types=1);

namespace Whity\Core\Contacts;

use Whity\Sdk\Contacts\Contact;
use Whity\Sdk\Contacts\ContactRejected;

/**
 * The host's side of {@see \Whity\Sdk\Contacts\WorkspaceContacts::createUnlessExists()}
 * (SDK 1.293), kept off the older {@see \Whity\Sdk\Contacts\Contacts}, which names
 * its workspace and gains nothing new.
 */
interface CreatesUnlessExists
{
    /**
     * @param array<string, mixed> $data
     * @throws ContactRejected
     */
    public function createUnlessExists(int $tenantId, array $data, string $fieldKey, int $actingProfileId): Contact;
}
