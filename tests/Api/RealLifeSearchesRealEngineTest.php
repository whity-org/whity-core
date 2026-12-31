<?php

declare(strict_types=1);

namespace Tests\Api;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\RealLifeSearches;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Branch\BranchAccess;
use Whity\Core\Search\CoreSearchSources;
use Whity\Core\Search\SearchContext;
use Whity\Core\Search\SearchService;

/**
 * How often does search find what a person half remembers (WHIT-2300)? It may
 * only get better: raise {@see self::FOUND} with each improvement.
 */
final class RealLifeSearchesRealEngineTest extends TestCase
{
    /** How many of the list are right: 60 found, and 3 where nothing is right. */
    private const FOUND = 71;

    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make();
    }

    public function testTheListIsHalfArabicAndNamesRealRecords(): void
    {
        $records = RealLifeSearches::seed($this->pdo);
        $arabic = 0;
        foreach (RealLifeSearches::SEARCHES as [$typed, $wanted]) {
            $arabic += preg_match('/\p{Arabic}/u', $typed);
            self::assertTrue($wanted === null || isset($records[$wanted]), "{$typed}: no record is called {$wanted}");
        }
        self::assertGreaterThanOrEqual(60, count(RealLifeSearches::SEARCHES));
        self::assertGreaterThanOrEqual(intdiv(count(RealLifeSearches::SEARCHES), 2) - 2, $arabic);
    }

    public function testSearchFindsWhatAPersonHalfRemembers(): void
    {
        $records = RealLifeSearches::seed($this->pdo);
        $service = new SearchService(fn (): array => CoreSearchSources::all($this->pdo, new BranchAccess($this->pdo, static fn (): array => [null]), static fn (): \DateTimeZone => new \DateTimeZone('Asia/Amman')));
        $context = new SearchContext(RealLifeSearches::TENANT, RealLifeSearches::ME, static fn (string $permission): bool => true);

        $missed = [];
        foreach (RealLifeSearches::SEARCHES as [$typed, $wanted]) {
            $hits = array_merge([], ...array_column($service->search($context, $typed, now: new \DateTimeImmutable(RealLifeSearches::NOW)), 'results'));
            usort($hits, static fn (array $a, array $b): int => $a['rank'] <=> $b['rank']);
            $first = array_map(static fn (array $hit): array => [$hit['type'], $hit['id']], array_slice($hits, 0, 5));
            if ($wanted === null ? $first !== [] : !in_array($records[$wanted], $first, true)) {
                $missed[] = $typed;
            }
        }

        $found = count(RealLifeSearches::SEARCHES) - count($missed);
        self::assertGreaterThanOrEqual(self::FOUND, $found, "Not found:\n" . implode("\n", $missed));
        self::assertSame(self::FOUND, $found, "Search finds {$found} now: raise FOUND, so it stays that way.");
    }
}
