<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Auth\RoleChecker;
use Whity\Auth\SignedInPerson;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Loyalty\LoyaltyAccounts;
use Whity\Core\Loyalty\LoyaltyPrograms;
use Whity\Core\Loyalty\LoyaltyRejectedException;
use Whity\Core\Loyalty\RedeemCheck;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;
use Whity\Mcp\Auth\McpCallerScope;

/**
 * Loyalty for one workspace (WHIT-1522, design section 45 §11, MK.29), under
 * `/api/loyalty`: programmes and their rewards, who collects, what one customer
 * has, adding stamps and points, handing over a reward, correcting a balance and
 * undoing an entry.
 *
 * The router gates each route (`loyalty:read`, `loyalty:write`,
 * `loyalty:manage`). Undoing needs `loyalty:write` for one's own entry of the
 * last day and `loyalty:manage` for any other.
 */
final class LoyaltyApiHandler
{
    private const PER_PAGE = 50;
    /** What an AI app or an API key is told that asks to turn the name check off or on. */
    public const PERSON_CHANGES_CHECK = 'Only a person can turn this off or on, in Whity\'s settings for loyalty: Sales › Loyalty › Programmes. They need the permission to manage loyalty.';

    public function __construct(
        private readonly LoyaltyPrograms $programs,
        private readonly LoyaltyAccounts $accounts,
        private readonly RoleChecker $roles,
        private readonly ?AuditLoggerInterface $audit = null,
        private readonly ?RedeemCheck $check = null,
    ) {
    }

    // ── the name check (WHIT-1988) ───────────────────────────────────────

    public function settings(Request $request): Response
    {
        return $this->run($request, fn (int $tenantId): Response => Response::json(['data' => ['redeem_check' => $this->check?->get($tenantId) ?? RedeemCheck::NAME]]));
    }

    public function updateSettings(Request $request): Response
    {
        // Only a person turns it off or on: not an AI app or an API key that may manage loyalty.
        if (!SignedInPerson::made($request)) {
            return Response::error(self::PERSON_CHANGES_CHECK, 403, ['code' => 'person_only']);
        }

        return $this->run($request, function (int $tenantId, ?int $actor) use ($request): Response {
            $check = $this->check ?? throw new \LogicException('No settings to change');
            if ($check->set($tenantId, JsonBody::parsed($request)['redeem_check'] ?? null)) {
                $this->record($check->asksName($tenantId) ? 'loyalty.name_check.on' : 'loyalty.name_check.off', $tenantId, $actor, 'loyalty_settings', $tenantId, []);
            }

            return Response::json(['data' => ['redeem_check' => $check->get($tenantId)]]);
        });
    }

    // ── programmes and rewards ───────────────────────────────────────────

    public function programs(Request $request): Response
    {
        return $this->run($request, function (int $tenantId): Response {
            $members = $this->programs->members($tenantId);
            $rewards = [];
            foreach ($this->programs->rewards($tenantId) as $reward) {
                $rewards[$reward['program_id']][] = $reward;
            }

            return Response::json(['data' => array_map(
                static fn (array $p): array => $p + ['members' => $members[$p['id']] ?? 0, 'rewards' => $rewards[$p['id']] ?? []],
                $this->programs->list($tenantId)
            )]);
        });
    }

    /** @param array<string, string> $params */
    public function program(Request $request, array $params): Response
    {
        return $this->run($request, fn (int $tenantId): Response => $this->whole($tenantId, (int) $params['id']));
    }

