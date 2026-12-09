<?php

declare(strict_types=1);

namespace Whity\Core\Report\Feed;

use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Feed\Dataset;
use Whity\Sdk\Feed\Field;

/**
 * A plugin's row-level dataset in the feed (SDK 1.202, WHIT-1554, design
 * section 43 §4.4, DF.4): `Contribute\FeedDatasets` → one entity set named
 * `<plugin namespace>_<Name>`, such as `loyalty_plus_Rewards`.
 *
 * The plugin runs its own query for the key's workspace and the key's person;
 * core has checked the permission, and checks what comes back
 * ({@see MemoryFeedDataset}). The plugin is asked only while it is on in the
 * workspace, and only in that workspace's context.
 */
final class PluginFeedDataset extends MemoryFeedDataset implements FeedDatasetAvailability
{
    /** @var list<FeedColumn>|null */
    private ?array $columns = null;

    /**
     * @param \Closure(int): bool $onIn whether the plugin is on in a workspace
     */
    public function __construct(
        private readonly string $pluginSlug,
        private readonly Dataset $dataset,
        private readonly \Closure $onIn,
    ) {
    }

    /**
     * Why a plugin's dataset cannot be offered, or null when it can.
     *
     * @param list<string> $pluginPermissions the plugin's own
     * @param \Closure(string): bool $isCorePermission
     */
    public static function problem(Dataset $dataset, array $pluginPermissions, \Closure $isCorePermission): ?string
    {
        $name = $dataset->name();
        if (preg_match('/^[A-Z][A-Za-z0-9]{0,59}$/', $name) !== 1) {
            return 'its name is not PascalCase: ' . $name;
        }
        $label = $dataset->label();
        if (trim($label['en']) === '' || trim($label['ar']) === '') {
            return $name . ' has no name in English and Arabic';
        }
        $permission = $dataset->permission();
        if (!in_array($permission, $pluginPermissions, true) && !$isCorePermission($permission)) {
            return $name . ' is gated on ' . $permission . ', which is neither the plugin\'s nor core\'s';
        }
        $seen = [];
        foreach ($dataset->fields() as $field) {
            if ($field->name === 'id' || in_array($field->name, Field::RESERVED, true) || isset($seen[$field->name])) {
                return $name . ' declares ' . $field->name . ', which is core\'s or twice';
            }
            $seen[$field->name] = true;
        }

        return null;
    }

    public function entitySet(): string
    {
        return $this->pluginSlug . '_' . $this->dataset->name();
    }

    public function entityType(): string
    {
        return $this->entitySet();
    }

    public function requiredPermission(): string
    {
        return $this->dataset->permission();
    }

    public function availableIn(int $tenantId): bool
    {
        return ($this->onIn)($tenantId);
    }

    protected function titles(): array
    {
        $label = $this->dataset->label();

        return ['en' => $label['en'], 'ar' => $label['ar']];
    }

    public function feedColumns(): array
    {
        if ($this->columns !== null) {
            return $this->columns;
        }
        $columns = [FeedColumn::key('id', 'Key', 'المفتاح', 'id')];
        foreach ($this->dataset->fields() as $field) {
            $en = $field->label['en'];
            $ar = $field->label['ar'];
            $columns[] = match ($field->type) {
                Field::INT => FeedColumn::int($field->name, $en, $ar, $field->name, $field->filterable),
                Field::DECIMAL => FeedColumn::decimal($field->name, $en, $ar),
                Field::DATE => FeedColumn::date($field->name, $en, $ar, $field->name, $field->filterable),
                Field::DATETIME => FeedColumn::dateTime($field->name, $en, $ar, $field->name, $field->filterable),
                Field::BOOLEAN => FeedColumn::boolean($field->name, $en, $ar, $field->name, $field->filterable),
                default => FeedColumn::string($field->name, $en, $ar, $field->name, $field->filterable),
            };
        }
        $columns[] = FeedColumn::changed('updated_at');
        $columns[] = FeedColumn::deleted();

        return $this->columns = $columns;
    }

    protected function candidates(int $tenantId, int $callerId, callable $hasPermission, FeedQuery $query, int $limit): array
    {
        unset($hasPermission);
        $this->inWorkspace($tenantId);

        return $this->dataset->rows(self::sdkRequest($tenantId, $callerId, $query, $limit));
    }

    public function count(int $tenantId, int $callerId, callable $hasPermission, callable $reachesOu, FeedQuery $query): int
    {
        unset($hasPermission, $reachesOu);
        $this->inWorkspace($tenantId);

        return max(0, $this->dataset->count(self::sdkRequest($tenantId, $callerId, new FeedQuery($query->filters), self::MAX_PAGE, false)));
    }

    /** The plugin is asked only in the key's workspace, while it is on there. */
    private function inWorkspace(int $tenantId): void
    {
        if ($tenantId < 1 || TenantContext::getTenantId() !== $tenantId || !$this->availableIn($tenantId)) {
            throw new \RuntimeException('A plugin\'s feed dataset is read in the workspace of the call, while the plugin is on there');
        }
    }
}
