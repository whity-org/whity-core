<?php

declare(strict_types=1);

namespace Whity\Core\Queue\Jobs;

use Whity\Core\Mail\AccountSecurityMailer;
use Whity\Sdk\JobInterface;

/**
 * Emails a person that their sign-in started afresh, and why (WHIT-1910). Queued
 * by {@see \Whity\Core\Identity\AccountFreshStart} in the step that does it, so
 * the email goes exactly when that step is kept.
 */
final class AccountFreshStartEmailJob implements JobInterface
{
    public const NAME = 'core.account.fresh_start_email';

    public function __construct(private readonly AccountSecurityMailer $mailer)
    {
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function handle(array $payload): array
    {
        return ['sent' => $this->mailer->startedFresh(
            (int) ($payload['profile_id'] ?? 0),
            (int) ($payload['workspace_id'] ?? 0),
            ($payload['since_change'] ?? false) === true,
            is_int($payload['added_email_id'] ?? null) ? $payload['added_email_id'] : null,
        )];
    }
}
