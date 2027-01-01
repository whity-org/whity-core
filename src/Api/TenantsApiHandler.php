<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Plan\DefaultPlanAssigner;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Identity\ProfileProvisioner;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\PasswordPolicy;
use Whity\Core\Security\GatedApproval;
use Whity\Core\i18n\LocalizedTextRejected;
use Whity\Core\i18n\LocalizedText;
use Whity\Core\i18n\LocalizedTexts;
use Whity\Http\InputLimits;
use Whity\Http\JsonBody;
use Whity\Http\ListQuery;
use Whity\Http\ListSpec;
use Whity\Core\Tenant\Deletion\DeletionProgress;
use Whity\Core\Tenant\Deletion\DeletionRefused;
use Whity\Core\Tenant\Deletion\DeletionWait;
use Whity\Core\Tenant\Deletion\WorkspaceDeletion;
use Whity\Core\Tenant\TenantContext;
use Whity\Core\Tenant\TenantProvisioner;
use Whity\Core\Tenant\HandleException;
use Whity\Core\Tenant\HandleRules;
use Whity\Core\Tenant\Handles;
use Whity\Core\Tenant\WorkspaceLifecycle;
use Whity\Mcp\Auth\McpCallerScope;
use Whity\Core\Tenant\WorkspaceOwners;
use PDO;

/**
 * Tenants API Handler
 *
 * Handles CRUD operations for tenants with slug management.
 *
 * Authorization model:
 * - System users (tenant_id=0) have administrative authority over the whole
 *   multi-tenant platform and may update or delete any tenant.
 * - Regular tenant users may only manage their own tenant.
 * - The system tenant itself (id=0) is protected and can never be deleted.
 */
class TenantsApiHandler
{
    /**
     * The reserved identifier for the system tenant.
     *
     * The system tenant anchors platform-wide infrastructure and must never be
     * deleted; system users (tenant_id=0) act with cross-tenant authority.
     */
    private const SYSTEM_TENANT_ID = 0;

    private PDO $db;
    private HookManager $hookManager;

    private Handles $handles;

    private ?WorkspaceDeletion $deletion = null;

    public function __construct(PDO $db, HookManager $hookManager, ?Handles $handles = null, private readonly ?GatedApproval $deletionGate = null)
    {
        $this->db = $db;
        $this->hookManager = $hookManager;
        $this->handles = $handles ?? new Handles($db, null, null, $hookManager);
    }

    /** Set once the payment portal exists, far below this handler in public/index.php. */
    public function useDeletion(WorkspaceDeletion $deletion): void
    {
        $this->deletion = $deletion;
    }

    /**
     * Why a handle was refused, in plain words, English and Arabic (design
     * section 36, HD.2). The code goes with it for the web app.
     */
    public static function handleRefusal(string $code, ?\DateTimeImmutable $nextAllowed = null): Response
    {
        [$en, $ar, $status] = match ($code) {
            HandleRules::TOO_SHORT   => ['A handle needs at least ' . HandleRules::MIN . ' characters.', 'يحتاج المعرّف إلى ' . HandleRules::MIN . ' أحرف على الأقل.', 422],
            HandleRules::TOO_LONG    => ['A handle can have at most ' . HandleRules::MAX . ' characters.', 'يمكن أن يحتوي المعرّف على ' . HandleRules::MAX . ' حرفًا على الأكثر.', 422],
            HandleRules::CHARACTERS  => ['Use only Latin letters (a to z), numbers and dashes.', 'استخدم الحروف اللاتينية (a إلى z) والأرقام والشرطات فقط.', 422],
            HandleRules::START       => ['Start the handle with a letter.', 'ابدأ المعرّف بحرف.', 422],
            HandleRules::END         => ['End the handle with a letter or a number.', 'اختم المعرّف بحرف أو رقم.', 422],
            HandleRules::DOUBLE_DASH => ['Use one dash at a time.', 'استخدم شرطة واحدة في كل مرة.', 422],
            HandleRules::GENERATED   => ['Handles that start with "ws-" are made by Whity. Try another.', 'المعرّفات التي تبدأ بـ "ws-" ينشئها Whity. جرّب معرّفًا آخر.', 422],
            HandleRules::RESERVED    => ["That handle is kept for Whity's own pages. Try another.", 'هذا المعرّف محجوز لصفحات Whity. جرّب معرّفًا آخر.', 409],
            HandleRules::TAKEN       => ['Another workspace already uses that handle.', 'مساحة عمل أخرى تستخدم هذا المعرّف.', 409],
            HandleRules::HELD        => ['Another workspace used that handle until recently. It becomes free after 90 days.', 'استخدمت مساحة عمل أخرى هذا المعرّف مؤخرًا. يصبح متاحًا بعد 90 يومًا.', 409],
            HandleRules::TOO_SOON    => [
                'You can change the handle once every ' . Handles::CHANGE_EVERY_DAYS . ' days'
                    . ($nextAllowed !== null ? ', next on ' . $nextAllowed->format('j M Y') : '') . '.',
                'يمكنك تغيير المعرّف مرة كل ' . Handles::CHANGE_EVERY_DAYS . ' يومًا'
                    . ($nextAllowed !== null ? '، المرة القادمة في ' . $nextAllowed->format('Y-m-d') : '') . '.',
                409,
            ],
            default                  => ["That handle can't be used. Try another.", 'لا يمكن استخدام هذا المعرّف. جرّب معرّفًا آخر.', 422],
        };

        return Response::error($en, $status, ['code' => 'handle_' . $code, 'fields' => ['slug' => $en], 'fields_ar' => ['slug' => $ar]]);
    }

    /**
     * Determine whether the current request is made by a system user.
     *
     * System users belong to the system tenant (tenant_id=0) and are granted
     * cross-tenant administrative authority.
     *
     * @return bool True when the current tenant context is the system tenant.
     */
    private function isSystemUser(): bool
    {
        return TenantContext::getTenantId() === self::SYSTEM_TENANT_ID;
    }

