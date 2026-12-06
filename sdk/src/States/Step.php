<?php

declare(strict_types=1);

namespace Whity\Sdk\States;

/**
 * One way from a state to another, and who may take it (SDK 1.195, WHIT-1520).
 *
 * `label` is what the button says. `permission` is what a person on the team
 * needs; null means nobody on the team takes it. `customer` lets the customer
 * the record belongs to take it, `automatic` lets a job or a payment take it
 * with no person, and `needsReason` asks for a few words why.
 */
final class Step
{
    /** @param array{en: string, ar: string} $label */
    public function __construct(
        public readonly string $from,
        public readonly string $to,
        public readonly array $label,
        public readonly ?string $permission = null,
        public readonly bool $customer = false,
        public readonly bool $automatic = false,
        public readonly bool $needsReason = false,
    ) {
    }

    /** The same step, taken from another state. */
    public function startingAt(string $state): self
    {
        return new self($state, $this->to, $this->label, $this->permission, $this->customer, $this->automatic, $this->needsReason);
    }

    /** @return array{from: string, to: string, label: array{en: string, ar: string}, permission: ?string, customer: bool, automatic: bool, needs_reason: bool} */
    public function toArray(): array
    {
        return [
            'from' => $this->from, 'to' => $this->to, 'label' => $this->label, 'permission' => $this->permission,
            'customer' => $this->customer, 'automatic' => $this->automatic, 'needs_reason' => $this->needsReason,
        ];
    }
}
