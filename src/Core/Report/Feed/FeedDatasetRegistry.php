<?php

declare(strict_types=1);

namespace Whity\Core\Report\Feed;

use Whity\Core\Container\HostWiredService;
use Whity\Core\Report\FeedDataset;

/**
 * The feed's entity sets, by name (WHIT-1469). Core datasets only in F1–F2;
 * plugin datasets come through the SDK point `FeedDatasets` in F3.
 *
 * Host-wired: public/index.php and BaseCommand::setupKernel() register the
 * filled instance, so `\Whity\app()` never hands out an empty one.
 */
final class FeedDatasetRegistry implements HostWiredService
{
    /** @var array<string, FeedDataset> */
    private array $datasets = [];

    public function register(FeedDataset $dataset): void
    {
        $name = $dataset->entitySet();
        if (preg_match('/^[A-Z][A-Za-z0-9]*$/', $name) !== 1) {
            throw new \InvalidArgumentException('A feed dataset is named in PascalCase: ' . $name);
        }
        if (isset($this->datasets[$name])) {
            throw new \LogicException('The feed dataset ' . $name . ' is already registered');
        }
        $this->datasets[$name] = $dataset;
    }

    public function get(string $name): ?FeedDataset
    {
        return $this->datasets[$name] ?? null;
    }

    /** @return list<FeedDataset> in registration order */
    public function all(): array
    {
        return array_values($this->datasets);
    }

    /**
     * The datasets a caller may read now: those whose permission they hold.
     *
     * @param callable(string, int|null=): bool $hasPermission
     * @return list<FeedDataset>
     */
    public function readableBy(callable $hasPermission): array
    {
        return array_values(array_filter($this->datasets, static fn (FeedDataset $d): bool => $hasPermission($d->requiredPermission())));
    }

    /** The core datasets of milestone F1 (design section 43 §4.2, DF.19). */
    public static function core(\PDO $pdo): self
    {
        $registry = new self();
        $registry->register(new Datasets\InvoicesDataset($pdo));
        $registry->register(new Datasets\InvoiceLinesDataset($pdo));
        $registry->register(new Datasets\PaymentsDataset($pdo));
        $registry->register(new Datasets\ContactsDataset($pdo));
        $registry->register(new Datasets\BranchesDataset($pdo));
        $registry->register(new Datasets\AccountsDataset($pdo));

        return $registry;
    }
}
