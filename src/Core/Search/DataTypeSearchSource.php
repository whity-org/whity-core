<?php

declare(strict_types=1);

namespace Whity\Core\Search;

use PDO;
use Whity\Core\DataType\DataTypeDefinition;
use Whity\Core\DataType\DataTypeRegistry;
use Whity\Core\DataType\LifecycleAction;

/**
 * A plugin's records, for a data type that opted in with a `search`
 * declaration (WHIT-783, docs/wiki/Plugin-Data-Types.md).
 *
 * Reads only the plugin's own declared table, through identifiers the
 * {@see DataTypeRegistry} already validated, scoped by its declared tenant
 * column and gated by its declared `read` permission. Trashed records are left
 * out, as the data-type list leaves them out.
 */
final class DataTypeSearchSource extends RecordSource
{
    public function __construct(
        PDO $db,
        private readonly DataTypeDefinition $type,
    ) {
        parent::__construct($db);
    }

    /**
     * One source per registered type that opted in, without those of a plugin
     * that is off in the current workspace.
     *
     * @param (\Closure(string): bool)|null $isVisible by plugin name; null counts every plugin as on
     * @return list<SearchSource>
     */
    public static function fromRegistry(PDO $db, DataTypeRegistry $registry, ?\Closure $isVisible = null): array
    {
        $sources = [];
        foreach ($registry->all() as $definition) {
            if ($definition->search() !== null
                && $definition->permissionFor(LifecycleAction::READ) !== null
                && ($isVisible === null || $isVisible($definition->source()))
            ) {
                $sources[] = new self($db, $definition);
            }
        }
        return $sources;
    }

    public function type(): string
    {
        return $this->type->key();
    }

    public function label(): array
    {
        $label = $this->type->label();
        $en    = $label['en'] ?? $this->type->key();
        return ['en' => $en, 'ar' => $label['ar'] ?? $en];
    }

    public function permission(): string
    {
        return (string) $this->type->permissionFor(LifecycleAction::READ);
    }

    protected function records(SearchContext $context): SearchableRecords
    {
        $search   = $this->type->search() ?? throw new \LogicException("{$this->type->key()} did not opt in to search");
        $fields   = ['title' => [$search['title'], SearchableRecords::TITLE]];
        if ($search['subtitle'] !== null) {
            $fields['subtitle'] = [$search['subtitle'], SearchableRecords::SUBTITLE];
        }

        // Plugin-declared table and tenant column, validated by DataTypeRegistry; bound to the caller's tenant here
        $where  = $this->type->tenantColumn() . ' = :tenant_id';
        $params = [':tenant_id' => $context->tenantId];
        $lifecycle = $this->type->lifecycle();
        $trashed   = $lifecycle->trashedState();
        if ($lifecycle->column() !== null && $trashed !== null) {
            $where .= ' AND (' . $lifecycle->column() . ' IS NULL OR ' . $lifecycle->column() . ' <> :trashed)';
            $params[':trashed'] = $trashed;
        }

        $url     = $search['url'];
        $typeKey = $this->type->key();

        return new SearchableRecords(
            $typeKey,
            $this->type->table(),
            $this->type->keyColumn(),
            $fields,
            $where,
            $params,
            static fn (array $row): SearchHit => new SearchHit(
                $typeKey,
                (string) $row['id'],
                (string) ($row['title'] ?? ''),
                isset($row['subtitle']) ? (string) $row['subtitle'] : null,
                is_string($url) ? str_replace('{id}', rawurlencode((string) $row['id']), $url) : null,
            ),
        );
    }
}
