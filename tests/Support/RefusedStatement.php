<?php

declare(strict_types=1);

namespace Tests\Support;

use PDO;
use PDOException;
use PDOStatement;

/** Every statement holding the given words fails, as when the database stops it (WHIT-2032). */
final class RefusedStatement extends PDOStatement
{
    private function __construct(private readonly string $words)
    {
    }

    public static function on(PDO $pdo, string $words): void
    {
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [self::class, [$words]]);
    }

    /** @param array<array-key, mixed>|null $params */
    public function execute(?array $params = null): bool
    {
        if (str_contains($this->queryString, $this->words)) {
            throw new PDOException('canceling statement due to statement timeout');
        }

        return parent::execute($params);
    }
}