    /**
     * Authorize a write (update/delete) on the given tenant for the caller.
     *
     * System users may act on any tenant. Regular users may only act on their
     * own tenant.
     *
     * @param int $targetTenantId The tenant being modified.
     * @return bool True when the caller is authorized.
     */
    private function canManageTenant(int $targetTenantId): bool
    {
        if ($this->isSystemUser()) {
            return true;
        }

        return $targetTenantId === TenantContext::getTenantId();
    }

    /**
     * The sort keys and search columns this endpoint offers.
     *
     * The keys are the admin table's own `accessorKey`s (`name`, `slug`,
     * `userCount`, `createdAt`), so the screen can send the column a reader
     * clicked without translating anything. `userCount` maps to the COUNT
     * aggregate rather than its `userCount` alias because the engine folds an
     * unquoted alias to lowercase — the same fold that hid the count from the
     * delete dialog in WC-122 (see {@see toPublicTenant()}).
     *
     * `slug` sorts through `COALESCE` because it is NULLABLE and the two engines
     * this repository runs against disagree about NULLs: PostgreSQL puts them
     * last ascending, SQLite first. Sorting the raw column would hand the same
     * request two different answers depending on the deployment's database, so
     * an un-slugged workspace is ordered as the empty string on both.
     *
     * Search covers `name` and `slug`: the two text columns a workspace is
     * identified by. `userCount` is an aggregate and `created_at` a timestamp;
     * neither is something a reader types into a search box.
     *
     * The default is `createdAt` descending, the `ORDER BY t.created_at DESC`
     * this endpoint always used, so a caller that sends no `sort` sees the list
     * it saw before. `t.id` is appended as the tiebreaker, which is the only
     * difference: workspaces created in the same second used to be free to swap
     * places between two requests for two different pages, so one could appear
     * twice while another never appeared at all.
     */
    private function listSpec(): ListSpec
    {
        return new ListSpec(
            sortable: [
                'name'      => 't.name',
                'slug'      => "COALESCE(t.slug, '')",
                'userCount' => 'COUNT(DISTINCT m.profile_id)',
                'createdAt' => 't.created_at',
            ],
            tiebreaker: 't.id',
            // A workspace is found by any of its names, not only the original
            // (#821): one scalar subquery per language that matters here.
            searchable: ['t.name', 't.slug', self::otherNameColumn('ar'), self::otherNameColumn('en')],
            defaultSort: 'createdAt',
            defaultDirection: 'desc',
        );
    }

    /**
     * The workspace's own name in one other language, as a column a search can
     * match. Bound to the workspace's own row, so it reaches no other tenant.
     */
    private static function otherNameColumn(string $language): string
    {
        return sprintf(
            "COALESCE((SELECT lt.value FROM localized_texts lt WHERE lt.tenant_id = t.id AND lt.entity_id = t.id AND lt.entity_type = '%s' AND lt.field = '%s' AND lt.language_code = '%s'), '')",
            LocalizedTexts::ENTITY_TENANT,
            LocalizedTexts::FIELD_NAME,
            $language
        );
    }

