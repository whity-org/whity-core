<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Auth\TenantConfinement;
use Whity\Core\Customers\ConsentPurposes;
use Whity\Core\Customers\ConsentRejectedException;
use Whity\Core\Customers\CustomerConsents;
use Whity\Core\Customers\CustomerExport;
use Whity\Core\Customers\CustomerReach;
use Whity\Core\Customers\MyOrders;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\RateLimit\RateLimits;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Store\SharedStoreInterface;
use Whity\Http\JsonBody;
use Whity\Sdk\Customers\ConsentPurpose;

/**
 * One customer across workspaces (WHIT-1593, design section 45 §5.4): the
 * person's platforms, "My orders" across vendors, their consents, and an export
 * of everything about them.
 *
 * Unpermissioned, like the other `/api/me` routes: every read is bound to the
 * caller's own profile, from the validated session, and to the workspaces they
 * hold an active membership in ({@see CustomerReach}). A workspace or platform
 * that isn't theirs answers 404, the same as one that doesn't exist. A session
 * confined to one workspace's own sign-in provider (#2249) sees that workspace
 * alone.
 */
final class MeCustomerApiHandler
{
    /**
     * @param \Closure(Request): ?array<string, mixed> $claims the validated session's claims, or null ({@see \Whity\Auth\RequestSession})
     * @param (\Closure(): \DateTimeImmutable)|null $clock
     */
    public function __construct(
        private readonly \Closure $claims,
        private readonly CustomerReach $reach,
        private readonly MyOrders $orders,
        private readonly CustomerConsents $consents,
        private readonly CustomerExport $export,
        private readonly SharedStoreInterface $store,
        private readonly ?\Closure $clock = null,
    ) {
    }

    /** GET /api/me/platforms */
    public function platforms(Request $request): Response
    {
        return $this->run($request, fn (int $me, ?int $confined): Response => Response::json([
            'data' => array_map(static fn (array $p): array => [
                'id' => $p['platform_id'], 'name' => $p['name'], 'handle' => $p['handle'], 'status' => $p['status'],
                'joined_at' => $p['joined_at'], 'marketing' => $p['marketing'], 'share' => $p['share'],
            ], $this->reach->platforms($me, $confined)),
        ]));
    }

    /** GET /api/me/orders?when=upcoming|past&platform= */
    public function orders(Request $request): Response
    {
        return $this->run($request, function (int $me, ?int $confined) use ($request): Response {
            $q = PublicBookingApiHandler::query($request);
            $when = ($q['when'] ?? 'upcoming') === 'past' ? 'past' : 'upcoming';
            $platform = $q['platform'] ?? '';
            if ($platform !== '' && preg_match('/^[1-9]\d{0,9}$/', $platform) !== 1) {
                return Response::error('Choose a platform from the list.', 422, ['field' => 'platform']);
            }

            return Response::json(['data' => $this->orders->list($me, $confined, $when, $platform === '' ? null : (int) $platform, $this->now())]);
        });
    }

    /** GET /api/me/consents */
    public function consents(Request $request): Response
    {
        return $this->run($request, function (int $me, ?int $confined): Response {
            $current = $this->consents->current($me);
            $purposes = $this->consents->purposes();
            $workspaces = array_map(fn (array $ws): array => [
                'id' => $ws['id'],
                'name' => $ws['name'],
                'handle' => $ws['handle'],
                'consents' => $this->answers($purposes->forWorkspace($ws['id']), $current['workspaces'][$ws['id']] ?? []),
            ], $this->reach->workspaces($me, $confined));
            $platforms = array_map(fn (array $p): array => [
                'id' => $p['platform_id'],
                'name' => $p['name'],
                'handle' => $p['handle'],
                'consents' => $this->answers($purposes->forPlatform($p['owner_tenant_id']), $current['platforms'][$p['platform_id']] ?? []),
            ], array_values(array_filter($this->reach->platforms($me, $confined), static fn (array $p): bool => $p['status'] === 'active')));

            return Response::json(['data' => [
                'fulfil_days' => CustomerConsents::FULFIL_DAYS,
                'platforms' => $platforms,
                'workspaces' => $workspaces,
            ]]);
        });
    }

