<?php

declare(strict_types=1);

namespace Whity\Core\Plugin\Tenant;

use Whity\Core\Plugin\Tenant\Automation\AutomationRunRepository;
use Whity\Sdk\Manifest\PluginManifest;
use Whity\Sdk\Manifest\RecordTypeValidator;

/**
 * What publishing a manifest would change, against the version that is live
 * (Whity Builder, WHIT-764; docs/design/WHITY-BUILDER.md 2.7).
 *
 * Each change is classified by what it does to data the workspace already
 * has, counted from the record store:
 *
 *  - `safe`: nothing existing changes (a new record type, field, state,
 *    screen or automation; anything removed that held no records);
 *  - `data`: existing records stay but need attention (a required field they
 *    don't have; a permission roles will lose), or who may do something, a
 *    rule or what happens to existing records changes (WHIT-2042);
 *  - `destructive`: existing values stop being served (a record type, field
 *    or state removed while records use it; a field's type changed under its
 *    values).
 *
 * The plan's `level` is its worst change. Publishing a destructive plan has
 * to be confirmed. Nothing is deleted from the store either way: a rollback
 * serves the values again.
 *
 * NOTHING THAT DIFFERS IS LEFT OUT (WHIT-2042). What has no line of its own is
 * named by one last line ({@see self::others()}), a manifest section added to
 * the format later included. A new plugin's parts are listed one by one.
 *
 * @phpstan-type Change array{effect: string, change: string, path: string, records?: int, message: string, messageAr: string}
 */
final class ManifestImpact
{
    public const SAFE = 'safe';
    public const DATA = 'data';
    public const DESTRUCTIVE = 'destructive';

    private const RANK = [self::SAFE => 0, self::DATA => 1, self::DESTRUCTIVE => 2];

    private const ACTIONS_AR = ['read' => 'قراءة', 'create' => 'إضافة', 'edit' => 'تعديل', 'delete' => 'حذف'];

    /** What a field declares besides its type, `required`, `options` and label, in words. */
    private const FIELD_PARTS = [
        'min' => ['smallest value', 'أصغر قيمة'],
        'max' => ['largest value', 'أكبر قيمة'],
        'maxLength' => ['longest text', 'أطول نص'],
        'currency' => ['currency', 'العملة'],
        'record' => ['linked record type', 'نوع السجل المرتبط'],
        'computed' => ['calculation', 'طريقة الحساب'],
        'default' => ['starting value', 'القيمة الأولية'],
        'lockedWhen' => ['condition that locks it', 'شرط قفله'],
    ];

    /** The sections the last line can name, in words. One not listed here is named by its key. */
    private const SECTIONS = [
        'plugin' => ['its name and description', 'اسمها ووصفها'],
        'requires' => ['the versions it needs', 'الإصدارات التي تحتاجها'],
        'permissions' => ['names of permissions', 'أسماء الصلاحيات'],
        'roles' => ['names of roles', 'أسماء الأدوار'],
        'records' => ['names and order in record types', 'الأسماء والترتيب في أنواع السجلات'],
        'screens' => ['the order of screens', 'ترتيب الشاشات'],
        'tests' => ['its tests', 'تجاربها'],
        'documents' => ['document templates and blocks', 'قوالب المستندات وعناصرها'],
        'notifications' => ['notifications', 'الإشعارات'],
        'themes' => ['themes', 'السمات'],
        'skins' => ['skins', 'المظاهر'],
        'agentPresets' => ['agents and what they may do', 'المساعدون وما يُسمح لهم به'],
        'homeCard' => ['the home card', 'بطاقة الصفحة الرئيسية'],
        'dashboard' => ['the dashboard', 'لوحة المعلومات'],
        'dataTypes' => ['data types', 'أنواع البيانات'],
        'onboarding' => ['the guided setup', 'الإعداد الموجّه'],
        'contactFields' => ['contact fields', 'حقول جهات الاتصال'],
        'workspaceTemplates' => ['workspace templates', 'قوالب مساحات العمل'],
        'workspaceTemplateExtensions' => ['additions to workspace templates', 'إضافات إلى قوالب مساحات العمل'],
        'settings' => ['settings', 'الإعدادات'],
        'jobs' => ['background jobs', 'الأعمال في الخلفية'],
        'limits' => ['limits', 'الحدود'],
        'tables' => ['tables', 'الجداول'],
    ];

    /** Sections that only say or show something: a difference in them is safe. */
    private const SAFE_SECTIONS = ['plugin', 'requires', 'permissions', 'roles', 'records', 'screens', 'tests', 'documents', 'notifications', 'themes', 'skins'];

    /** Sections that say who may see or do something. */
    private const ACCESS_SECTIONS = ['agentPresets', 'homeCard', 'dashboard', 'dataTypes', 'onboarding', 'contactFields', 'workspaceTemplates', 'workspaceTemplateExtensions'];

