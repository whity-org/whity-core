<?php

declare(strict_types=1);

namespace Whity\Core\Remote;

/**
 * Who is calling the remote relay (whity-desktop ADR 0006, WHIT-1672): a
 * desktop, by its device token, or a phone, by a person's own sign-in session.
 */
final class RemoteCaller
{
    public const DESKTOP = 'desktop';
    public const PHONE = 'phone';

    private function __construct(
        public readonly string $kind,
        public readonly int $tenantId,
        public readonly int $profileId,
        public readonly int $deviceId,
        public readonly int $sessionId,
    ) {
    }

    public static function desktop(int $tenantId, int $profileId, int $deviceId): self
    {
        return new self(self::DESKTOP, $tenantId, $profileId, $deviceId, 0);
    }

    public static function phone(int $tenantId, int $profileId, int $sessionId): self
    {
        return new self(self::PHONE, $tenantId, $profileId, 0, $sessionId);
    }

    public function isDesktop(): bool
    {
        return $this->kind === self::DESKTOP;
    }

    /** The side frames from this caller are addressed to. */
    public function otherSide(): string
    {
        return $this->isDesktop() ? self::PHONE : self::DESKTOP;
    }
}
