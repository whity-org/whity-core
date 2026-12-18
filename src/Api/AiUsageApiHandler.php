<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Auth\RoleChecker;
use Whity\Core\Ai\AiUsageLedger;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;

/**
 * `GET /api/ai/usage` (WHIT-1642): what the calling workspace's AI model calls
 * used since a date, overall and by provider, model, purpose and day, from
 * the {@see AiUsageLedger} (`ai_usage`, migration 447).
 *
 * READ ONLY, behind `settings:read`: the same people who may see how the
 * workspace is set up and what its subscription is may see what its AI calls
 * used. It changes nothing, and nothing it answers names a person, an agent,
 * a prompt or a key. Every number is the calling workspace's own: the tenant
 * comes from {@see TenantContext}, never from the request.
 *
 * `since` is a date (YYYY-MM-DD, UTC); without it, the last 30 days. It may
 * reach back at most {@see self::MAX_DAYS} days and not past today.
 */
final class AiUsageApiHandler
{
    public const DEFAULT_DAYS = 30;
    public const MAX_DAYS = 366;

    /** @var \Closure(): int */
    private readonly \Closure $clock;

    /** @param (callable(): int)|null $clock seconds since the epoch; tests pin it */
    public function __construct(
        private readonly AiUsageLedger $ledger,
        private readonly RoleChecker $roleChecker,
        ?callable $clock = null,
    ) {
        $this->clock = $clock === null ? static fn (): int => time() : \Closure::fromCallable($clock);
    }

    /**
     * GET /api/ai/usage?since=YYYY-MM-DD
     *
     * @param array<string, mixed> $params
     */
    public function usage(Request $request, array $params = []): Response
    {
        $tenantId = TenantContext::getTenantId();
        if ($tenantId === null) {
            return Response::error('Tenant context is required', 403);
        }
        $actor = $request->user;
        $profileId = is_object($actor) && isset($actor->profile_id) && is_int($actor->profile_id) ? $actor->profile_id : null;
        if ($profileId === null || !$this->roleChecker->hasPermissionForProfile($profileId, CorePermissions::SETTINGS_READ, $tenantId)) {
            return Response::error('Insufficient permissions', 403, ['required' => CorePermissions::SETTINGS_READ]);
        }

        $now = ($this->clock)();
        $midnight = $now - ($now % 86400);
        $today = gmdate('Y-m-d', $midnight);
        $since = self::query($request)['since'] ?? null;
        if ($since === null || $since === '') {
            $since = gmdate('Y-m-d', $midnight - self::DEFAULT_DAYS * 86400);
        } else {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $since, new \DateTimeZone('UTC'));
            if ($parsed === false || $parsed->format('Y-m-d') !== $since) {
                return Response::error('Validation failed', 422, ['since' => 'since is a date written YYYY-MM-DD.']);
            }
            $earliest = gmdate('Y-m-d', $midnight - self::MAX_DAYS * 86400);
            if ($since < $earliest || $since > $today) {
                return Response::error('Validation failed', 422, ['since' => 'since is between ' . $earliest . ' and ' . $today . '.']);
            }
        }

        return Response::json(['data' => ['since' => $since] + $this->ledger->summary($tenantId, $since . ' 00:00:00')], 200);
    }

    /** @return array<string, string> */
    private static function query(Request $request): array
    {
        $query = [];
        $qs = parse_url($request->getPath(), PHP_URL_QUERY);
        if (is_string($qs) && $qs !== '') {
            parse_str($qs, $parsed);
            foreach ($parsed as $key => $value) {
                if (is_string($key) && is_string($value)) {
                    $query[$key] = $value;
                }
            }
        }
        foreach ($_GET as $key => $value) {
            if (is_string($key) && is_string($value) && !isset($query[$key])) {
                $query[$key] = $value;
            }
        }

        return $query;
    }
}
