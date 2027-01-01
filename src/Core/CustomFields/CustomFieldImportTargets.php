<?php

declare(strict_types=1);

namespace Whity\Core\CustomFields;

use Whity\Core\Contacts\Import\ImportTargets;
use Whity\Core\Import\ImportWhy;

/**
 * The workspace's own fields as places a spreadsheet column can go
 * (WHIT-954, `TplImport` "Your field"). Targets are `field:<key>`.
 */
final class CustomFieldImportTargets implements ImportTargets
{
    public const PREFIX = 'field:';

    /**
     * Definitions per tenant, kept for a few seconds so an import of thousands
     * of rows reads them once. Short-lived on purpose: this object lives as
     * long as the worker, and a field added a moment ago must be offered.
     *
     * @var array<int, array{at: float, rows: list<array<string, mixed>>}>
     */
    private array $cache = [];

    /** @var (\Closure(string): bool)|null */
    private static ?\Closure $activePermissionChecker = null;

    /**
     * Run `$fn` with a permission checker for custom field `edit_permission` gates (#2665).
     *
     * @template T
     * @param (\Closure(string): bool)|null $can
     * @param callable(): T $fn
     * @return T
     */
    public static function runWithPermissionChecker(?\Closure $can, callable $fn): mixed
    {
        $prev = self::$activePermissionChecker;
        self::$activePermissionChecker = $can;
        try {
            return $fn();
        } finally {
            self::$activePermissionChecker = $prev;
        }
    }

    public function __construct(
        private readonly CustomFieldService $fields,
        private readonly CustomFieldRepository $repository,
        private readonly string $recordType,
    ) {
    }

    public function targets(int $tenantId): array
    {
        $out = [];
        foreach ($this->definitions($tenantId) as $def) {
            if (!$this->canEdit($def)) {
                continue;
            }
            $out[self::PREFIX . $def['field_key']] = [
                'label' => CustomFieldService::labelText($def),
                'names' => array_values(array_filter([
                    CustomFieldService::labelText($def, 'en'),
                    CustomFieldService::labelText($def, 'ar'),
                    // A plugin's field also matches on its own name: `supplier code` for northwind.supplier_code.
                    str_replace('_', ' ', self::localKey((string) $def['field_key'])),
                ])),
            ];
        }

        return $out;
    }

    public function check(int $tenantId, string $target, string $raw): array
    {
        $def = $this->definition($tenantId, $target);
        if ($def === null) {
            return self::no('own_gone');
        }
        if (!$this->canEdit($def)) {
            return self::no('own_locked');
        }
        $checked = $this->fields->check($tenantId, $def, $raw);

        return isset($checked['error']) ? $checked : ['value' => $checked['value']];
    }

    /** @return array{error: string, why: array<string, int|string>} */
    private static function no(string $code): array
    {
        $no = ImportWhy::skip($code);

        return ['error' => $no['reason'], 'why' => $no['why']];
    }

    public function current(int $tenantId, int $contactId, array $targets): array
    {
        $values = $this->repository->values($tenantId, $this->recordType, [$contactId])[$contactId] ?? [];
        $out = [];
        foreach ($targets as $target) {
            $out[$target] = $values[substr($target, strlen(self::PREFIX))] ?? null;
        }

        return $out;
    }

    public function write(int $tenantId, int $contactId, array $values): void
    {
        $byKey = [];
        foreach ($values as $target => $value) {
            if (str_starts_with($target, self::PREFIX)) {
                $def = $this->definition($tenantId, $target);
                if ($def !== null && !$this->canEdit($def)) {
                    throw new \Whity\Core\Contacts\ContactRejectedException(
                        'You do not have permission to edit ' . CustomFieldService::labelText($def),
                        403,
                        ['field' => $target, 'required' => $def['edit_permission']]
                    );
                }
                $byKey[substr($target, strlen(self::PREFIX))] = $value;
            }
        }
        $this->fields->writeChecked($tenantId, $this->recordType, $contactId, $byKey);
    }

    /** @param array<string, mixed> $def */
    private function canEdit(array $def): bool
    {
        $perm = $def['edit_permission'] ?? null;
        if (!is_string($perm) || $perm === '') {
            return true;
        }
        if (self::$activePermissionChecker === null) {
            // #2665: fail closed when no caller permission checker is active.
            return false;
        }

        return (bool) (self::$activePermissionChecker)($perm);
    }

    /** The key without a plugin's name in front: `supplier_code` for `northwind.supplier_code`. */
    private static function localKey(string $key): string
    {
        $dot = strrpos($key, '.');

        return $dot === false ? $key : substr($key, $dot + 1);
    }

    /** @return array<string, mixed>|null */
    private function definition(int $tenantId, string $target): ?array
    {
        foreach ($this->definitions($tenantId) as $def) {
            if (self::PREFIX . $def['field_key'] === $target) {
                return $def;
            }
        }

        return null;
    }

    /** @return list<array<string, mixed>> */
    private function definitions(int $tenantId): array
    {
        $hit = $this->cache[$tenantId] ?? null;
        if ($hit !== null && microtime(true) - $hit['at'] < 5.0) {
            return $hit['rows'];
        }
        $this->fields->sync($tenantId, $this->recordType);
        $rows = $this->repository->definitions($tenantId, $this->recordType);
        $this->cache = [$tenantId => ['at' => microtime(true), 'rows' => $rows]];

        return $rows;
    }
}
