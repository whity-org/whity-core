<?php

declare(strict_types=1);

namespace Whity\Core\Setup;

use PDO;

/**
 * What an operator should change on this installation (WHIT-1760). One list for
 * the admin Stats page and `whity-cli doctor`, so the two never disagree.
 */
final class SetupChecks
{
    /** @param array<string, string>|null $env Overrides for tests; null reads the environment. */
    public function __construct(private readonly PDO $pdo, private readonly ?array $env = null)
    {
    }

    /** @return list<SetupCheck> Empty when there is nothing to change. */
    public function run(): array
    {
        return array_values(array_filter([
            (new VisitorAddressCheck($this->pdo, $this->env))->run(),
            (new ErrorCollectionCheck($this->pdo, $this->env))->run(),
        ], static fn (?SetupCheck $check): bool => $check !== null));
    }
}
