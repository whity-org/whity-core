<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Platform\OwnedPlatform;
use Whity\Core\Platform\PlatformCategories;
use Whity\Core\Platform\PlatformInput;
use Whity\Core\Platform\PlatformPart;
use Whity\Core\Platform\PlatformPlans;
use Whity\Core\Platform\PlatformRejectedException;
use Whity\Core\Platform\PlatformReports;
use Whity\Core\Platform\PlatformRules;
use Whity\Core\Platform\Platforms;
use Whity\Core\Platform\PlatformVendors;
use Whity\Core\Platform\VendorBilling;
use Whity\Core\Platform\VendorEvents;
use Whity\Core\Platform\VendorLifecycle;
use Whity\Core\RateLimit\RateLimits;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Store\SharedStoreInterface;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;

/**
 * A platform, for the workspace that owns it (WHIT-1519, design section 45 §4.4,
 * register MK.2 to MK.6), under `/api/platform`: the platform itself, its
 * vendors, rules, plans, categories and reports.
 *
 * Every route is gated in the router (`platform:read`, `platform:vendors`,
 * `platform:rules`). Everything here starts from {@see OwnedPlatform}, made from
 * the workspace the request is in, so there is no platform id in any address: a
 * workspace that owns none gets 404, and a vendor's number of another platform
 * too. Nothing of a vendor's own workspace is in any answer, its id included.
 *
 * @phpstan-import-type Vendor from PlatformVendors
 */
final class PlatformApiHandler
{
    private const COMMISSION = 'own_commission_bp';

    /**
     * @param \Closure(int): list<PlatformPart> $plugins       those on in a workspace
     * @param \Closure(int, string, int): bool  $hasPermission profile, permission, workspace
     */
    public function __construct(
        private readonly Platforms $platforms,
        private readonly PlatformVendors $vendors,
        private readonly VendorLifecycle $lifecycle,
        private readonly PlatformRules $rules,
        private readonly PlatformPlans $plans,
        private readonly PlatformCategories $categories,
        private readonly PlatformReports $reports,
        private readonly VendorEvents $events,
        private readonly \Closure $plugins,
        private readonly \Closure $hasPermission,
        private readonly SharedStoreInterface $store,
        private readonly ?AuditLoggerInterface $audit = null,
        private readonly ?VendorBilling $billing = null,
    ) {
    }

    // ---- the platform ----

    public function show(Request $request): Response
    {
        return $this->run($request, function (int $tenantId): array {
            $platform = $this->platforms->get($tenantId);
            if ($platform === null) {
                return ['data' => null];
            }
            $screens = [];
            foreach (($this->plugins)($tenantId) as $part) {
                foreach ($part->screens as $id) {
                    $screens[] = ['plugin' => $part->plugin, 'id' => $id];
                }
            }

            return ['data' => $platform + ['vendors' => $this->vendors->counts($this->owned($tenantId)), 'screens' => $screens]];
        });
    }

