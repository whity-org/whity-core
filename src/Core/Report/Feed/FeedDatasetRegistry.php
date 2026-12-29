<?php

declare(strict_types=1);

namespace Whity\Core\Report\Feed;

use Whity\Core\Branch\BranchAccess;
use Whity\Core\Container\HostWiredService;
use Whity\Core\Report\BranchedReports;
use Whity\Core\Report\FeedDataset;

/**
 * The feed's entity sets, by name (WHIT-1469, WHIT-1554): core's datasets,
 * the money reports and plugins' `WorkspaceReports` flattened
 * ({@see ReportFeedDataset}), and plugins' row-level datasets through the SDK
 * point `Contribute\FeedDatasets` ({@see PluginFeedDataset}), named under the
 * plugin's namespace (`loyalty_plus_Rewards`).
 *
 * Host-wired: public/index.php and BaseCommand::setupKernel() register the
 * filled instance, so `\Whity\app()` never hands out an empty one.
 */
final class FeedDatasetRegistry implements HostWiredService
{
    /** A core or report entity set: `Invoices`, `ReportSalesByMonth`. */
    public const CORE_NAME = '[A-Z][A-Za-z0-9]*';

    /** A plugin's entity set, under its namespace: `rentals_Leases`. */
    public const PLUGIN_NAME = '[a-z][a-z0-9_]*_[A-Z][A-Za-z0-9]*';

    /**
     * Every name the feed issues, for the routes and the tenant isolation's
     * public paths (WHIT-1581). No parentheses: the router refuses them in a
     * placeholder, and the alternation stays inside its named group.
     */
    public const NAME = self::CORE_NAME . '|' . self::PLUGIN_NAME;

    /** @var array<string, FeedDataset> */
    private array $datasets = [];

    public function register(FeedDataset $dataset): void
    {
        $name = $dataset->entitySet();
        $pattern = '/^' . ($dataset instanceof PluginFeedDataset ? self::PLUGIN_NAME : self::CORE_NAME) . '$/';
        if (preg_match($pattern, $name) !== 1 || strlen($name) > 120) {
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
     * Lists a plugin's row-level datasets (SDK 1.202, WHIT-1554). A plugin
     * adds and never replaces: one with a mistake, or a name already taken, is
     * left out and the rest still register.
     *
     * @param list<mixed>            $datasets   what `getFeedDatasets()` returned
     * @param list<string>           $permissions the plugin's own
     * @param \Closure(string): bool $isCorePermission
     * @param \Closure(int): bool    $onIn       whether the plugin is on in a workspace
     * @return list<string> why each left-out dataset was left out
     */
    public function registerPlugin(string $pluginSlug, array $datasets, array $permissions, \Closure $isCorePermission, \Closure $onIn): array
    {
        $refused = [];
        foreach ($datasets as $dataset) {
            if (!$dataset instanceof \Whity\Sdk\Feed\Dataset) {
                $refused[] = 'not a Feed\\Dataset';
                continue;
            }
            try {
                $problem = PluginFeedDataset::problem($dataset, $permissions, $isCorePermission);
                if ($problem !== null) {
                    $refused[] = $problem;
                    continue;
                }
                $this->register(new PluginFeedDataset($pluginSlug, $dataset, $onIn));
            } catch (\Throwable $e) {
                $refused[] = $e->getMessage();
            }
        }

        return $refused;
    }

    /**
     * The datasets a caller may read now: those whose permission they hold,
     * and, with a workspace, those that are there (a plugin's while it is on).
     *
     * @param callable(string, int|null=): bool $hasPermission
     * @return list<FeedDataset>
     */
    public function readableBy(callable $hasPermission, ?int $tenantId = null): array
    {
        return array_values(array_filter(
            $this->datasets,
            static fn (FeedDataset $d): bool => self::isIn($d, $tenantId) && $hasPermission($d->requiredPermission())
        ));
    }

    /** Whether a dataset is there in a workspace: a plugin's only while it is on. */
    public static function isIn(FeedDataset $dataset, ?int $tenantId): bool
    {
        return $tenantId === null || !$dataset instanceof FeedDatasetAvailability || $dataset->availableIn($tenantId);
    }

    /**
     * Lists the reports of a `WorkspaceReports` as flattened datasets
     * (WHIT-1554, §4.3): core's money reports as `Money<Report>`, a plugin's
     * as `Report<Report>`. A name already taken is left out.
     *
     * @param (\Closure(int, int): bool)|null $branchExists
     * @return list<string> why each left-out report was left out
     */
    public function registerReports(\Whity\Sdk\Contribute\WorkspaceReports $reports, string $prefix, BranchedReports $branched, ?\Closure $branchExists = null): array
    {
        $refused = [];
        try {
            $keys = $reports->keys();
        } catch (\Throwable $e) {
            return ['keys() failed: ' . $e->getMessage()];
        }
        foreach ($keys as $key) {
            try {
                if (preg_match('/^[a-z][a-z0-9_]*$/', $key) !== 1) {
                    throw new \InvalidArgumentException('not a slug');
                }
                $this->register(new ReportFeedDataset($reports, $key, $prefix . ReportFeedDataset::pascal($key), $branched, $branchExists));
            } catch (\Throwable $e) {
                $refused[] = $key . ': ' . $e->getMessage();
            }
        }

        return $refused;
    }

    /**
     * The core datasets of milestones F1 and F3 (design section 43 §4.2, DF.19).
     *
     * @param BranchAccess|null $branches which branches each reader of the money datasets gets; null for an export
     *                                    of the whole workspace, which has no reader
     */
    public static function core(\PDO $pdo, ?BranchAccess $branches = null): self
    {
        $registry = new self();
        $registry->register(new Datasets\InvoicesDataset($pdo, $branches));
        $registry->register(new Datasets\InvoiceLinesDataset($pdo, $branches));
        $registry->register(new Datasets\PaymentsDataset($pdo, $branches));
        $registry->register(new Datasets\ContactsDataset($pdo));
        $registry->register(new Datasets\BranchesDataset($pdo, $branches));
        $registry->register(new Datasets\AccountsDataset($pdo));
        // F3 (WHIT-1554): the rest of section 43 §4.2.
        $registry->register(new Datasets\BillsDataset($pdo, $branches));
        $registry->register(new Datasets\BillLinesDataset($pdo, $branches));
        $registry->register(new Datasets\JournalLinesDataset($pdo, $branches));
        $registry->register(new Datasets\DealsDataset($pdo));
        $registry->register(new Datasets\DealMovesDataset($pdo));
        $registry->register(new Datasets\LeadsDataset($pdo));
        $registry->register(new Datasets\ActivitiesDataset($pdo));
        $registry->register(new Datasets\PipelinesDataset($pdo));
        $registry->register(new Datasets\StagesDataset($pdo));
        $registry->register(new Datasets\BookingsDataset($pdo));
        $registry->register(new Datasets\QuotesDataset($pdo));
        $registry->register(new Datasets\ItemsDataset($pdo));
        $registry->register(new Datasets\StaffDataset($pdo));

        return $registry;
    }
}