    public function __construct(private readonly TenantRecordRepository $records)
    {
    }

    /**
     * @return array{
     *   plugin: string,
     *   from: ?string,
     *   to: string,
     *   level: string,
     *   changes: list<Change>
     * }
     */
    public function plan(int $tenantId, ?PluginManifest $live, PluginManifest $draft): array
    {
        $changes = [];
        $plugin = $draft->name();
        $counts = [];

        if ($live === null) {
            $changes[] = self::change(self::SAFE, 'new_plugin', 'plugin', 'A new plugin', 'إضافة جديدة');
        } else {
            $counts = $this->records->countByType($tenantId, $plugin);
        }
        $this->records($tenantId, $plugin, $live, $draft, $counts, $changes);
        self::permissionNames($live?->permissions() ?? [], $draft->permissions(), $changes);
        self::roles($live, $draft, $changes);
        self::automations($live, $draft, $changes);
        self::screens($live, $draft, $changes);
        self::others($live, $draft, $changes);

        $level = self::SAFE;
        foreach ($changes as $change) {
            if (self::RANK[$change['effect']] > self::RANK[$level]) {
                $level = $change['effect'];
            }
        }

        return [
            'plugin' => $plugin,
            'from' => $live?->version(),
            'to' => $draft->version(),
            'level' => $level,
            'changes' => $changes,
        ];
    }

