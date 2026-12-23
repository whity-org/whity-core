<?php

declare(strict_types=1);

namespace Tests\Support;

use PDO;
use Whity\Core\Security\GatedApproval;
use Whity\Core\Security\IdentityCheck;
use Whity\Core\Document\Signing\SigningChallengeRepository;

/** "Confirm it's you" with one right code for what was started, and for nothing else. */
final class FixedCodeGate extends IdentityCheck
{
    public const CODE = '123456';

    /** @var array<string, true> */
    private array $started = [];

    public static function make(PDO $pdo): GatedApproval
    {
        return new GatedApproval(new self($pdo, new SigningChallengeRepository($pdo)));
    }

    /** @return array{method: string, email_hint: ?string} */
    public function start(int $tenantId, int $profileId, string $purpose, string $what): array
    {
        if (!GatedApproval::isPurpose($purpose)) {
            throw new \LogicException("Nobody could sign in again for {$purpose}");
        }
        $this->started["{$tenantId}|{$profileId}|{$purpose}"] = true;

        return ['method' => self::TOTP, 'email_hint' => null];
    }

    public function verify(int $tenantId, int $profileId, string $purpose, ?string $code): ?string
    {
        $key = "{$tenantId}|{$profileId}|{$purpose}";
        $isRight = $code === self::CODE && isset($this->started[$key]);
        if ($isRight) {
            unset($this->started[$key]);
        }

        return $isRight ? self::TOTP : null;
    }
}