    public function create(Request $request): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($request): array {
            $platform = $this->platforms->create($tenantId, JsonBody::parsed($request), $actor);
            $this->log($tenantId, $actor, 'platform.created', 'platform', $platform['id'], $platform['name']);

            return ['data' => $platform];
        }, 201);
    }

    public function update(Request $request): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($request): array {
            $platform = $this->platforms->update($this->owned($tenantId), JsonBody::parsed($request));
            $this->log($tenantId, $actor, 'platform.changed', 'platform', $platform['id'], $platform['name']);

            return ['data' => $platform];
        });
    }

    // ---- vendors ----

    public function vendors(Request $request): Response
    {
        return $this->run($request, function (int $tenantId) use ($request): array {
            $q = PublicBookingApiHandler::query($request);
            $limit = self::number($q['limit'] ?? '50', 'limit');
            $offset = self::number($q['offset'] ?? '0', 'offset');
            $list = $this->vendors->list($this->owned($tenantId), [
                'status' => ($q['status'] ?? '') === '' ? null : $q['status'],
                'plan_id' => isset($q['plan_id']) ? self::number($q['plan_id'], 'plan_id') : null,
                'category_id' => isset($q['category_id']) ? self::number($q['category_id'], 'category_id') : null,
                'q' => $q['q'] ?? null,
            ], $limit, $offset);

            return ['data' => $this->withPayments($this->owned($tenantId), $list['data']), 'meta' => ['total' => $list['total'], 'counts' => $list['counts']]];
        });
    }

    /** @param array<string, string> $params */
    public function vendor(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId) use ($params): array {
            $platform = $this->owned($tenantId);
            $id = (int) $params['id'];
            $questions = [];
            foreach (($this->plugins)($tenantId) as $part) {
                foreach ($part->questions as $key => $field) {
                    $questions[] = PlatformPart::present($key, $field);
                }
            }

            return ['data' => $this->withPayments($platform, [$this->vendors->get($platform, $id)])[0] + ['applications' => $this->vendors->applications($platform, $id), 'questions' => $questions]];
        });
    }

    public function invite(Request $request): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($request): array|Response {
            $platform = $this->owned($tenantId);
            $body = JsonBody::parsed($request);
            $handle = $body['handle'] ?? null;
            if (!is_string($handle) || trim($handle) === '' || strlen($handle) > 255) {
                throw PlatformRejectedException::field('handle', 'Write the workspace\'s @handle', code: 'handle_needed');
            }
            $terms = $this->terms($body, $tenantId, $actor);
            // Each one lands on somebody's Waiting for you, and says whether a handle exists.
            $limited = RateLimits::platformInvitationsPerWorkspace()->take($this->store, 'platform:invite:' . $tenantId);

            return $limited ?? $this->vendorIs($platform, $this->lifecycle->invite($platform, $handle, $terms, $actor));
        }, 201);
    }

    /** @param array<string, string> $params */
    public function updateVendor(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($request, $params): array {
            $platform = $this->owned($tenantId);

            return $this->vendorIs($platform, $this->lifecycle->update($platform, (int) $params['id'], $this->terms(JsonBody::parsed($request), $tenantId, $actor), $actor));
        });
    }

    /** @param array<string, string> $params */
    public function approve(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($request, $params): array {
            $body = JsonBody::parsed($request);
            $platform = $this->owned($tenantId);

            return $this->vendorIs($platform, $this->lifecycle->approve($platform, (int) $params['id'], self::application($body), $this->terms($body, $tenantId, $actor), $actor));
        });
    }

    /** @param array<string, string> $params */
    public function refuse(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($request, $params): array {
            $body = JsonBody::parsed($request);
            $platform = $this->owned($tenantId);

            return $this->vendorIs($platform, $this->lifecycle->refuse($platform, (int) $params['id'], self::application($body), $body['reason'] ?? null, $actor));
        });
    }

    /** @param array<string, string> $params */
    public function suspend(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($request, $params): array {
            $platform = $this->owned($tenantId);

            return $this->vendorIs($platform, $this->lifecycle->suspend($platform, (int) $params['id'], JsonBody::parsed($request)['reason'] ?? null, $actor));
        });
    }

    /** @param array<string, string> $params */
    public function resume(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($params): array {
            $platform = $this->owned($tenantId);

            return $this->vendorIs($platform, $this->lifecycle->resume($platform, (int) $params['id'], $actor));
        });
    }

    /** @param array<string, string> $params */
    public function remove(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($request, $params): array {
            $platform = $this->owned($tenantId);

            return $this->vendorIs($platform, $this->lifecycle->remove($platform, (int) $params['id'], JsonBody::parsed($request)['reason'] ?? null, $actor));
        });
    }

    /** @param array<string, string> $params */
    public function withdraw(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($params): array {
            $this->lifecycle->withdraw($this->owned($tenantId), (int) $params['id'], $actor);

            return ['data' => ['id' => (int) $params['id'], 'withdrawn' => true]];
        });
    }

    // ---- rules ----

    public function rules(Request $request): Response
    {
        return $this->run($request, fn (int $tenantId): array => ['data' => $this->rules->list($this->owned($tenantId))]);
    }

    /** @param array<string, string> $params */
    public function setRule(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($request, $params): array {
            $platform = $this->owned($tenantId);
            $body = JsonBody::parsed($request);
            $set = $this->rules->set($platform, $params['key'], $body['value'] ?? null, $actor, $body['from'] ?? null);
            $at = ['owner_tenant_id' => $tenantId, 'platform_id' => $platform->id];
            $this->events->ruleChanged($at, $params['key'], $set['value'], $set['from'], $actor);
            $rule = array_column($this->rules->list($platform), null, 'key')[$params['key']];
            $this->log($tenantId, $actor, 'platform.rule_changed', 'platform', $platform->id, $rule['label']);

            return ['data' => $rule];
        });
    }

    /** @param array<string, string> $params */
    public function ruleHistory(Request $request, array $params): Response
    {
        return $this->run($request, fn (int $tenantId): array => ['data' => $this->rules->history($this->owned($tenantId)->id, $params['key'])]);
    }

    // ---- plans ----

    public function plans(Request $request): Response
    {
        return $this->run($request, function (int $tenantId) use ($request): array {
            $platform = $this->owned($tenantId);
            $vendors = $this->plans->vendorCounts($platform);

            return ['data' => array_map(
                static fn (array $plan): array => $plan + ['vendors' => $vendors[$plan['id']] ?? 0],
                $this->plans->list($platform->id, (PublicBookingApiHandler::query($request)['archived'] ?? '') === 'true')
            )];
        });
    }

    public function createPlan(Request $request): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($request): array {
            $plan = $this->plans->create($this->owned($tenantId), JsonBody::parsed($request), $actor);
            $this->log($tenantId, $actor, 'platform.plan_created', 'platform_plan', $plan['id'], $plan['name']);

            return ['data' => $plan + ['vendors' => 0]];
        }, 201);
    }

    /** @param array<string, string> $params */
    public function updatePlan(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($request, $params): array {
            $platform = $this->owned($tenantId);
            $plan = $this->plans->update($platform, (int) $params['id'], JsonBody::parsed($request), $actor);
            $this->log($tenantId, $actor, 'platform.plan_changed', 'platform_plan', $plan['id'], $plan['name']);

            return ['data' => $plan + ['vendors' => $this->plans->vendorCounts($platform)[$plan['id']] ?? 0]];
        });
    }

    // ---- categories ----

    public function categories(Request $request): Response
    {
        return $this->run($request, function (int $tenantId): array {
            $asked = $this->categoryFields($tenantId);

            return [
                'data' => $this->categories->list($this->owned($tenantId)->id),
                'meta' => ['fields' => array_map(PlatformPart::present(...), array_keys($asked), $asked)],
            ];
        });
    }

    public function createCategory(Request $request): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($request): array {
            $category = $this->categories->create($this->owned($tenantId), JsonBody::parsed($request), $this->categoryFields($tenantId));
            $this->log($tenantId, $actor, 'platform.category_created', 'platform_category', $category['id'], $category['name']);

            return ['data' => $category];
        }, 201);
    }

    /** @param array<string, string> $params */
    public function updateCategory(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($request, $params): array {
            $category = $this->categories->update($this->owned($tenantId), (int) $params['id'], JsonBody::parsed($request), $this->categoryFields($tenantId));
            $this->log($tenantId, $actor, 'platform.category_changed', 'platform_category', $category['id'], $category['name']);

            return ['data' => $category];
        });
    }

    /** @param array<string, string> $params */
    public function deleteCategory(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($params): array {
            $platform = $this->owned($tenantId);
            $id = (int) $params['id'];
            $name = array_column($this->categories->list($platform->id), 'name', 'id')[$id] ?? [];
            $this->categories->delete($platform, $id);
            $this->log($tenantId, $actor, 'platform.category_deleted', 'platform_category', $id, $name);

            return ['data' => ['id' => $id, 'deleted' => true]];
        });
    }

    // ---- reports ----

    public function reports(Request $request): Response
    {
        return $this->run($request, fn (int $tenantId): array => ['data' => $this->reports->list($this->owned($tenantId))]);
    }

    /** @param array<string, string> $params */
    public function report(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId) use ($request, $params): array {
            $q = PublicBookingApiHandler::query($request);

            return ['data' => $this->reports->run($this->owned($tenantId), $params['key'], $q['from'] ?? null, $q['until'] ?? null)];
        });
    }

    // ---- helpers ----

    private function owned(int $tenantId): OwnedPlatform
    {
        return $this->platforms->owned($tenantId) ?? throw PlatformRejectedException::notFound('Platform');
    }

    /**
     * @param Vendor $vendor
     * @return array{data: array<string, mixed>}
     */
    private function vendorIs(OwnedPlatform $platform, array $vendor): array
    {
        return ['data' => $this->withPayments($platform, [$vendor])[0]];
    }

    /**
     * Each with what it pays for its plan, or null when there is nothing to pay.
     *
     * @param list<Vendor> $vendors
     * @return list<array<string, mixed>>
     */
    private function withPayments(OwnedPlatform $platform, array $vendors): array
    {
        $payments = $this->billing?->ofVendors($platform, array_column($vendors, 'id')) ?? [];

        return array_map(static fn (array $vendor): array => $vendor + ['payment' => $payments[$vendor['id']] ?? null], $vendors);
    }

    /** @return array<string, \Whity\Sdk\Platform\PlatformField> */
    private function categoryFields(int $tenantId): array
    {
        return array_merge(...array_map(static fn (PlatformPart $p): array => $p->fields, ($this->plugins)($tenantId)));
    }

    /**
     * A vendor's plan, categories and commission from a body. The commission is
     * money the platform gives up, so it takes `platform:rules` too.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function terms(array $body, int $tenantId, ?int $actor): array
    {
        $terms = array_intersect_key($body, ['plan_id' => 0, 'category_ids' => 0, self::COMMISSION => 0]);
        if (array_key_exists(self::COMMISSION, $terms) && ($actor === null || !($this->hasPermission)($actor, CorePermissions::PLATFORM_RULES, $tenantId))) {
            throw PlatformRejectedException::field(self::COMMISSION, 'You can\'t change a vendor\'s commission here. Ask someone who may set the platform\'s rules.', 403, 'commission_denied');
        }

        return $terms;
    }

    /** @param array<string, mixed> $body */
    private static function application(array $body): int
    {
        $id = $body['application_id'] ?? null;

        return is_int($id) && $id > 0 ? $id : throw PlatformRejectedException::field('application_id', 'application_id is the application you read');
    }

    private static function number(string $value, string $field): int
    {
        return preg_match('/^[0-9]{1,9}$/', $value) === 1 ? (int) $value : throw PlatformRejectedException::field($field, "{$field} is a whole number");
    }

    /** @param array<string, string> $name */
    private function log(int $tenantId, ?int $actor, string $action, string $type, int $id, array $name): void
    {
        $this->audit?->record($action, [
            'tenant_id' => $tenantId, 'actor_user_id' => $actor, 'target_type' => $type, 'target_id' => $id, 'metadata' => ['name' => $name['en'] ?? $name['ar'] ?? ''],
        ]);
    }

    /** @param \Closure(int, ?int): (array<string, mixed>|Response) $work */
    private function run(Request $request, \Closure $work, int $status = 200): Response
    {
        $tenantId = TenantContext::getTenantId();
        if ($tenantId === null || $tenantId <= 0) {
            return Response::error('A platform belongs to a workspace. Open one first.', 403);
        }
        try {
            $done = $work($tenantId, isset($request->user->profile_id) && is_int($request->user->profile_id) ? $request->user->profile_id : null);

            return $done instanceof Response ? $done : Response::json(PlatformInput::answer($done), $status);
        } catch (PlatformRejectedException $e) {
            return Response::error($e->clientMessage, $e->status, $e->extra);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[PlatformApiHandler] failed', $e);

            return Response::error('Something went wrong with the platform. Try again.', 500);
        }
    }
}