    /**
     * POST /api/me/consents {scope: workspace|platform, id, purpose, granted}
     */
    public function answer(Request $request): Response
    {
        return $this->run($request, function (int $me, ?int $confined) use ($request): Response {
            $body = JsonBody::parsed($request);
            $scope = $body['scope'] ?? null;
            $id = $body['id'] ?? null;
            $purpose = $body['purpose'] ?? null;
            $granted = $body['granted'] ?? null;
            if (!in_array($scope, [ConsentPurpose::WORKSPACE, ConsentPurpose::PLATFORM], true)) {
                return Response::error('Choose a workspace or a platform.', 422, ['field' => 'scope']);
            }
            if (!is_int($id) || $id <= 0) {
                return Response::error('Choose a workspace or a platform.', 422, ['field' => 'id']);
            }
            if (!is_string($purpose) || preg_match('/^[a-z][a-z0-9_.-]{0,79}$/', $purpose) !== 1) {
                return Response::error('Choose something from the list.', 422, ['field' => 'purpose']);
            }
            if (!is_bool($granted)) {
                return Response::error('Say yes or no.', 422, ['field' => 'granted']);
            }
            if ($scope === ConsentPurpose::WORKSPACE) {
                if ($this->reach->workspace($me, $confined, $id) === null) {
                    throw ConsentRejectedException::notFound();
                }
                $done = $this->consents->answerWorkspace($me, $id, $purpose, $granted);
            } else {
                $platform = $this->reach->platform($me, $confined, $id) ?? throw ConsentRejectedException::notFound();
                $done = $this->consents->answerPlatform($me, $id, $platform['owner_tenant_id'], $purpose, $granted);
            }

            return Response::json(['data' => ['scope' => $scope, 'id' => $id, 'purpose' => $purpose, 'granted' => $done['granted'], 'at' => $done['at']]]);
        });
    }

    /** GET /api/me/export: a JSON file to keep. */
    public function export(Request $request): Response
    {
        return $this->run($request, function (int $me, ?int $confined): Response {
            $limited = RateLimits::customerExportPerPerson()->take($this->store, 'customer-export:p' . $me);
            if ($limited !== null) {
                return $limited;
            }
            $now = $this->now();
            $json = json_encode($this->export->of($me, $confined, $now), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

            return new Response(200, $json, [
                'Content-Type' => 'application/json; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="whity-my-data-' . substr($now, 0, 10) . '.json"',
            ]);
        });
    }

    /**
     * Each purpose with the person's latest answer, or none.
     *
     * @param array<string, ConsentPurpose> $purposes
     * @param array<string, array{granted: bool, at: string}> $given
     * @return list<array<string, mixed>>
     */
    private function answers(array $purposes, array $given): array
    {
        return array_values(array_map(static fn (ConsentPurpose $p): array => ConsentPurposes::present($p) + [
            'granted' => $given[$p->key()]['granted'] ?? false,
            'at' => $given[$p->key()]['at'] ?? null,
        ], $purposes));
    }

    /** @param \Closure(int, ?int): Response $work */
    private function run(Request $request, \Closure $work): Response
    {
        try {
            $claims = ($this->claims)($request);
            $me = is_array($claims) && is_int($claims['profile_id'] ?? null) ? $claims['profile_id'] : null;
            if ($me === null || $me <= 0) {
                return Response::error('Sign in to see your account.', 401);
            }
            $answer = $work($me, TenantConfinement::of($claims));
        } catch (ConsentRejectedException $e) {
            $answer = Response::error($e->words, $e->status, ['code' => $e->reason]);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[MeCustomerApiHandler]', $e);
            $answer = Response::error('Something went wrong. Please try again.', 500);
        }

        return $answer->withHeaders(['Cache-Control' => 'private, no-store']);
    }

    private function now(): string
    {
        return ($this->clock !== null ? ($this->clock)() : new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
