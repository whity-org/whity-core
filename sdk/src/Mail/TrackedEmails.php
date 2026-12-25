<?php

declare(strict_types=1);

namespace Whity\Sdk\Mail;

use Whity\Sdk\PluginInterface;

/**
 * Send an email as a workspace and hear when it comes back (SDK 1.282,
 * WHIT-2073).
 *
 * A host service, resolved from the container:
 *
 *     $emails = \Whity\app(\Whity\Sdk\Mail\TrackedEmails::class);
 *     $emails?->send($this, $tenantId, 'customer@example.com', 'Invoice INV-000042', new WorkspaceEmail(...), 'invoice-42');
 *
 * It sends as {@see WorkspaceEmails::send()} does, and your plugin's
 * {@see \Whity\Sdk\Contribute\PluginReturnedEmailsInterface} is called when the
 * other mail server returns the email. The reference is yours: 1 to 64 letters,
 * digits and `. _ : / -`. The host hands it back, and nothing else about the
 * email.
 *
 * Absent (null from the container) on a host older than 1.282; use
 * {@see WorkspaceEmails} there.
 */
interface TrackedEmails
{
    /**
     * True when the instance's mail transport accepted the email, which is not
     * proof that it arrived.
     *
     * @throws \InvalidArgumentException when `$from` is not the loaded plugin,
     *                                   does not implement
     *                                   `PluginReturnedEmailsInterface`, or the
     *                                   reference is not of that form
     */
    public function send(PluginInterface $from, int $tenantId, string $to, string $subject, WorkspaceEmail $email, string $reference): bool;
}