    /**
     * @param array<string, int> $counts
     * @param list<Change> $changes
     */
    private function records(int $tenantId, string $plugin, ?PluginManifest $live, PluginManifest $draft, array $counts, array &$changes): void
    {
        $before = $live?->records() ?? [];
        $after = $draft->records();
        foreach (array_diff_key($after, $before) as $type => $decl) {
            $en = $ar = [];
            foreach (RecordTypeValidator::ACTIONS as $action) {
                $en[] = $action . ': ' . self::permission($draft, $decl['permissions'][$action] ?? null, 'en');
                $ar[] = self::ACTIONS_AR[$action] . ': ' . self::permission($draft, $decl['permissions'][$action] ?? null, 'ar');
            }
            $changes[] = self::change(
                self::SAFE,
                'record_type_added',
                "records.{$type}",
                "New record type \"{$type}\" with: " . implode(', ', array_keys($decl['fields'] ?? [])) . '. Who may ' . implode('; ', $en),
                "نوع سجل جديد \"{$type}\" فيه: " . implode('، ', array_keys($decl['fields'] ?? [])) . '. من يمكنه ' . implode('؛ ', $ar),
            );
            self::moves((string) $type, null, $decl, $live, $draft, $changes);
            self::rules((string) $type, null, $decl, $changes);
        }
        foreach (array_diff_key($before, $after) as $type => $_) {
            $n = $counts[$type] ?? 0;
            $changes[] = self::change(
                $n > 0 ? self::DESTRUCTIVE : self::SAFE,
                'record_type_removed',
                "records.{$type}",
                "Record type \"{$type}\" is removed; its {$n} records are no longer served",
                "يُزال نوع السجل \"{$type}\"؛ لن تُعرض سجلاته ({$n})",
                $n,
            );
        }

        foreach (array_intersect_key($after, $before) as $type => $decl) {
            $n = $counts[$type] ?? 0;
            /** @var array<string, array<string, mixed>> $old */
            $old = $before[$type]['fields'] ?? [];
            /** @var array<string, array<string, mixed>> $new */
            $new = $decl['fields'] ?? [];

            foreach (RecordTypeValidator::ACTIONS as $action) {
                $was = $before[$type]['permissions'][$action] ?? null;
                $is = $decl['permissions'][$action] ?? null;
                if ($was !== $is) {
                    $changes[] = self::change(
                        self::DATA,
                        'record_access',
                        "records.{$type}.permissions.{$action}",
                        "Who may {$action} \"{$type}\" records changes from " . self::permission($live, $was, 'en') . ' to ' . self::permission($draft, $is, 'en'),
                        'يتغير من يمكنه ' . self::ACTIONS_AR[$action] . " سجلات \"{$type}\" من " . self::permission($live, $was, 'ar') . ' إلى ' . self::permission($draft, $is, 'ar'),
                    );
                }
            }

            foreach (array_diff_key($new, $old) as $field => $spec) {
                $required = ($spec['required'] ?? false) === true && !isset($spec['default']);
                $changes[] = $required && $n > 0
                    ? self::change(self::DATA, 'field_added', "records.{$type}.fields.{$field}", "Required field \"{$field}\" is added; {$n} existing records don't have it yet", "يُضاف الحقل الإلزامي \"{$field}\"؛ لا يحمله {$n} من السجلات الحالية بعد", $n)
                    : self::change(self::SAFE, 'field_added', "records.{$type}.fields.{$field}", "New field \"{$field}\"", "حقل جديد \"{$field}\"");
            }
            foreach (array_diff_key($old, $new) as $field => $_) {
                $values = $n > 0 ? $this->records->countWithValue($tenantId, $plugin, $type, (string) $field) : 0;
                $changes[] = self::change(
                    $values > 0 ? self::DESTRUCTIVE : self::SAFE,
                    'field_removed',
                    "records.{$type}.fields.{$field}",
                    "Field \"{$field}\" is removed; {$values} records have a value in it",
                    "يُزال الحقل \"{$field}\"؛ {$values} من السجلات فيها قيمة له",
                    $values,
                );
            }
            foreach (array_intersect_key($new, $old) as $field => $spec) {
                if (($spec['type'] ?? null) !== ($old[$field]['type'] ?? null)) {
                    $values = $n > 0 ? $this->records->countWithValue($tenantId, $plugin, $type, (string) $field) : 0;
                    $changes[] = self::change(
                        $values > 0 ? self::DESTRUCTIVE : self::SAFE,
                        'field_type_changed',
                        "records.{$type}.fields.{$field}",
                        "Field \"{$field}\" changes type; {$values} existing values may no longer fit",
                        "يتغير نوع الحقل \"{$field}\"؛ قد لا تناسبه {$values} من القيم الحالية",
                        $values,
                    );
                }
                $wasRequired = ($old[$field]['required'] ?? false) === true;
                $isRequired = ($spec['required'] ?? false) === true;
                if ($isRequired && !$wasRequired) {
                    $without = $n > 0 ? $n - $this->records->countWithValue($tenantId, $plugin, $type, (string) $field) : 0;
                    $changes[] = self::change(
                        $without > 0 ? self::DATA : self::SAFE,
                        'field_required',
                        "records.{$type}.fields.{$field}.required",
                        "Field \"{$field}\" becomes required; {$without} existing records don't have it yet",
                        "يصبح الحقل \"{$field}\" إلزامياً؛ لا يحمله {$without} من السجلات الحالية بعد",
                        $without,
                    );
                } elseif ($wasRequired && !$isRequired) {
                    $changes[] = self::change(self::SAFE, 'field_optional', "records.{$type}.fields.{$field}.required", "Field \"{$field}\" is no longer required", "لم يعد الحقل \"{$field}\" إلزامياً");
                }
                self::fieldParts((string) $type, (string) $field, $old[$field], $spec, $changes);
            }

            $oldStates = self::states($before[$type]);
            $newStates = self::states($decl);
            $inState = $n > 0 && $oldStates !== [] ? $this->records->countByState($tenantId, $plugin, $type) : [];
            foreach (array_diff($oldStates, $newStates) as $state) {
                $m = $inState[$state] ?? 0;
                $changes[] = self::change(
                    $m > 0 ? self::DESTRUCTIVE : self::SAFE,
                    'state_removed',
                    "records.{$type}.lifecycle.{$state}",
                    "State \"{$state}\" is removed; {$m} records are in it",
                    "تُزال الحالة \"{$state}\"؛ {$m} من السجلات فيها",
                    $m,
                );
            }
            foreach (array_diff($newStates, $oldStates) as $state) {
                $changes[] = self::change(self::SAFE, 'state_added', "records.{$type}.lifecycle.{$state}", "New state \"{$state}\"", "حالة جديدة \"{$state}\"");
            }
            $was = $before[$type]['lifecycle']['initial'] ?? null;
            $is = $decl['lifecycle']['initial'] ?? null;
            if (is_string($is) && $is !== $was) {
                $changes[] = self::change(
                    self::DATA,
                    'initial_state_changed',
                    "records.{$type}.lifecycle.initial",
                    "New \"{$type}\" records start in state \"{$is}\"" . (is_string($was) ? ", not \"{$was}\"" : ''),
                    "تبدأ سجلات \"{$type}\" الجديدة في الحالة \"{$is}\"" . (is_string($was) ? " بدلاً من \"{$was}\"" : ''),
                );
            }
            self::moves((string) $type, $before[$type], $decl, $live, $draft, $changes);
            self::rules((string) $type, $before[$type], $decl, $changes);
        }
    }

