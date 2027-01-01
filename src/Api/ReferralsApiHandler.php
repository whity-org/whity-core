<?php

declare(strict_types=1);

namespace Whity\Api;

use DateTimeImmutable;
use DateTimeZone;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Loyalty\LoyaltyRejectedException;
use Whity\Core\Loyalty\Referrals\Referrals;
use Whity\Core\RateLimit\RateLimits;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Store\SharedStoreInterface;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;

/**
 * Customer referrals for one workspace (WHIT-1551), under
 * `/api/loyalty/referrals`: the settings, who invited whom, the perks that wait
 * for a person, a customer's code, a code typed at the counter and how it is
 * doing.
 *
 * The router gates each route (`loyalty:referrals:view`,
 * `loyalty:referrals:manage`, and `loyalty:write` at the counter). Typing codes
 * is limited for each person, so codes can't be guessed from the counter.
 */
final class ReferralsApiHandler
{
    private const PER_PAGE = 50;
    private const MOST_DAYS = 366;

    /**
     * @param \Closure(int): string $zone the workspace's time zone
     * @param \Closure(int): ?string $handleOf the workspace's @handle
     * @param (\Closure(): DateTimeImmutable)|null $clock in UTC
     */
    public function __construct(
        private readonly Referrals $referrals,
        private readonly SharedStoreInterface $store,
        private readonly \Closure $zone,
        private readonly \Closure $handleOf,
        private readonly ?AuditLoggerInterface $audit = null,
        private readonly ?\Closure $clock = null,
    ) {
    }

    public function settings(Request $request): Response
    {
        return $this->run($request, fn (int $tenantId): Response => Response::json(['data' => $this->referrals->settings()->get($tenantId)]));
    }

