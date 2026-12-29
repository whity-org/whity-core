<?php

declare(strict_types=1);

namespace Whity\Core\Branch;

/**
 * A branch the caller cannot report on, or a page about the whole company
 * asked for by someone who works with some branches (WHIT-2181). Handlers
 * answer `clientMessage` with `status` and `extra`.
 */
final class BranchRefusedException extends \RuntimeException
{
    /** @param array<string, mixed> $extra */
    private function __construct(
        public readonly string $clientMessage,
        public readonly int $status,
        public readonly array $extra,
    ) {
        parent::__construct($clientMessage);
    }

    /** One answer for a branch that does not exist and one that is not the caller's. */
    public static function branch(): self
    {
        return new self('That branch is not one you can report on', 422, ['field' => 'ou_id', 'code' => 'branch_refused']);
    }

    /** Several branches, and nothing says which. */
    public static function choose(): self
    {
        return new self('Choose one of your branches', 422, ['field' => 'ou_id', 'code' => 'branch_needed']);
    }

    public static function wholeCompany(): self
    {
        return new self('This covers the whole company, and you work with some of its branches', 403, ['code' => 'whole_company']);
    }
}