    /**
     * A field's options and limits.
     *
     * @param array<string, mixed> $old
     * @param array<string, mixed> $new
     * @param list<Change> $changes
     */
    private static function fieldParts(string $type, string $field, array $old, array $new, array &$changes): void
    {
        $path = "records.{$type}.fields.{$field}";
        $was = array_keys(self::by('value', $old['options'] ?? null));
        $is = array_keys(self::by('value', $new['options'] ?? null));
        $added = array_diff($is, $was);
        $removed = array_diff($was, $is);
        if ($added !== []) {
            $changes[] = self::change(self::SAFE, 'field_options_added', "{$path}.options", "Field \"{$field}\" also offers: " . implode(', ', $added), "يعرض الحقل \"{$field}\" أيضاً: " . implode('، ', $added));
        }
        if ($removed !== []) {
            $changes[] = self::change(self::DATA, 'field_options_removed', "{$path}.options", "Field \"{$field}\" no longer offers: " . implode(', ', $removed), "لم يعد الحقل \"{$field}\" يعرض: " . implode('، ', $removed));
        }
        foreach (self::FIELD_PARTS as $key => [$en, $ar]) {
            $a = $old[$key] ?? null;
            $b = $new[$key] ?? null;
            if (self::same($a, $b)) {
                continue;
            }
            // An expression is too long for a line; a plain value is shown.
            $plain = !is_array($a) && !is_array($b);
            $changes[] = self::change(
                self::DATA,
                'field_changed',
                "{$path}.{$key}",
                "Field \"{$field}\" changes its {$en}" . ($plain ? ' from ' . self::value($a, 'none') . ' to ' . self::value($b, 'none') : ''),
                "يتغير في الحقل \"{$field}\": {$ar}" . ($plain ? ' من ' . self::value($a, 'لا شيء') . ' إلى ' . self::value($b, 'لا شيء') : ''),
            );
        }
    }

    /**
     * How a record goes from state to state, and who may do it.
     *
     * @param array<string, mixed>|null $before The live record type; null when it is new.
     * @param array<string, mixed> $after
     * @param list<Change> $changes
     */
    private static function moves(string $type, ?array $before, array $after, ?PluginManifest $live, PluginManifest $draft, array &$changes): void
    {
        /** @var array<string, array<string, mixed>> $old */
        $old = $before['lifecycle']['moves'] ?? [];
        /** @var array<string, array<string, mixed>> $new */
        $new = $after['lifecycle']['moves'] ?? [];
        foreach ($new as $name => $move) {
            $path = "records.{$type}.lifecycle.moves.{$name}";
            $was = $old[$name] ?? null;
            if ($was === null) {
                $changes[] = self::change(
                    $before === null ? self::SAFE : self::DATA,
                    'move_added',
                    $path,
                    "New move \"{$name}\" on \"{$type}\", " . self::way($move, 'en') . ', for ' . self::permission($draft, $move['permission'] ?? null, 'en'),
                    "نقل جديد \"{$name}\" على \"{$type}\"، " . self::way($move, 'ar') . '، لمن لديه ' . self::permission($draft, $move['permission'] ?? null, 'ar'),
                );
                continue;
            }
            if (($was['permission'] ?? null) !== ($move['permission'] ?? null)) {
                $changes[] = self::change(
                    self::DATA,
                    'move_access',
                    "{$path}.permission",
                    "Who may make the move \"{$name}\" on \"{$type}\" changes from " . self::permission($live, $was['permission'] ?? null, 'en') . ' to ' . self::permission($draft, $move['permission'] ?? null, 'en'),
                    "يتغير من يمكنه تنفيذ النقل \"{$name}\" على \"{$type}\" من " . self::permission($live, $was['permission'] ?? null, 'ar') . ' إلى ' . self::permission($draft, $move['permission'] ?? null, 'ar'),
                );
            }
            if (self::way($was, 'en') !== self::way($move, 'en')) {
                $changes[] = self::change(
                    self::DATA,
                    'move_changed',
                    $path,
                    "Move \"{$name}\" on \"{$type}\" now goes " . self::way($move, 'en') . '; before, ' . self::way($was, 'en'),
                    "أصبح النقل \"{$name}\" على \"{$type}\" " . self::way($move, 'ar') . '؛ وكان ' . self::way($was, 'ar'),
                );
            }
        }
        foreach (array_diff_key($old, $new) as $name => $_) {
            $changes[] = self::change(self::DATA, 'move_removed', "records.{$type}.lifecycle.moves.{$name}", "Move \"{$name}\" on \"{$type}\" is removed", "يُزال النقل \"{$name}\" على \"{$type}\"");
        }
    }

