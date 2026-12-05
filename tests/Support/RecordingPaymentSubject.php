<?php

declare(strict_types=1);

namespace Tests\Support;

use DateTimeImmutable;
use Whity\Core\Payments\PaymentSubject;

/** What a payment is for: keeps what it was told, and answers what the test says. */
final class RecordingPaymentSubject implements PaymentSubject
{
    /** @var list<array{0: string, 1: ?int}> */
    public array $told = [];
    public bool $broken = false;
    public bool $full = false;
    /** @var array<int, string> */
    public array $holds = [];

    public function paid(array $intent): bool
    {
        if ($this->broken) {
            throw new \RuntimeException('not now');
        }
        $this->told[] = ['paid', $intent['subject_id']];

        return !$this->full;
    }

    public function notPaid(array $intent): void
    {
        $this->told[] = ['not_paid', $intent['subject_id']];
    }

    public function returned(array $intent, ?int $actor, string $ref): void
    {
        $this->told[] = ['returned', $intent['subject_id']];
    }

    public function holdShould(array $intent, DateTimeImmutable $now): ?string
    {
        return $this->holds[$intent['subject_id']] ?? null;
    }
}
