<?php

declare(strict_types=1);

namespace Whity\Sdk\Accounting;

/**
 * One line of a money report (SDK 1.178, WHIT-1318 A5): an account with its
 * amount, or a computed line with no account (`line` names it: on a balance
 * sheet `profit_this_year` and `profit_past_years`; on a cash flow, a month
 * as `YYYY-MM`). Amounts are minor units, signed the way people read them:
 * income, costs, what we own and what we owe as positive amounts.
 * `compareMinor` is the same line for the dates compared with, when asked.
 */
final class ReportRow
{
    public function __construct(
        public readonly ?int $accountId,
        public readonly string $code,
        public readonly string $name,
        public readonly int $amountMinor,
        public readonly ?int $compareMinor = null,
        public readonly ?string $line = null,
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            accountId: is_int($data['account_id'] ?? null) ? $data['account_id'] : null,
            code: is_string($data['code'] ?? null) ? $data['code'] : '',
            name: is_string($data['name'] ?? null) ? $data['name'] : (is_string($data['line'] ?? null) ? $data['line'] : ''),
            amountMinor: is_int($data['amount_minor'] ?? null) ? $data['amount_minor'] : 0,
            compareMinor: is_int($data['compare_minor'] ?? null) ? $data['compare_minor'] : null,
            line: is_string($data['line'] ?? null) ? $data['line'] : null,
        );
    }
}