    public function createProgram(Request $request): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($request): Response {
            $program = $this->programs->create($tenantId, JsonBody::parsed($request), $actor);
            $this->record('loyalty.program.created', $tenantId, $actor, 'loyalty_program', $program['id'], ['name' => $program['name'], 'kind' => $program['kind']]);

            return $this->whole($tenantId, $program['id'], 201);
        });
    }

    /** @param array<string, string> $params */
    public function updateProgram(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($request, $params): Response {
            $before = $this->programs->get($tenantId, (int) $params['id']);
            $after = $this->programs->update($tenantId, $before['id'], JsonBody::parsed($request));
            $changed = array_keys(array_filter($after, static fn (mixed $value, string $key): bool => $value !== $before[$key], ARRAY_FILTER_USE_BOTH));
            if ($changed !== []) {
                $this->record('loyalty.program.changed', $tenantId, $actor, 'loyalty_program', $after['id'], ['name' => $after['name'], 'changed' => $changed, 'status' => $after['status']]);
            }

            return $this->whole($tenantId, $after['id']);
        });
    }

    /** @param array<string, string> $params */
    public function addReward(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($request, $params): Response {
            $reward = $this->programs->addReward($tenantId, (int) $params['id'], JsonBody::parsed($request));
            $this->record('loyalty.reward.created', $tenantId, $actor, 'loyalty_reward', $reward['id'], ['name' => $reward['name'], 'cost' => $reward['cost']]);

            return Response::json(['data' => $reward], 201);
        });
    }

    /** @param array<string, string> $params */
    public function updateReward(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($request, $params): Response {
            $before = $this->programs->reward($tenantId, (int) $params['id']);
            $after = $this->programs->updateReward($tenantId, $before['id'], JsonBody::parsed($request));
            if ($after !== $before) {
                $this->record('loyalty.reward.changed', $tenantId, $actor, 'loyalty_reward', $after['id'], ['name' => $after['name'], 'cost' => $after['cost'], 'cost_before' => $before['cost'], 'archived' => $after['archived']]);
            }

            return Response::json(['data' => $after]);
        });
    }

    // ── who collects ─────────────────────────────────────────────────────

    public function accounts(Request $request): Response
    {
        return $this->run($request, function (int $tenantId) use ($request): Response {
            $q = self::query($request);
            $limit = max(1, min(200, self::number($q, 'limit') ?? self::PER_PAGE));
            $offset = self::number($q, 'offset') ?? 0;
            $page = $this->accounts->list($tenantId, self::number($q, 'program_id'), $q['q'] ?? '', $limit, $offset);

            return Response::json(['data' => $page['data'], 'meta' => ['total' => $page['total'], 'limit' => $limit, 'offset' => $offset]]);
        });
    }

    /** @param array<string, string> $params */
    public function account(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId) use ($params): Response {
            $account = $this->accounts->get($tenantId, (int) $params['id']);

            return Response::json(['data' => $account + $this->accounts->entries($tenantId, $account['id'])]);
        });
    }

    /** @param array<string, string> $params */
    public function entries(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId) use ($request, $params): Response {
            $account = $this->accounts->get($tenantId, (int) $params['id']);

            return Response::json(['data' => $this->accounts->entries($tenantId, $account['id'], self::number(self::query($request), 'before'))]);
        });
    }

    /** @param array<string, string> $params */
    public function contact(Request $request, array $params): Response
    {
        return $this->run($request, fn (int $tenantId): Response => Response::json(['data' => $this->accounts->forContact($tenantId, (int) $params['id'])]));
    }

    // ── at the counter ───────────────────────────────────────────────────

    public function earn(Request $request): Response
    {
        return $this->run($request, fn (int $tenantId, ?int $actor): Response => self::written($this->accounts->earn($tenantId, JsonBody::parsed($request), $actor)));
    }

    public function redeem(Request $request): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($request): Response {
            $data = JsonBody::parsed($request);
            $result = $this->accounts->redeem($tenantId, $data, $actor, SignedInPerson::made($request));
            RedeemCheck::record($this->audit, $tenantId, $actor, $data['checked'] ?? null, $result);

            return self::written($result);
        });
    }

    /** @param array<string, string> $params */
    public function adjust(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($request, $params): Response {
            $result = $this->accounts->adjust($tenantId, (int) $params['id'], JsonBody::parsed($request), $actor);
            if (!$result['repeated']) {
                $this->recordEntry('loyalty.balance.corrected', $tenantId, $actor, $result);
            }

            return self::written($result);
        });
    }

    /** @param array<string, string> $params */
    public function reverse(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($request, $params): Response {
            $result = $this->accounts->reverse($tenantId, (int) $params['id'], JsonBody::parsed($request), $actor, $this->manages($request, $tenantId, $actor));
            if (!$result['repeated']) {
                $this->recordEntry('loyalty.entry.undone', $tenantId, $actor, $result);
            }

            return self::written($result);
        });
    }

    // ── helpers ──────────────────────────────────────────────────────────

    private function whole(int $tenantId, int $id, int $status = 200): Response
    {
        return Response::json(['data' => $this->programs->get($tenantId, $id) + [
            'members' => $this->programs->members($tenantId)[$id] ?? 0,
            'rewards' => $this->programs->rewards($tenantId, $id),
        ]], $status);
    }

    /** @param array{account: array<string, mixed>, entry: array<string, mixed>, repeated: bool} $result */
    private static function written(array $result): Response
    {
        return Response::json(['data' => ['account' => $result['account'], 'entry' => $result['entry']]], $result['repeated'] ? 200 : 201);
    }

    /** Whether the caller may undo anyone's entry: the person, and what they are acting through. */
    private function manages(Request $request, int $tenantId, ?int $actor): bool
    {
        return $actor !== null
            && $this->roles->hasPermissionForProfile($actor, CorePermissions::LOYALTY_MANAGE, $tenantId)
            && McpCallerScope::permits($request->user ?? McpCallerScope::active(), CorePermissions::LOYALTY_MANAGE, false);
    }

    /** @param array{account: array<string, mixed>, entry: array<string, mixed>, repeated: bool} $result */
    private function recordEntry(string $action, int $tenantId, ?int $actor, array $result): void
    {
        $this->record($action, $tenantId, $actor, 'loyalty_account', $result['account']['id'], [
            // Ids and points only: the name and the note stay in the customer's history, not in a log that outlives them.
            'entry_id' => $result['entry']['id'], 'points' => $result['entry']['points'],
        ]);
    }

    /** @param array<string, mixed> $metadata */
    private function record(string $action, int $tenantId, ?int $actor, string $type, int $id, array $metadata): void
    {
        $this->audit?->record($action, ['tenant_id' => $tenantId, 'actor_user_id' => $actor, 'target_type' => $type, 'target_id' => $id, 'metadata' => $metadata]);
    }

    /** @return array<string, string> */
    private static function query(Request $request): array
    {
        parse_str((string) parse_url($request->getPath(), PHP_URL_QUERY), $inPath);

        $query = [];
        foreach ($inPath + $_GET as $name => $value) {
            if (is_string($name) && is_string($value)) {
                $query[$name] = $value;
            }
        }

        return $query;
    }

    /** @param array<string, string> $q */
    private static function number(array $q, string $name): ?int
    {
        $value = $q[$name] ?? '';
        if ($value === '') {
            return null;
        }

        return preg_match('/^\d{1,9}$/', $value) === 1 ? (int) $value : throw LoyaltyRejectedException::field($name, $name . ' is a whole number');
    }

    /** @param callable(int, ?int): Response $work */
    private function run(Request $request, callable $work): Response
    {
        try {
            $tenantId = TenantContext::getTenantId();
            if ($tenantId === null || $tenantId === 0) {
                return Response::error('A workspace is needed for loyalty', 403);
            }
            $user = $request->user;

            return $work($tenantId, is_object($user) && isset($user->profile_id) && is_int($user->profile_id) ? $user->profile_id : null);
        } catch (LoyaltyRejectedException $e) {
            return Response::error($e->clientMessage, $e->status, $e->extra);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[LoyaltyApiHandler]', $e);

            return Response::error('Something went wrong with loyalty. Try again.', 500);
        }
    }
}
