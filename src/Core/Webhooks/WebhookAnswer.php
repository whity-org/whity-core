<?php

declare(strict_types=1);

namespace Whity\Core\Webhooks;

/** What came back from one attempt: a response code, or the reason there was none. */
final class WebhookAnswer
{
    public const ADDRESS = 'address';
    public const CONNECT = 'connect';
    public const TIMEOUT = 'timeout';
    public const CERTIFICATE = 'certificate';

    private function __construct(
        public readonly ?int $code,
        public readonly int $ms,
        public readonly ?string $reason,
    ) {
    }

    public static function code(int $code, int $ms): self
    {
        return new self($code, $ms, null);
    }

    public static function none(string $reason, int $ms): self
    {
        return new self(null, $ms, $reason);
    }

    public function taken(): bool
    {
        return $this->code !== null && $this->code >= 200 && $this->code < 300;
    }

    /** The program said never to send here again. */
    public function gone(): bool
    {
        return $this->code === 410;
    }

    /** Nothing sent here now would be taken either, so the rest wait too. */
    public function everythingWaits(): bool
    {
        return $this->code === null || $this->code === 429 || $this->code >= 500;
    }
}