    /**
     * The rules that refuse a write, named by the message a person gets.
     *
     * @param array<string, mixed>|null $before The live record type; null when it is new.
     * @param array<string, mixed> $after
     * @param list<Change> $changes
     */
    private static function rules(string $type, ?array $before, array $after, array &$changes): void
    {
        /** @var list<array<string, mixed>> $old */
        $old = $before['rules'] ?? [];
        /** @var list<array<string, mixed>> $new */
        $new = $after['rules'] ?? [];
        $was = array_map(AutomationRunRepository::hash(...), $old);
        $is = array_map(AutomationRunRepository::hash(...), $new);
        if ($was === $is) {
            return;
        }
        $path = "records.{$type}.rules";
        $added = array_diff_key($new, array_intersect($is, $was));
        $removed = array_diff_key($old, array_intersect($was, $is));
        if ($added === [] && $removed === []) {
            $changes[] = self::change(self::SAFE, 'rules_order', $path, "The rules on \"{$type}\" are listed differently", "يختلف سرد القواعد على \"{$type}\"");
            return;
        }
        foreach ($added as $rule) {
            $en = (string) ($rule['message']['en'] ?? '');
            $ar = (string) ($rule['message']['ar'] ?? $en);
            foreach ($removed as $i => $gone) {
                if (($gone['message']['en'] ?? null) === $en) {
                    unset($removed[$i]);
                    $changes[] = self::change(self::DATA, 'rule_changed', $path, "A rule on \"{$type}\" changes when it refuses: \"{$en}\"", "تتغير حالات الرفض في قاعدة على \"{$type}\": \"{$ar}\"");
                    continue 2;
                }
            }
            $changes[] = self::change($before === null ? self::SAFE : self::DATA, 'rule_added', $path, "New rule on \"{$type}\": \"{$en}\"", "قاعدة جديدة على \"{$type}\": \"{$ar}\"");
        }
        foreach ($removed as $rule) {
            $en = (string) ($rule['message']['en'] ?? '');
            $ar = (string) ($rule['message']['ar'] ?? $en);
            $changes[] = self::change(self::DATA, 'rule_removed', $path, "A rule on \"{$type}\" is removed: \"{$en}\"", "تُزال قاعدة على \"{$type}\": \"{$ar}\"");
        }
    }

    /**
     * The roles the plugin suggests, and what each may do. Publishing only
     * adds to a role that exists: what it no longer lists stays until a
     * person takes it away.
     *
     * @param list<Change> $changes
     */
    private static function roles(?PluginManifest $live, PluginManifest $draft, array &$changes): void
    {
        $before = $live?->roles() ?? [];
        $after = $draft->roles();
        $had = $live?->rolePermissions() ?? [];
        $has = $draft->rolePermissions();
        foreach ($after as $name => $role) {
            $parent = $role['parent'] ?? null;
            $private = $role['private'] ?? false;
            $was = $before[$name] ?? null;
            if ($was === null) {
                $changes[] = self::change(
                    $live === null ? self::SAFE : self::DATA,
                    'role_added',
                    "roles.{$name}",
                    "New role \"{$name}\" may: " . self::permissions($draft, $has[$name] ?? [], 'en') . ($parent !== null ? "; and all that role \"{$parent}\" may" : '') . ($private ? '; it is private' : ''),
                    "دور جديد \"{$name}\" يمكنه: " . self::permissions($draft, $has[$name] ?? [], 'ar') . ($parent !== null ? "؛ وكل ما يمكن للدور \"{$parent}\"" : '') . ($private ? '؛ وهو خاص' : ''),
                );
                continue;
            }
            $added = array_values(array_diff($has[$name] ?? [], $had[$name] ?? []));
            $removed = array_values(array_diff($had[$name] ?? [], $has[$name] ?? []));
            if ($added !== []) {
                $changes[] = self::change(self::DATA, 'role_access', "roles.{$name}.permissions", "Role \"{$name}\" may now also: " . self::permissions($draft, $added, 'en'), "يمكن للدور \"{$name}\" الآن أيضاً: " . self::permissions($draft, $added, 'ar'));
            }
            if ($removed !== []) {
                $changes[] = self::change(
                    self::DATA,
                    'role_access',
                    "roles.{$name}.permissions",
                    "Role \"{$name}\" is no longer given: " . self::permissions($live, $removed, 'en') . '. Where it has it, it keeps it until somebody takes it away',
                    "لم يعد الدور \"{$name}\" يُمنح: " . self::permissions($live, $removed, 'ar') . '. وحيث مُنح يبقى له حتى يسحبه أحد',
                );
            }
            $wasParent = $was['parent'] ?? null;
            if ($parent !== $wasParent) {
                $changes[] = self::change(
                    self::DATA,
                    'role_access',
                    "roles.{$name}.parent",
                    "Role \"{$name}\" builds on " . ($parent === null ? 'no other role' : "role \"{$parent}\"") . ', not on ' . ($wasParent === null ? 'none' : "role \"{$wasParent}\"") . ', where it is made new',
                    "يُبنى الدور \"{$name}\" على " . ($parent === null ? 'لا دور آخر' : "الدور \"{$parent}\"") . ' بدلاً من ' . ($wasParent === null ? 'لا دور' : "الدور \"{$wasParent}\"") . '، حيث يُنشأ من جديد',
                );
            }
            if ($private !== ($was['private'] ?? false)) {
                $changes[] = $private
                    ? self::change(self::DATA, 'role_access', "roles.{$name}.private", "Role \"{$name}\" becomes private", "يصبح الدور \"{$name}\" خاصاً")
                    : self::change(self::DATA, 'role_access', "roles.{$name}.private", "Role \"{$name}\" is no longer private", "لم يعد الدور \"{$name}\" خاصاً");
            }
        }
        foreach (array_diff_key($before, $after) as $name => $_) {
            $changes[] = self::change(self::SAFE, 'role_removed', "roles.{$name}", "Role \"{$name}\" is no longer part of the plugin; people who have it keep it", "لم يعد الدور \"{$name}\" جزءاً من الإضافة؛ ومن لديه الدور يبقى له");
        }
    }