    public function updateSettings(Request $request): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($request): Response {
            $settings = $this->referrals->settings()->update($tenantId, JsonBody::parsed($request), $actor);
            $this->record('loyalty.referrals.changed', $tenantId, $actor, 'referral_settings', $tenantId, ['enabled' => $settings['enabled'], 'approval' => $settings['approval']]);

            return Response::json(['data' => $settings]);
        });
    }

    public function list(Request $request): Response
    {
        return $this->run($request, function (int $tenantId) use ($request): Response {
            $q = self::query($request);
            $status = ($q['status'] ?? '') === '' ? null : $q['status'];
            if ($status !== null && !in_array($status, [...Referrals::STATUSES, 'waiting'], true)) {
                throw LoyaltyRejectedException::field('status', 'status is joined, qualified, rewarded, rejected, reversed or waiting');
            }
            $limit = self::number($q, 'limit') ?? self::PER_PAGE;
            $offset = self::number($q, 'offset') ?? 0;
            $page = $this->referrals->list($tenantId, $status, self::number($q, 'contact_id'), $limit, $offset);

            return Response::json(['data' => $page['data'], 'meta' => ['total' => $page['total'], 'limit' => min(200, max(1, $limit)), 'offset' => $offset]]);
        });
    }

    /** @param array<string, string> $params */
    public function show(Request $request, array $params): Response
    {
        return $this->run($request, fn (int $tenantId): Response => Response::json(['data' => $this->referrals->get($tenantId, (int) $params['id'])]));
    }

    /** @param array<string, string> $params */
    public function approve(Request $request, array $params): Response
    {
        return $this->decide($request, $params, true);
    }

    /** @param array<string, string> $params */
    public function reject(Request $request, array $params): Response
    {
        return $this->decide($request, $params, false);
    }

    /** @param array<string, string> $params */
    public function code(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId) use ($params): Response {
            $code = $this->referrals->codeFor($tenantId, (int) $params['id']);

            return Response::json(['data' => ['code' => $code['code'], 'expires_at' => $code['expires_at'], 'link' => $this->link($tenantId, $code['code'])]]);
        });
    }

    /** A code typed at the counter, for a customer who hasn't bought yet. */
    public function attach(Request $request): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($request): Response {
            $limited = RateLimits::referralCodePerPerson()->take($this->store, 'referral:attach:' . $tenantId . ':' . ($actor ?? 0));
            if ($limited !== null) {
                return $limited;
            }
            $body = JsonBody::parsed($request);
            $contactId = $body['contact_id'] ?? null;
            if (!is_int($contactId) || $contactId < 1) {
                throw LoyaltyRejectedException::field('contact_id', 'Choose a customer', 'choose_contact_id');
            }
            $code = $body['code'] ?? null;
            if (!is_string($code) || trim($code) === '' || strlen($code) > 20) {
                throw LoyaltyRejectedException::field('code', 'Type the code they were given');
            }
            if (!$this->referrals->hasContact($tenantId, $contactId)) {
                throw LoyaltyRejectedException::notFound('Contact');
            }
            $outcome = $this->referrals->attribute($tenantId, $code, $contactId, null, 'counter', $actor);
            if ($outcome['attribution_id'] !== null) {
                $this->record('loyalty.referral.attached', $tenantId, $actor, 'contact', $contactId, ['attribution_id' => $outcome['attribution_id']]);
            }

            return Response::json(['data' => $outcome]);
        });
    }

    public function summary(Request $request): Response
    {
        return $this->run($request, function (int $tenantId) use ($request): Response {
            $q = self::query($request);
            $zone = $this->zoneOf($tenantId);
            $today = $this->now()->setTimezone($zone)->setTime(0, 0);
            $to = self::day($q, 'to', $zone) ?? $today;
            $from = self::day($q, 'from', $zone) ?? $to->modify('first day of this month');
            if ($from > $to) {
                throw LoyaltyRejectedException::field('from', 'from is on or before to', 'dates_order');
            }
            if ($from->diff($to)->days >= self::MOST_DAYS) {
                throw LoyaltyRejectedException::field('from', 'Choose at most a year', 'dates_long');
            }
            $utc = static fn (DateTimeImmutable $at): string => $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');

            return Response::json(['data' => ['from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d')]
                + $this->referrals->totals($tenantId, $utc($from), $utc($to->modify('+1 day')))
                + ['refusals' => $this->referrals->refusals($tenantId, 20)]]);
        });
    }

    /** @param array<string, string> $params */
    private function decide(Request $request, array $params, bool $approve): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($params, $approve): Response {
            if ($actor === null) {
                return Response::error('A person gives or refuses a perk', 403);
            }
            $id = (int) $params['id'];
            $referral = $approve ? $this->referrals->approve($tenantId, $id, $actor) : $this->referrals->decline($tenantId, $id, $actor);
            $this->record($approve ? 'loyalty.referral.approved' : 'loyalty.referral.declined', $tenantId, $actor, 'contact', $referral['referrer']['contact_id'], [
                'name' => $referral['referrer']['name'], 'friend' => $referral['friend']['name'], 'attribution_id' => $id, 'status' => $referral['status'],
            ]);

            return Response::json(['data' => $referral]);
        });
    }

    private function link(int $tenantId, string $code): string
    {
        $handle = ($this->handleOf)($tenantId);

        return $handle === null ? '' : '/@' . $handle . '/r/' . $code;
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

    /** @param array<string, string> $q */
    private static function day(array $q, string $name, DateTimeZone $zone): ?DateTimeImmutable
    {
        $value = $q[$name] ?? '';
        if ($value === '') {
            return null;
        }
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $zone);

        return $parsed !== false && $parsed->format('Y-m-d') === $value ? $parsed : throw LoyaltyRejectedException::field($name, $name . ' is a date written YYYY-MM-DD');
    }

    private function zoneOf(int $tenantId): DateTimeZone
    {
        try {
            return new DateTimeZone(($this->zone)($tenantId));
        } catch (\Exception) {
            return new DateTimeZone('UTC');
        }
    }

    private function now(): DateTimeImmutable
    {
        return $this->clock === null ? new DateTimeImmutable('now', new DateTimeZone('UTC')) : ($this->clock)();
    }

    /** @param callable(int, ?int): Response $work */
    private function run(Request $request, callable $work): Response
    {
        try {
            $tenantId = TenantContext::getTenantId();
            if ($tenantId === null || $tenantId === 0) {
                return Response::error('A workspace is needed for referrals', 403);
            }
            $user = $request->user;

            return $work($tenantId, is_object($user) && isset($user->profile_id) && is_int($user->profile_id) ? $user->profile_id : null);
        } catch (LoyaltyRejectedException $e) {
            return Response::error($e->clientMessage, $e->status, $e->extra);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[ReferralsApiHandler]', $e);

            return Response::error('Something went wrong with referrals. Try again.', 500);
        }
    }
}
