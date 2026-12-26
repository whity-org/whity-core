<?php

declare(strict_types=1);

namespace Tests\Database;

use PDO;
use PHPUnit\Framework\TestCase;
use Whity\Database\AfterCommit;

final class AfterCommitTest extends TestCase
{
    private PDO $pdo;
    /** @var list<string> */
    private array $done = [];

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    public function testItWaitsForTheOutermostCommitAndKeepsTheOrder(): void
    {
        $result = AfterCommit::transaction($this->pdo, function (): string {
            $this->note('first');
            AfterCommit::transaction($this->pdo, fn () => $this->note('second'));
            self::assertSame([], $this->done);

            return 'saved';
        });

        self::assertSame('saved', $result);
        self::assertSame(['first', 'second'], $this->done);
    }

    public function testNothingRunsWhenTheWorkFailsAndTheNextOneStartsEmpty(): void
    {
        try {
            AfterCommit::transaction($this->pdo, function (): never {
                $this->note('lost');
                throw new \RuntimeException('no');
            });
        } catch (\RuntimeException) {
        }
        self::assertFalse($this->pdo->inTransaction());

        AfterCommit::transaction($this->pdo, fn () => $this->note('kept'));
        self::assertSame(['kept'], $this->done);
    }

    public function testItRunsAtOnceWhenNobodyHoldsIt(): void
    {
        $this->note('alone');
        self::assertSame(['alone'], $this->done);
    }

    private function note(string $what): void
    {
        AfterCommit::run($this->pdo, function () use ($what): void {
            self::assertFalse($this->pdo->inTransaction());
            $this->done[] = $what;
        });
    }
}