    /**
     * GET /api/tenants - List tenants visible to the current user (paginated,
     * sortable and searchable).
     */
    public function list(Request $request): Response
    {
        try {
            $currentTenantId = TenantContext::getTenantId();

            $isSystemUser = $currentTenantId === 0;
            $q = ListQuery::fromPath($request->getPath(), $this->listSpec());

            // The search narrows the rows the caller could ALREADY see: it is
            // ANDed onto the branch's own predicate, never substituted for it,
            // so neither branch can reach a tenant it did not already list.
            $search = $q->andSearch($this->db);

            if ($isSystemUser) {
                // System user: all tenants except the system tenant itself, and
                // the rows that only hold the number of a deleted one.
                // System-tenant (isSystemUser) lists all tenants; scoped else-branch binds t.id = :tenant_id
                $countStmt = $this->db->prepare("SELECT COUNT(*) AS cnt FROM tenants t WHERE t.id != 0 AND t.lifecycle <> 'deleted'" . $search);
                // The COUNT carries the same search predicate as the SELECT —
                // an unfiltered total would render page controls for pages that
                // come back empty.
                $q->bindSearch($countStmt);
                $countStmt->execute();
                $countRow = $countStmt->fetch(PDO::FETCH_ASSOC);
                $total = $countRow !== false ? (int)($countRow['cnt'] ?? 0) : 0;

                // ROLE/TENANT data: memberships are the authoritative per-tenant member count
                // (ADR 0005 §3 — memberships replace users.tenant_id). Only active memberships
                // are counted (invited/suspended do not represent active accounts).
                // System-tenant (isSystemUser) lists all real tenants; memberships LEFT JOIN is unscoped by design — each row is a distinct tenant
                $stmt = $this->db->prepare('
                    SELECT t.id, t.name, t.name_language, t.slug, t.created_at, t.deletion_purge_at,
                           tp.status AS subscription_status, tp.current_period_end,
                           pl.plan_key, pl.name AS plan_name,
                           COUNT(DISTINCT m.profile_id) as userCount
                    FROM tenants t
                    LEFT JOIN memberships m ON t.id = m.tenant_id AND m.status = \'active\'
                    LEFT JOIN tenant_plan tp ON tp.tenant_id = t.id
                    LEFT JOIN plans pl ON pl.id = tp.plan_id
                    WHERE t.id != 0 AND t.lifecycle <> \'deleted\'' . $search . '
                    GROUP BY t.id, t.name, t.name_language, t.slug, t.created_at, t.deletion_purge_at, tp.status, tp.current_period_end, pl.plan_key, pl.name
                    ' . $q->orderBy() . '
                    LIMIT :limit OFFSET :offset
                ');
                $q->bindAll($stmt);
                $stmt->execute();
            } else {
                // Regular user: only their own tenant (at most 1 row).
                // Caller's own tenant; WHERE t.id = :tenant_id on tenants constrains the memberships LEFT JOIN to one tenant's rows
                $countStmt = $this->db->prepare('SELECT COUNT(*) AS cnt FROM tenants t WHERE t.id = :tenant_id AND t.id != 0' . $search);
                $countStmt->bindValue(':tenant_id', $currentTenantId, PDO::PARAM_INT);
                $q->bindSearch($countStmt);
                $countStmt->execute();
                $countRow = $countStmt->fetch(PDO::FETCH_ASSOC);
                $total = $countRow !== false ? (int)($countRow['cnt'] ?? 0) : 0;

                // ROLE/TENANT data: memberships are the authoritative per-tenant member count
                // (ADR 0005 §3). WHERE t.id = :tenant_id pins the memberships JOIN to the
                // caller's own tenant so no cross-tenant data leaks.
                // Caller's own tenant; WHERE t.id = :tenant_id on tenants constrains the memberships LEFT JOIN to one tenant's rows
                $stmt = $this->db->prepare('
                    SELECT t.id, t.name, t.name_language, t.slug, t.created_at, t.deletion_purge_at,
                           tp.status AS subscription_status, tp.current_period_end,
                           pl.plan_key, pl.name AS plan_name,
                           COUNT(DISTINCT m.profile_id) as userCount
                    FROM tenants t
                    LEFT JOIN memberships m ON t.id = m.tenant_id AND m.status = \'active\'
                    LEFT JOIN tenant_plan tp ON tp.tenant_id = t.id
                    LEFT JOIN plans pl ON pl.id = tp.plan_id
                    WHERE t.id = :tenant_id' . $search . '
                    GROUP BY t.id, t.name, t.name_language, t.slug, t.created_at, t.deletion_purge_at, tp.status, tp.current_period_end, pl.plan_key, pl.name
                    ' . $q->orderBy() . '
                    LIMIT :limit OFFSET :offset
                ');
                $stmt->bindValue(':tenant_id', $currentTenantId, PDO::PARAM_INT);
                $q->bindAll($stmt);
                $stmt->execute();
            }

            /** @var array<int, array<string, mixed>> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // A single-tenant caller whose row is missing still gets the 404 it
            // always got. A SEARCH that simply matched nothing is a different
            // thing and must not be reported as an absent tenant: that would be
            // a screen saying the workspace does not exist because the reader
            // mistyped a filter. `q` is new to this endpoint, so no request a
            // client can make today takes this new branch.
            if (empty($rows) && !$isSystemUser && $q->search === null) {
                return Response::error('Tenant not found', 404);
            }

            // Shape each row into the public contract so the payload always carries
            // the camelCase keys the frontend `Tenant` type binds (WC-122). The
            // unquoted `userCount` SQL alias is folded to lowercase (`usercount`) in
            // the result set by the database (PostgreSQL/MySQL both lowercase
            // unquoted identifiers), so the delete-tenant dialog — which reads
            // `userCount` — never saw the count; mapping here pins the casing
            // regardless of the engine, mirroring {@see UsersApiHandler::toPublicUser()}.
            // Each workspace's other-language names, in one read (#821).
            $others = (new LocalizedTexts($this->db))->forTenants(
                array_map(static fn (array $row): int => (int) $row['id'], $rows)
            );
            $tenants = array_map(
                fn (array $row): array => $this->toPublicTenant($row, $others[(int) $row['id']] ?? []),
                $rows
            );

            return Response::json([
                'data' => $tenants,
                'pagination' => $q->meta($total),
                // Whatever the page and the search: the operator should not have to find them.
                'waitingDeletions' => $isSystemUser ? $this->waitingDeletions() : [],
            ], 200);
        } catch (\Exception $e) {
            error_log('[TenantsApiHandler] list failed: ' . $e->getMessage());
            return Response::error('Failed to fetch tenant', 500);
        }
    }

    /**
     * Why each deletion waits, or will when its 14 days are over (WHIT-1368).
     *
     * @return list<array<string, mixed>>
     */
    private function waitingDeletions(): array
    {
        $waiting = DeletionProgress::waiting($this->db);
        $others = $waiting === [] ? [] : (new LocalizedTexts($this->db))->forTenants(array_column($waiting, 'id'));
        // What a file is called can say something about a person, so a connected AI app only learns that there are files.
        $isApp = McpCallerScope::active() !== null;

        return array_map(static function (array $it) use ($others, $isApp): array {
            $names = LocalizedText::merge($it['name'], $it['name_language'], $others[$it['id']] ?? []);

            return [
                'id' => $it['id'],
                'name' => $it['name'],
                'nameLanguage' => $it['name_language'],
                'names' => $names === [] ? new \stdClass() : $names,
                'closesAt' => $it['closes_at'] === null ? null : gmdate('Y-m-d\TH:i:s\Z', (int) strtotime($it['closes_at'] . ' UTC')),
                'since' => gmdate('Y-m-d\TH:i:s\Z', $it['waits']['since']),
                'ahead' => $it['waits']['ahead'],
                'reasons' => array_map(
                    static fn (array $reason): array => $isApp && $reason['code'] === DeletionWait::FILES ? [...$reason, 'details' => []] : $reason,
                    $it['waits']['reasons'],
                ),
            ];
        }, $waiting);
    }

    /**
     * Map a raw tenants row to the public API contract consumed by the web UI.
     *
     * Snake_case / engine-folded columns are normalised to the camelCase keys the
     * frontend `Tenant` type binds: the user-count aggregate is exposed as
     * `userCount` (the unquoted `userCount` SQL alias comes back lowercased as
     * `usercount` from the database) and `created_at` as `createdAt`. This
     * guarantees the delete-tenant dialog receives the associated-user count under
     * the key it reads (WC-122) and keeps the casing consistent with the users
     * payload (WC-100/WC-113).
     *
     * `name` stays the ORIGINAL name, in `nameLanguage`; `names` carries every
     * language the workspace has, original included (#821).
     *
     * @param array<string, mixed> $row Raw row from the tenants SELECT.
     * @param array<string, string> $otherNames Its names in other languages.
     * @return array{id: int, name: string, nameLanguage: string, names: array<string, string>|\stdClass, slug: string|null, userCount: int, createdAt: string|null, closesAt: string|null, plan: array{key: string, name: string}|null, status: array{state: string, daysLeft: int|null}}
     */
    private function toPublicTenant(array $row, array $otherNames = []): array
    {
        $name = (string) ($row['name'] ?? '');
        $nameLanguage = (string) ($row['name_language'] ?? '') !== '' ? (string) $row['name_language'] : 'en';
        $names = LocalizedText::merge($name, $nameLanguage, $otherNames);

        // The user-count aggregate is aliased `userCount` in SQL but the database
        // folds the unquoted result-set column name to lowercase, so accept either
        // casing (and the explicit `userCount` from create()/SQLite tests).
        $userCount = $row['userCount'] ?? $row['usercount'] ?? 0;

        return [
            'id' => (int)($row['id'] ?? 0),
            'name' => $name,
            'nameLanguage' => $nameLanguage,
            // An empty map is `{}` on the wire, never `[]`.
            'names' => $names === [] ? new \stdClass() : $names,
            'slug' => isset($row['slug']) ? (string)$row['slug'] : null,
            'userCount' => (int)$userCount,
            'createdAt' => isset($row['created_at']) ? (string)$row['created_at'] : null,
            // Closing: when everything in it is deleted (WHIT-1368).
            'closesAt' => isset($row['deletion_purge_at']) ? gmdate('Y-m-d\TH:i:s\Z', (int) strtotime($row['deletion_purge_at'] . ' UTC')) : null,
            'plan' => isset($row['plan_key'])
                ? ['key' => (string) $row['plan_key'], 'name' => (string) ($row['plan_name'] ?? $row['plan_key'])]
                : null,
            'status' => self::statusOf(
                isset($row['subscription_status']) ? (string) $row['subscription_status'] : null,
                isset($row['current_period_end']) ? (string) $row['current_period_end'] : null,
            ),
        ];
    }

    /**
     * A workspace's status in the card's four words (TplTenants), from what the
     * billing columns say. No subscription row is Active: an operator assigned
     * the plan or the install sells nothing, and the payment wall lets it through.
     *
     * @return array{state: string, daysLeft: int|null}
     */
    private static function statusOf(?string $status, ?string $periodEnd): array
    {
        return match ($status) {
            'trialing' => ['state' => 'trial', 'daysLeft' => self::daysUntil($periodEnd)],
            'past_due' => ['state' => 'overdue', 'daysLeft' => null],
            'canceled', 'expired' => ['state' => 'suspended', 'daysLeft' => null],
            default => ['state' => 'active', 'daysLeft' => null],
        };
    }

    private static function daysUntil(?string $when): ?int
    {
        if ($when === null || ($end = strtotime($when . ' UTC')) === false) {
            return null;
        }

        return max(0, (int) ceil(($end - time()) / 86400));
    }

    /**
     * POST /api/tenants - Create a new tenant
     *
     * Tenant creation is a platform-level operation: it provisions a brand-new
     * tenant boundary rather than acting within an existing one. It is therefore
     * restricted to system users (tenant_id=0). A regular tenant's admin — even
     * with the global `admin` role the route requires — must not be able to
     * mint additional tenants, as that would be a platform-level privilege
     * escalation (WC-49). The strict system-authority check is used here rather
     * than {@see canManageTenant()}, which only governs writes to an *existing*
     * tenant.
     */
    public function create(Request $request): Response
    {
        // Platform-level guard: only system users may create tenants. This runs
        // before any work so a non-system caller can never provision a tenant.
        if (!$this->isSystemUser()) {
            error_log(sprintf(
                '[tenants] denied create: tenant_id=%s',
                var_export(TenantContext::getTenantId(), true)
            ));
            return Response::error('Only system administrators may create tenants', 403, ['code' => 'operators_only']);
        }

        try {
            $body = JsonBody::parsed($request);

            if (empty($body['name']) && empty($body['names'])) {
                return Response::error('Tenant name is required', 400, ['code' => 'name_missing']);
            }

            // `name` alone is the original, in the language its letters are
            // written in; `names` with `nameLanguage` carries every language (#821).
            $defaultLanguage = is_string($body['name'] ?? null)
                ? LocalizedText::guessLanguage($body['name'])
                : (is_array($body['names'] ?? null) ? (string) (array_key_first(array_filter($body['names'], 'is_string')) ?? 'en') : 'en');
            $naming = $this->namingFromBody($body, '', $defaultLanguage, []);
            if ($naming instanceof Response) {
                return $naming;
            }

            $name = $naming['name'];
            // The workspace's @handle (design section 36). An operator may
            // type one; otherwise it is suggested from the name, or made.
            $typedSlug = isset($body['slug']) && is_string($body['slug']) && trim($body['slug']) !== ''
                ? HandleRules::normalize($body['slug'])
                : null;
            if ($typedSlug !== null) {
                $problem = $this->handles->problem($typedSlug, null, true);
                if ($problem !== null) {
                    return self::handleRefusal($problem);
                }
                $slug = $typedSlug;
            } else {
                $slug = HandleRules::suggest($name);
                if ($slug === '' || $this->handles->problem($slug) !== null) {
                    $slug = HandleRules::generate();
                }
            }

            // Bound the free-text fields (VARCHAR(255)) before any DB write so an
            // over-long value is a clean 422, not a Postgres 22001 → 500.
            if ($tooLong = InputLimits::firstViolation([
                'name' => [(string) $name, InputLimits::NAME_MAX],
                'slug' => [(string) $slug, InputLimits::NAME_MAX],
            ])) {
                return $tooLong;
            }

            // The optional initial administrator is validated HERE, before any
            // write, so a rejected administrator cannot leave a tenant behind
            // (#779). The transaction below is the backstop for engine-level
            // failures; this is the cheaper guarantee, and it also means the
            // caller gets the real reason rather than a generic 500.
            $admin = null;
            if (array_key_exists('admin', $body) && $body['admin'] !== null) {
                $admin = $this->validateInitialAdmin($body['admin']);
                if ($admin instanceof Response) {
                    return $admin;
                }
            }

            // Check if name already exists
            $checkStmt = $this->db->prepare('SELECT id FROM tenants WHERE name = ?');
            $checkStmt->execute([$name]);
            if ($checkStmt->fetch()) {
                return Response::error('Tenant name already exists', 409, ['code' => 'workspace_name_taken']);
            }

            // Dispatch filter hook before creating tenant
            $tenantData = $this->hookManager->dispatch('tenant.creating', [
                'name' => $name,
                'slug' => $slug,
            ]);

            // Extract potentially modified data from hook response
            $name = $tenantData['name'];
            $slug = $tenantData['slug'];

            // The tenant and its first administrator are ONE unit of work. A
            // tenant that could not get an administrator must not be left
            // behind: it would be invisible to every API path that requires a
            // membership, and the only way to finish or remove it would be the
            // direct SQL this endpoint exists to eliminate.
            // The first administrator's membership grant, for the audit dispatch
            // after the transaction commits (#889).
            $adminGrant = null;

            $ownTx = !$this->db->inTransaction();
            if ($ownTx) {
                $this->db->beginTransaction();
            }

            try {
                // Insert the tenant, announce it, and give it the core
                // provisioning every tenant gets — one call, because this used to
                // be an INSERT plus a dispatch here and an INSERT with no
                // dispatch in the seeder, and the difference between the two is
                // the whole of #1012. The announcement still happens BEFORE the
                // administrator is provisioned, so a listener that seeds
                // tenant-scoped roles has done so by the time the initial role is
                // resolved.
                $tenantId = TenantProvisioner::withCoreSteps($this->db, $this->hookManager)
                    ->create($name, $slug);
                $this->writeNaming((int) $tenantId, $naming['language'], $naming['others']);

                $adminSummary = null;
                if ($admin !== null) {
                    $adminSummary = $this->provisionInitialAdmin((int)$tenantId, $admin, $adminGrant);
                    if ($adminSummary instanceof Response) {
                        if ($ownTx && $this->db->inTransaction()) {
                            $this->db->rollBack();
                        }
                        return $adminSummary;
                    }
                }

                if ($ownTx) {
                    $this->db->commit();
                }
            } catch (\Throwable $e) {
                if ($ownTx && $this->db->inTransaction()) {
                    $this->db->rollBack();
                }
                throw $e;
            }

            // After the commit: applying a plan opens its own transaction, and a
            // problem with it must not cost the workspace that was just created.
            DefaultPlanAssigner::forDatabase($this->db)->assign((int) $tenantId);

            // Post-commit, unlike `tenant.created` above — that one runs inside
            // the transaction on purpose, so a listener can seed tenant roles
            // before the initial role is resolved. This one has the opposite
            // requirement: it is an assertion for an append-only trail, so it
            // must not be made until the write it describes is durable.
            if ($adminGrant !== null) {
                $this->hookManager->dispatch('user.membership.added', $adminGrant);
            }

            // Dispatch asynchronous hook for background tasks
            $this->hookManager->dispatchAsync('tenant.created.async', [
                'id' => (int)$tenantId,
                'name' => $name,
            ]);

            $payload = $this->toPublicTenant([
                'id' => (int)$tenantId,
                'name' => $name,
                'name_language' => $naming['language'],
                'slug' => $slug,
                // A provisioned administrator is the tenant's first member, so
                // the count the list endpoint would report is already 1.
                'userCount' => $adminSummary === null ? 0 : 1,
                'created_at' => date('Y-m-d H:i:s'),
            ], $naming['others']);
            if ($adminSummary !== null) {
                $payload['admin'] = $adminSummary;
            }

            return Response::json(['data' => $payload], 201);
        } catch (\Exception $e) {
            error_log('[TenantsApiHandler] create failed: ' . $e->getMessage());
            return Response::error('Failed to create tenant', 500);
        }
    }

    /**
     * PATCH /api/tenants/{id} - Update a tenant
     */
    public function update(Request $request, array $params): Response
    {
        try {
            $id = $params['id'] ?? null;
            if ($id === null || $id === '') {
                return Response::error('Tenant ID is required', 400);
            }
            $id = (int)$id;

            // System users may manage any tenant; regular users only their own.
            if (!$this->canManageTenant($id)) {
                error_log(sprintf(
                    '[tenants] denied update: tenant_id=%s target_tenant_id=%d',
                    var_export(TenantContext::getTenantId(), true),
                    $id
                ));
                return Response::error('Unauthorized: Cannot update other tenants', 403);
            }

            return $this->applyUpdate($id, JsonBody::parsed($request), $this->callerProfileId($request), $this->isSystemUser());
        } catch (\Exception $e) {
            error_log('[TenantsApiHandler] update failed: ' . $e->getMessage());
            return Response::error('Failed to update tenant', 500);
        }
    }

    /**
     * An owner renames their workspace or changes its handle from My workspaces
     * (WHIT-1365), whichever workspace they are signed in to. The caller has
     * already checked that they own `$tenantId`; the rules are PATCH
     * /api/tenants/{id}'s own, and a System operator gets no more here than any
     * other owner.
     *
     * @param array<string, mixed> $changes name, names, nameLanguage and slug, as in PATCH /api/tenants/{id}
     */
    public function updateAsOwner(int $tenantId, int $profileId, array $changes): Response
    {
        try {
            // The audit row belongs to that workspace, not to the active one.
            return $this->applyUpdate($tenantId, $changes, $profileId, false, ['tenant_id' => $tenantId]);
        } catch (\Exception $e) {
            ScrubbedErrorLog::failure('[TenantsApiHandler] owner update failed', $e);
            return Response::error('Failed to update the workspace', 500);
        }
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, mixed> $announce Added to what `tenant.updating` and `tenant.updated` carry.
     */
    private function applyUpdate(int $id, array $body, ?int $profileId, bool $operator, array $announce = []): Response
    {
        // Get target tenant
        $stmt = $this->db->prepare('SELECT * FROM tenants WHERE id = ?');
        $stmt->execute([$id]);
        $tenant = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$tenant) {
            return Response::error('Tenant not found', 404);
        }

        // Dispatch filter hook before updating tenant
        $this->hookManager->dispatch('tenant.updating', [
            'id' => (int)$id,
            'changes' => $body,
        ] + $announce);

        $updates = [];
        $params_array = [];

        // Bound the free-text fields (VARCHAR(255)) before the write; only the
        // fields actually present in the body are checked (null = skipped).
        if ($tooLong = InputLimits::firstViolation([
            'name' => [isset($body['name']) ? (string) $body['name'] : null, InputLimits::NAME_MAX],
            'slug' => [isset($body['slug']) ? (string) $body['slug'] : null, InputLimits::NAME_MAX],
        ])) {
            return $tooLong;
        }

        // WHIT-1189: a `name` that is present but blank is a mistake, not
        // "leave it as it is" (LocalizedText::fromBody ignores a blank one).
        // Settings › General sends the name the person typed; say so
        // rather than answer 200 and keep the old one.
        if (array_key_exists('name', $body) && (!is_scalar($body['name']) || trim((string) $body['name']) === '')) {
            return Response::error('Validation failed', 422, ['name' => 'The workspace name cannot be empty.']);
        }

        // Names (#821). `name` alone renames the original; `names` replaces
        // every language at once; `nameLanguage` says which one is the
        // original. Nothing here unless one of them was sent.
        $naming = null;
        if (isset($body['name']) || array_key_exists('names', $body) || array_key_exists('nameLanguage', $body)) {
            $store = new LocalizedTexts($this->db);
            $currentLanguage = (string) ($tenant['name_language'] ?? '') !== '' ? (string) $tenant['name_language'] : 'en';
            $naming = $this->namingFromBody(
                $body,
                (string) $tenant['name'],
                $currentLanguage,
                $store->forTenants([$id])[$id] ?? []
            );
            if ($naming instanceof Response) {
                return $naming;
            }
        }

        if ($naming !== null && $naming['name'] !== $tenant['name']) {
            $checkStmt = $this->db->prepare('SELECT id FROM tenants WHERE name = ? AND id != ?');
            $checkStmt->execute([$naming['name'], $id]);
            if ($checkStmt->fetch()) {
                return Response::error('Tenant name already exists', 409, ['code' => 'workspace_name_taken']);
            }
            $updates[] = 'name = ?';
            $params_array[] = $naming['name'];
        }

        // The @handle (design section 36, HD.4, HD.9): owners and
        // operators only, checked and recorded by Handles, which keeps the
        // old one leading here for 90 days. Checked before anything is
        // written, and changed after the rest of the update.
        $newHandle = null;
        $currentHandle = (string) ($tenant['slug'] ?? '');
        if (isset($body['slug']) && is_string($body['slug'])
            && HandleRules::normalize($body['slug']) !== $currentHandle) {
            if (!$operator && ($profileId === null || !(new WorkspaceOwners($this->db))->isOwner($id, $profileId))) {
                return Response::error("Only an owner can change the workspace's handle.", 403, [
                    'code' => 'handle_owner_only',
                    'fields_ar' => ['slug' => 'يمكن للمالك فقط تغيير معرّف مساحة العمل.'],
                ]);
            }
            $newHandle = HandleRules::normalize($body['slug']);
            $problem = $this->handles->problem($newHandle, $id, $operator);
            if ($problem !== null) {
                return self::handleRefusal($problem);
            }
            if (!$operator && $currentHandle !== '' && !HandleRules::isGenerated($currentHandle)) {
                $next = $this->handles->nextChangeAllowedAt($id);
                if ($next !== null) {
                    return self::handleRefusal(HandleRules::TOO_SOON, $next);
                }
            }
        }

        if (!empty($updates)) {
            $params_array[] = $id;
            $sql = 'UPDATE tenants SET ' . implode(', ', $updates) . ' WHERE id = ?';
            $updateStmt = $this->db->prepare($sql);
            $updateStmt->execute($params_array);
        }
        if ($naming !== null) {
            $this->writeNaming($id, $naming['language'], $naming['others']);
        }
        if ($newHandle !== null) {
            try {
                $this->handles->change($id, $newHandle, $profileId, $operator);
            } catch (HandleException $e) {
                return self::handleRefusal($e->reason, $this->handles->nextChangeAllowedAt($id));
            }
        }

        // Dispatch synchronous hook after tenant is updated
        $this->hookManager->dispatch('tenant.updated', [
            'id' => (int)$id,
            'changes' => $body,
        ] + $announce);

        return Response::json(['data' => ['id' => (int)$id, 'message' => 'Tenant updated']], 200);
    }

    /**
     * Read a workspace's names from a request body (#821).
     *
     * `nameLanguage` is the language of the original name, `names` every
     * language at once (it replaces them all), and `name` the original alone.
     * The original must have text: it is the name every other language falls
     * back to.
     *
     * @param array<string, mixed>  $body
     * @param array<string, string> $currentOthers
     * @return array{name: string, language: string, others: array<string, string>}|Response
     */
    private function namingFromBody(array $body, string $currentName, string $currentLanguage, array $currentOthers): array|Response
    {
        try {
            return LocalizedText::fromBody(
                $body,
                $currentName,
                $currentLanguage,
                $currentOthers,
                InputLimits::NAME_MAX,
                'name',
                'names',
                'nameLanguage'
            );
        } catch (LocalizedTextRejected $e) {
            return Response::error($e->clientMessage, 422, $e->details);
        }
    }

    /**
     * Store which language the original name is in, and the other languages.
     *
     * @param array<string, string> $others
     */
    private function writeNaming(int $tenantId, string $language, array $others): void
    {
        // `tenants` is the tenant registry itself; the caller was authorised for this id
        $this->db->prepare('UPDATE tenants SET name_language = ? WHERE id = ?')->execute([$language, $tenantId]);
        (new LocalizedTexts($this->db))->replace(
            $tenantId,
            LocalizedTexts::ENTITY_TENANT,
            $tenantId,
            $others
        );
    }

    /**
     * DELETE /api/tenants/{id} - Delete a tenant. Body: { code }.
     *
     * The operator's alone, from the System workspace, and after "Confirm it's
     * you" ({@see self::deleteIdentityCheck()}). An owner deletes their own from
     * My workspaces. Off MCP (`expose` in the schema), and an API key never
     * belongs to the System workspace.
     */
    public function delete(Request $request, array $params): Response
    {
        try {
            $asked = $this->toDelete($request, $params);
            if ($asked instanceof Response) {
                return $asked;
            }
            [$id, $isClosing, $actor, $deletion] = $asked;
            $method = GatedApprovalHttp::confirm($this->deletionGate, self::SYSTEM_TENANT_ID, $actor, GatedApproval::WORKSPACE_DELETION, self::deletionSubject($id, $isClosing), JsonBody::parsed($request));
            if ($method instanceof Response) {
                return $method;
            }
            // WHIT-1368: the same way as for its owner. It closes for 14 days,
            // and then everything it has is deleted in the background. Asked
            // again while it is closing, its days are over now.
            $until = $isClosing ? $deletion->now($id, $actor) : $deletion->startAsOperator($id, $actor);

            return Response::json(['data' => [
                'id' => $id,
                'message' => $isClosing ? 'Tenant is being deleted' : 'Tenant is closing',
                'purge_at' => gmdate('Y-m-d\TH:i:s\Z', (int) strtotime($until . ' UTC')),
            ]], 200);
        } catch (DeletionRefused $e) {
            return $e->reason === DeletionRefused::BLOCKED
                ? self::blocked($e->blocks)
                : Response::error($e->reason === DeletionRefused::BILLING ? 'The payment service did not answer, so nothing changed' : 'This workspace changed a moment ago. Look again.', $e->reason === DeletionRefused::BILLING ? 503 : 409, ['code' => $e->reason]);
        } catch (\Exception $e) {
            error_log('[TenantsApiHandler] delete failed: ' . $e->getMessage());
            return Response::error('Failed to delete tenant', 500);
        }
    }

    /**
     * POST /api/tenants/{id}/deletion/identity-check - Start "Confirm it's you" before {@see self::delete()}.
     *
     * @param array<string, mixed> $params
     */
    public function deleteIdentityCheck(Request $request, array $params): Response
    {
        $asked = $this->toDelete($request, $params);

        return $asked instanceof Response
            ? $asked
            : GatedApprovalHttp::start($this->deletionGate, self::SYSTEM_TENANT_ID, $asked[2], GatedApproval::WORKSPACE_DELETION, self::deletionSubject($asked[0], $asked[1]));
    }

    /** @param list<string> $blocks */
    private static function blocked(array $blocks): Response
    {
        return Response::error('Something has to end before this workspace can be deleted', 409, ['code' => DeletionRefused::BLOCKED, 'blocks' => $blocks]);
    }

    /** A code for closing it is not one for ending its days, and neither is an owner's. */
    private static function deletionSubject(int $id, bool $isClosing): string
    {
        return $isClosing ? "operator-now-{$id}" : "operator-{$id}";
    }

    /**
     * Everything but the identity check.
     *
     * @param array<string, mixed> $params
     * @return array{0: int, 1: bool, 2: int, 3: WorkspaceDeletion}|Response the workspace, whether it is closing already, and who asks
     */
    private function toDelete(Request $request, array $params): array|Response
    {
        $id = $params['id'] ?? null;
        if ($id === null || $id === '') {
            return Response::error('Tenant ID is required', 400);
        }
        $id = (int) $id;
        // The system tenant anchors the platform and is never deleted, whoever asks.
        if ($id === self::SYSTEM_TENANT_ID) {
            return Response::error('Cannot delete system tenant', 400);
        }
        if (!$this->isSystemUser()) {
            error_log(sprintf('[tenants] denied delete: tenant_id=%s target_tenant_id=%d', var_export(TenantContext::getTenantId(), true), $id));

            return Response::error('Only the System workspace can delete workspaces here', 403);
        }
        $actor = $this->callerProfileId($request);
        if ($actor === null) {
            return Response::error('Authentication required', 401);
        }
        $stmt = $this->db->prepare('SELECT lifecycle FROM tenants WHERE id = ?');
        $stmt->execute([$id]);
        $lifecycle = $stmt->fetchColumn();
        // One that is being deleted, or was, is no workspace any more.
        if (!in_array($lifecycle, [WorkspaceLifecycle::ACTIVE, WorkspaceLifecycle::CLOSING], true)) {
            return Response::error('Tenant not found', 404);
        }
        $isClosing = $lifecycle === WorkspaceLifecycle::CLOSING;

        // Only ACTIVE memberships (ADR 0005 §3) stand in the way: one with only
        // invited or suspended people has nobody in it.
        $members = $this->db->prepare("SELECT COUNT(DISTINCT profile_id) FROM memberships WHERE tenant_id = ? AND status = 'active'");
        $members->execute([$id]);
        $count = (int) $members->fetchColumn();
        if (!$isClosing && $count > 0) {
            return Response::error('Cannot delete tenant with ' . $count . ' member(s)', 409);
        }

        if ($this->deletion === null) {
            return Response::error('Deleting workspaces is not available', 503);
        }
        // Before a code is sent, not after it is used up.
        $blocks = $isClosing ? [] : $this->deletion->blocks($id);

        return $blocks === [] ? [$id, $isClosing, $actor, $this->deletion] : self::blocked($blocks);
    }

    /**
     * Validate the optional `admin` block of a create request.
     *
     * Runs before any write. Everything checkable without touching the database
     * is checked here so that a bad administrator is a clean 4xx describing the
     * actual problem, rather than a rollback reported as a generic failure.
     *
     * @param mixed $raw The submitted `admin` value, of unknown shape.
     * @return array{email: string, password: string, role: string}|Response
     *         The normalised block, or the error response to return.
     */
    private function validateInitialAdmin(mixed $raw): array|Response
    {
        if (!is_array($raw)) {
            return Response::error('admin must be an object with email and password', 400);
        }

        $email = \Whity\Core\Identity\EmailAddress::normalise((string) ($raw['email'] ?? '')); // WHIT-1590
        $password = (string) ($raw['password'] ?? '');

        if ($email === '' || $password === '') {
            return Response::error('admin.email and admin.password are required', 400);
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return Response::error('admin.email is not a valid email address', 400);
        }

        // Bound before any DB write so an over-long value is a clean 422 rather
        // than a Postgres 22001 surfacing as a 500.
        if ($tooLong = InputLimits::firstViolation(['admin.email' => [$email, InputLimits::NAME_MAX]])) {
            return $tooLong;
        }

        // The same policy every other credential clears. A bootstrap account is
        // the LAST one that should get a weaker rule: it is the most privileged
        // account in the tenant and the one most likely to be created quickly
        // and then forgotten.
        try {
            PasswordPolicy::validate($password);
        } catch (\InvalidArgumentException $e) {
            // Bound to a named local first, as the same PasswordPolicy call in
            // UsersApiHandler::create() does. The message is authored BY the
            // policy FOR the person typing the password ("must be at least N
            // characters"), so surfacing it is the point — telling someone their
            // password was rejected without saying why is a dead end. The naming
            // is what distinguishes that from forwarding an engine error, which
            // ExceptionLeakageTest exists to stop.
            $policyViolation = $e->getMessage();

            return Response::error($policyViolation, 400);
        }

        $role = trim((string) ($raw['role'] ?? 'admin'));

        return ['email' => $email, 'password' => $password, 'role' => $role === '' ? 'admin' : $role];
    }

    /**
     * Create the tenant's first administrator, inside the caller's transaction.
     *
     * @param int $tenantId The tenant just inserted.
     * @param array{email: string, password: string, role: string} $admin
     * @param array<string, mixed>|null $grant OUT: the `user.membership.added`
     *        payload for the membership this creates (#889). An out-parameter
     *        rather than an extra key on the return value because that value is
     *        the API RESPONSE shape — widening it to carry an audit detail
     *        would put an internal concern on a published contract. The caller
     *        dispatches it after the transaction commits: this method runs
     *        inside one, and a tenant whose creation rolls back must not leave
     *        an audit row claiming its first administrator was appointed.
     * @return array{id: int, email: string, role: string}|Response
     *         A summary for the response, or the error response to return.
     */
    private function provisionInitialAdmin(int $tenantId, array $admin, ?array &$grant = null): array|Response
    {
        // A brand-new tenant has no roles of its own unless a `tenant.created`
        // listener just seeded some, so both scopes are consulted — tenant-owned
        // first, so a seeded role wins over the global one of the same name.
        $roleId = $this->resolveRoleForTenant($admin['role'], $tenantId);
        if ($roleId === null) {
            return Response::error(sprintf('Role "%s" not found', $admin['role']), 404);
        }

        try {
            $profileId = (new ProfileProvisioner($this->db))->findOrCreate(
                $admin['email'],
                password_hash($admin['password'], PASSWORD_BCRYPT)
            );
        } catch (\Whity\Core\Identity\UnconfirmedEmailClaimException) {
            // #2245: another account's unconfirmed sign-in address.
            return Response::error('This email address is waiting to be confirmed on another account', 409, ['code' => 'email_unconfirmed_elsewhere']);
        }

        // is_primary: this is the tenant's first membership for this profile and
        // the row that answers "what is this person here?" (migration 094).
        // Written as a boolean literal, not 1 — PostgreSQL rejects the integer.
        $this->db->prepare(
            "INSERT INTO memberships (profile_id, tenant_id, role_id, is_primary, status, created_at)
             VALUES (?, ?, ?, true, 'active', NOW())"
        )->execute([$profileId, $tenantId, $roleId]);

        // The highest-authority grant this platform makes — a brand-new tenant's
        // first administrator — and until #889 it was made in complete silence.
        // The role NAME is free here: it is what the request named, so unlike
        // every other emitter this one needs no lookup to record it.
        $grant = [
            'profile_id'    => $profileId,
            'tenant_id'     => $tenantId,
            'membership_id' => (int) $this->db->lastInsertId(),
            'role_id'       => $roleId,
            'role_name'     => $admin['role'],
            'ou_id'         => null,
            'status'        => 'active',
            'is_primary'    => true,
            'via'           => 'tenant_bootstrap',
        ];

        // The tenant's first administrator is its owner (WHIT-1169). After the
        // membership id is read: this insert moves lastInsertId on.
        (new \Whity\Core\Tenant\WorkspaceOwners($this->db))->add($tenantId, $profileId, null);

        return ['id' => $profileId, 'email' => $admin['email'], 'role' => $admin['role']];
    }

    /**
     * A role id visible to `$tenantId`, preferring one the tenant owns.
     *
     * Two queries rather than one ordered query: expressing "tenant-owned first,
     * then global" in a single statement needs NULL ordering that SQLite and
     * PostgreSQL spell differently, and this path runs on both.
     */
    private function resolveRoleForTenant(string $roleName, int $tenantId): ?int
    {
        $owned = $this->db->prepare('SELECT id FROM roles WHERE name = ? AND tenant_id = ? LIMIT 1');
        $owned->execute([$roleName, $tenantId]);
        $id = $owned->fetchColumn();
        if ($id !== false) {
            return (int) $id;
        }

        // Global roles are tenant-independent by definition (tenant_id IS NULL)
        $global = $this->db->prepare('SELECT id FROM roles WHERE name = ? AND tenant_id IS NULL LIMIT 1');
        $global->execute([$roleName]);
        $id = $global->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /** The signed-in person's profile id, or null. */
    private function callerProfileId(Request $request): ?int
    {
        $actor = $request->user;

        return is_object($actor) && isset($actor->profile_id) && is_int($actor->profile_id) && $actor->profile_id > 0
            ? $actor->profile_id
            : null;
    }
}
