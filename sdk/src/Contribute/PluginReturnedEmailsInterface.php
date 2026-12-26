<?php

declare(strict_types=1);

namespace Whity\Sdk\Contribute;

use Whity\Sdk\Mail\ReturnedEmail;

/**
 * A plugin that wants to know when an email it sent came back (SDK 1.285,
 * WHIT-2073).
 *
 * Send with {@see \Whity\Sdk\Mail\TrackedEmails::send()}, and the host
 * calls this on your plugin, and on no other, with the workspace in scope.
 *
 * - It can come minutes or days after the send, or never: the report has to
 *   reach the workspace's inbound email address, which not every workspace has.
 * - It can come twice for one email. Do the same thing both times.
 * - Whoever got the email can send a report that looks real. Show it to a
 *   person or stop sending to that address; never delete, close or charge
 *   because of it.
 * - Be quick: hand long work to a job. A throw is logged, and the report is
 *   then kept as a message in Chat, so nobody loses it.
 */
interface PluginReturnedEmailsInterface
{
    public function emailReturned(ReturnedEmail $email): void;
}