    /**
     * What the plugin does by itself, step by step. One that fills in or moves
     * records people already have is not safe.
     *
     * @param list<Change> $changes
     */
    private static function automations(?PluginManifest $live, PluginManifest $draft, array &$changes): void
    {
        $before = $live?->automations() ?? [];
        foreach ($draft->automations() as $name => $automation) {
            $path = "automations.{$name}";
            $does = self::does($automation);
            $was = $before[$name] ?? null;
            if ($was === null) {
                $changes[] = self::change(
                    $live !== null && self::touchesRecords($automation) ? self::DATA : self::SAFE,
                    'automation_added',
                    $path,
                    "Automation \"{$name}\" is added. {$does['en']}",
                    "تُضاف الأتمتة \"{$name}\". {$does['ar']}",
                );
            } elseif (!self::same($was, $automation)) {
                $alike = self::does($was) === $does;
                $changes[] = self::change(
                    self::touchesRecords($was) || self::touchesRecords($automation) ? self::DATA : self::SAFE,
                    'automation_changed',
                    $path,
                    "Automation \"{$name}\" changes. {$does['en']}" . ($alike ? '. Its condition, values or texts are different' : ''),
                    "تتغير الأتمتة \"{$name}\". {$does['ar']}" . ($alike ? '. ويختلف شرطها أو قيمها أو نصوصها' : ''),
                );
            }
        }
        foreach (array_diff_key($before, $draft->automations()) as $name => $_) {
            $changes[] = self::change(self::SAFE, 'automation_removed', "automations.{$name}", "Automation \"{$name}\" is removed", "تُزال الأتمتة \"{$name}\"");
        }
    }

