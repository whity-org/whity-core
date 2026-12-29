<?php

declare(strict_types=1);

namespace Whity\Auth;

use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Sdk\JobInterface;

/** Writes the sign-in limits that have ended to the activity log (WHIT-2159). Queued every five minutes by `schedule:run`. */
final class SignInLimitsJob implements JobInterface
{
    public const NAME = 'core.auth.sign_in_limits';

    public function __construct(
        private readonly SignInLimits $limits,
        private readonly AuditLoggerInterface $audit,
    ) {
    }

    public function handle(array $payload): array
    {
        return ['written' => $this->limits->writeEnded($this->audit)];
    }
}
