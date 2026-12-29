<?php

declare(strict_types=1);

namespace Whity\Core\Notification;

use Throwable;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Mail\EmailContent;

/**
 * Sends an email of core's own and keeps whether it went (WHIT-2173).
 *
 * An email that a notification asks for has a row in `notification_deliveries`.
 * One that is written and sent on the spot had none, so nobody could see that a
 * mail server refused it. This gives it the same row, sent or failed.
 *
 * The row says who it was for and of what kind. It never holds a word of the
 * email or the address, and it is in nobody's inbox: its notification has no
 * recipient. An install that sends no email has nothing to record.
 */
final class RecordedEmail
{
    public function __construct(
        private readonly BrandedEmailSender $sender,
        private readonly NotificationRepository $deliveries,
    ) {
    }

    /** True when the mail server took it. Never throws, and a record that can't be written stops no email. */
    public function send(int $tenantId, int $profileId, string $type, string $address, string $subject, EmailContent $content): bool
    {
        $sent = $this->sender->send($tenantId, $address, $subject, $content);
        try {
            if ($this->sender->canDeliver()) {
                $notification = $this->deliveries->create($tenantId, null, $type, ['data' => ['profile_id' => $profileId]]);
                $delivery = $this->deliveries->recordDelivery($tenantId, $notification, 'email');
                $sent ? $this->deliveries->markDeliverySent($delivery, null) : $this->deliveries->markDeliveryFailed($delivery, 'the email could not be sent');
            }
        } catch (Throwable $e) {
            ScrubbedErrorLog::failure('[mail] whether an email went could not be recorded', $e);
        }

        return $sent;
    }
}