    /** @param array<string, mixed> $automation */
    private static function touchesRecords(array $automation): bool
    {
        foreach ($automation['steps'] ?? [] as $step) {
            if (isset($step['set_fields']) || isset($step['move'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * When an automation runs and what it does, in words.
     *
     * @param array<string, mixed> $automation
     * @return array{en: string, ar: string}
     */
    private static function does(array $automation): array
    {
        [$type, $event, $detail] = explode('.', (string) ($automation['on'] ?? ''), 3) + ['', '', ''];
        [$en, $ar] = match (true) {
            $event === 'created' => ["When a \"{$type}\" record is added", "عند إضافة سجل \"{$type}\""],
            $event === 'moved' && $detail !== '' => ["When a \"{$type}\" record moves to \"{$detail}\"", "عند نقل سجل \"{$type}\" إلى \"{$detail}\""],
            $event === 'moved' => ["When a \"{$type}\" record moves", "عند نقل سجل \"{$type}\""],
            $detail !== '' => ["When \"{$detail}\" of a \"{$type}\" record changes", "عند تغيّر \"{$detail}\" في سجل \"{$type}\""],
            default => ["When a \"{$type}\" record changes", "عند تغيّر سجل \"{$type}\""],
        };
        if (array_key_exists('when', $automation)) {
            $en .= ' and its condition holds';
            $ar .= ' وتحقق شرطها';
        }
        $stepsEn = $stepsAr = [];
        foreach ($automation['steps'] ?? [] as $step) {
            $kind = (string) array_key_first($step);
            $args = $step[$kind];
            [$stepsEn[], $stepsAr[]] = match ($kind) {
                'set_fields' => ['sets ' . implode(', ', array_keys($args['values'] ?? [])), 'تضبط ' . implode('، ', array_keys($args['values'] ?? []))],
                'create_record' => ["adds a \"{$args['type']}\" record", "تضيف سجل \"{$args['type']}\""],
                'move' => ["makes the move \"{$args['move']}\"", "تنفّذ النقل \"{$args['move']}\""],
                'notify' => isset($args['role'])
                    ? ["notifies role \"{$args['role']}\"", "تُشعر الدور \"{$args['role']}\""]
                    : ["notifies the person in \"{$args['person']}\"", "تُشعر الشخص في \"{$args['person']}\""],
                'issue_document' => ["issues a document from \"{$args['slot']}\"", "تصدر مستنداً من \"{$args['slot']}\""],
                default => [$kind, $kind], // a step a later SDK adds is at least named
            };
        }

        return ['en' => $en . ', it ' . implode(', ', $stepsEn), 'ar' => $ar . ': ' . implode('، ', $stepsAr)];
    }

    /** @param list<Change> $changes */
    private static function screens(?PluginManifest $live, PluginManifest $draft, array &$changes): void
    {
        $before = self::by('id', $live?->toArray()['screens'] ?? null);
        $after = self::by('id', $draft->toArray()['screens'] ?? null);
        foreach ($after as $id => $screen) {
            $was = $before[$id] ?? null;
            if ($was === null) {
                $changes[] = self::change(self::SAFE, 'screen_added', "screens.{$id}", "Screen \"{$id}\" is added, for " . self::permission($draft, $screen['permission'] ?? null, 'en'), "تُضاف الشاشة \"{$id}\"، لمن لديه " . self::permission($draft, $screen['permission'] ?? null, 'ar'));
                continue;
            }
            if (($was['permission'] ?? null) !== ($screen['permission'] ?? null)) {
                $changes[] = self::change(
                    self::DATA,
                    'screen_access',
                    "screens.{$id}.permission",
                    "Who may open the screen \"{$id}\" changes from " . self::permission($live, $was['permission'] ?? null, 'en') . ' to ' . self::permission($draft, $screen['permission'] ?? null, 'en'),
                    "يتغير من يمكنه فتح الشاشة \"{$id}\" من " . self::permission($live, $was['permission'] ?? null, 'ar') . ' إلى ' . self::permission($draft, $screen['permission'] ?? null, 'ar'),
                );
            }
            unset($was['permission'], $screen['permission']);
            if (!self::same($was, $screen)) {
                $changes[] = self::change(self::SAFE, 'screen_changed', "screens.{$id}", "Screen \"{$id}\" looks different", "يتغير شكل الشاشة \"{$id}\"");
            }
        }
        foreach (array_diff_key($before, $after) as $id => $_) {
            $changes[] = self::change(self::SAFE, 'screen_removed', "screens.{$id}", "Screen \"{$id}\" is removed", "تُزال الشاشة \"{$id}\"");
        }
    }

    /**
     * One line for everything else that differs, so no difference goes
     * unsaid. Every section of the manifest is compared, known here or not,
     * without the parts that got a line of their own.
     *
     * @param list<Change> $changes
     */
    private static function others(?PluginManifest $live, PluginManifest $draft, array &$changes): void
    {
        $before = $live?->toArray() ?? [];
        $after = $draft->toArray();
        // A new plugin's name is the plan's title, and its tests are shown on their own.
        $skip = $live === null ? ['manifest', 'plugin', 'requires', 'tests', 'automations'] : ['manifest', 'automations'];
        $sections = [];
        foreach (array_keys($before + $after) as $section) {
            if (in_array($section, $skip, true)) {
                continue;
            }
            $a = $before[$section] ?? [];
            $b = $after[$section] ?? [];
            if (!self::same(self::unnamed($section, $a, $b), self::unnamed($section, $b, $a))) {
                $sections[] = $section;
            }
        }
        if ($sections === []) {
            return;
        }
        $en = implode(', ', array_map(static fn (string $s): string => self::SECTIONS[$s][0] ?? $s, $sections));
        $ar = implode('، ', array_map(static fn (string $s): string => self::SECTIONS[$s][1] ?? $s, $sections));
        if ($live === null) {
            $changes[] = self::change(self::SAFE, 'other_added', 'other', "It also brings: {$en}", "وتجلب أيضاً: {$ar}");
            return;
        }
        $changes[] = self::change(
            array_diff($sections, self::SAFE_SECTIONS) === [] ? self::SAFE : self::DATA,
            array_intersect($sections, self::ACCESS_SECTIONS) === [] ? 'other_changed' : 'other_access',
            'other',
            "Also changes: {$en}",
            "ويتغير أيضاً: {$ar}",
        );
    }

    /**
     * What is left of one side's section without the parts that have a line of
     * their own and those the other side doesn't have.
     */
    private static function unnamed(string $section, mixed $mine, mixed $theirs): mixed
    {
        if (!is_array($mine) || !is_array($theirs)) {
            return $mine;
        }
        switch ($section) {
            case 'plugin':
                unset($mine['version']);

                return $mine;
            case 'permissions':
                return array_intersect_key(self::by('slug', $mine), self::by('slug', $theirs));
            case 'screens':
                return array_keys(array_intersect_key(self::by('id', $mine), self::by('id', $theirs)));
            case 'roles':
                return array_map(static fn (array $role): array => self::without($role, ['parent', 'permissions', 'private']), array_intersect_key($mine, $theirs));
            case 'records':
                $left = [];
                foreach (array_intersect_key($mine, $theirs) as $type => $decl) {
                    $other = $theirs[$type];
                    $fields = $moves = [];
                    foreach (array_intersect_key($decl['fields'] ?? [], $other['fields'] ?? []) as $field => $spec) {
                        $fields[$field] = [
                            self::without($spec, ['type', 'required', 'options', ...array_keys(self::FIELD_PARTS)]),
                            self::shared('value', $spec['options'] ?? null, $other['fields'][$field]['options'] ?? null),
                        ];
                    }
                    foreach (array_intersect_key($decl['lifecycle']['moves'] ?? [], $other['lifecycle']['moves'] ?? []) as $move => $spec) {
                        $moves[$move] = self::without($spec, ['from', 'to', 'permission']);
                    }
                    $left[$type] = [
                        self::without($decl, ['fields', 'lifecycle', 'permissions', 'rules']),
                        self::without($decl['lifecycle'] ?? [], ['states', 'initial', 'moves']),
                        self::shared('key', $decl['lifecycle']['states'] ?? null, $other['lifecycle']['states'] ?? null),
                        $fields,
                        $moves,
                    ];
                }

                return $left;
        }

        return $mine;
    }

    /**
     * The entries both lists have, in this one's order.
     *
     * @return list<array<string, mixed>>
     */
    private static function shared(string $key, mixed $mine, mixed $theirs): array
    {
        return array_values(array_intersect_key(self::by($key, $mine), self::by($key, $theirs)));
    }

    /**
     * @param array<string, mixed> $part
     * @param list<string> $keys
     * @return array<string, mixed>
     */
    private static function without(array $part, array $keys): array
    {
        return array_diff_key($part, array_flip($keys));
    }

    /**
     * The permissions roles can be given.
     *
     * @param list<string> $before
     * @param list<string> $after
     * @param list<Change> $changes
     */
    private static function permissionNames(array $before, array $after, array &$changes): void
    {
        foreach (array_diff($after, $before) as $name) {
            $changes[] = self::change(self::SAFE, 'permission_added', "permissions.{$name}", "Permission \"{$name}\" is added", "تُضاف الصلاحية \"{$name}\"");
        }
        foreach (array_diff($before, $after) as $name) {
            $changes[] = self::change(self::DATA, 'permission_removed', "permissions.{$name}", "Permission \"{$name}\" is removed", "تُزال الصلاحية \"{$name}\"");
        }
    }

    /** Whether two parts of a manifest say the same; the order of an object's keys isn't meaning. */
    private static function same(mixed $a, mixed $b): bool
    {
        return AutomationRunRepository::hash(['part' => $a]) === AutomationRunRepository::hash(['part' => $b]);
    }

    /** A permission as people know it, with its slug: the plugin writes the name itself. */
    private static function permission(?PluginManifest $manifest, mixed $slug, string $lang): string
    {
        if (!is_string($slug) || $slug === '') {
            return $lang === 'ar' ? 'لا أحد' : 'nobody';
        }
        $label = $manifest?->permissionLabels()[$slug] ?? null;

        return $label === null ? "\"{$slug}\"" : '"' . ($lang === 'ar' ? $label['ar'] : $label['en']) . "\" ({$slug})";
    }

    /** @param list<string> $slugs */
    private static function permissions(?PluginManifest $manifest, array $slugs, string $lang): string
    {
        if ($slugs === []) {
            return $lang === 'ar' ? 'لا شيء' : 'nothing';
        }

        return implode($lang === 'ar' ? '، ' : ', ', array_map(static fn (string $slug): string => self::permission($manifest, $slug, $lang), $slugs));
    }

    /**
     * From where to where a move goes, in words.
     *
     * @param array<string, mixed> $move
     */
    private static function way(array $move, string $lang): string
    {
        $from = array_map('strval', (array) ($move['from'] ?? []));
        sort($from);
        $to = (string) ($move['to'] ?? '');

        return $lang === 'ar'
            ? 'من "' . implode('" أو "', $from) . "\" إلى \"{$to}\""
            : 'from "' . implode('" or "', $from) . "\" to \"{$to}\"";
    }

    /** A plain declared value, for a line people read. */
    private static function value(mixed $value, string $none): string
    {
        return $value === null ? $none : (is_string($value) ? "\"{$value}\"" : (string) json_encode($value));
    }

    /**
     * A list of objects by the key that names each.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function by(string $key, mixed $list): array
    {
        $by = [];
        foreach (is_array($list) ? $list : [] as $entry) {
            if (is_array($entry) && is_string($entry[$key] ?? null)) {
                $by[$entry[$key]] = $entry;
            }
        }

        return $by;
    }

    /**
     * @param array<string, mixed> $decl
     * @return list<string>
     */
    private static function states(array $decl): array
    {
        return array_keys(self::by('key', $decl['lifecycle']['states'] ?? null));
    }

    /**
     * @return Change
     */
    private static function change(string $effect, string $change, string $path, string $message, string $messageAr, ?int $records = null): array
    {
        $entry = ['effect' => $effect, 'change' => $change, 'path' => $path];
        if ($records !== null) {
            $entry['records'] = $records;
        }

        return $entry + ['message' => $message, 'messageAr' => $messageAr];
    }
}
