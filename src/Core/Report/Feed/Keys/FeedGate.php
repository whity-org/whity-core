<?php

declare(strict_types=1);

namespace Whity\Core\Report\Feed\Keys;

use PDO;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\RateLimit\ClientIp;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Http\Request;

/**
 * Everything a feed request passes before a dataset is read, and what is
 * counted after (WHIT-1470, design section 43 §5.4, §6, DF.11–DF.15).
 *
 * In order: the feed is on for the deployment; the request came over HTTPS;
 * there is no key in the address; the address is not locked out; the
 * Authorization header carries a live key; its person is still an active
 * member and still holds `feed:use`; the workspace has not turned the feed
 * off; the key, the workspace and the day's volume are within their limits.
 * Each refusal is a {@see FeedRefusal} with a status and a plain message.
 *
 * After the answer, {@see finish()} counts the request and its rows on the
 * key's day, against the workspace's daily volume, and audits the key's first
 * use of the day.
 */
final class FeedGate
{
    /**
     * @param \Closure(int, int): callable              $permissionsFor (profile, workspace) => capability closure
     * @param \Closure(int): bool                       $workspaceFeedOn whether `feed.enabled` is on
     * @param \Closure(int): string                     $todayFor        the workspace's date today, `Y-m-d`
     * @param \Closure(int): (array{used: int, limit: int, resets_at: string|null}|null) $volume
     *        the workspace's rows today against `feed.rows.per_day`, null when unlimited
     * @param \Closure(int, int): void                  $countRows       (workspace, rows) to the daily meter
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly FeedKeys $keys,
        private readonly FeedAccess $access,
        private readonly \Closure $permissionsFor,
        private readonly \Closure $workspaceFeedOn,
        private readonly \Closure $todayFor,
        private readonly \Closure $volume,
        private readonly \Closure $countRows,
        private readonly ?AuditLoggerInterface $audit,
        private readonly bool $enabled = true,
        private readonly bool $allowLocalHttp = false,
    ) {
    }

    /**
     * @param array<string, string> $query
     */
    public function admit(Request $request, array $query): FeedCaller|FeedRefusal
    {
        if (!$this->enabled) {
            return new FeedRefusal(404, 'NotFound', 'The data feed is turned off on this server.');
        }
        if (!FeedAccess::isHttps($request, $this->allowLocalHttp)) {
            return new FeedRefusal(403, 'HttpsRequired', 'The data feed answers over HTTPS only. Use the https:// address shown on Connect a tool.');
        }
        if (FeedAccess::keyInAddress($query)) {
            return new FeedRefusal(400, 'KeyInAddress', 'Never put a feed key in the address. Send it as the password with the user name "key" (Basic), or as a Bearer token.');
        }
        $ipHash = $this->access->ipHash(ClientIp::limitKey($request));
        $locked = $this->access->lockedFor($ipHash);
        if ($locked !== null) {
            return new FeedRefusal(429, 'TooManyAttempts', 'Too many wrong keys from this address. Try again in 15 minutes.', $locked);
        }
        $secret = FeedAccess::secretFrom($request);
        if ($secret === null) {
            return new FeedRefusal(401, 'Unauthorized', 'Sign in with a feed key: user name "key", and the key as the password.', null, true);
        }
        $key = $secret === '' ? null : $this->keys->findBySecret($secret);
        if ($key === null) {
            $this->access->failed($ipHash);

            return new FeedRefusal(401, 'Unauthorized', 'This feed key is not valid. It may have expired or been revoked. Make a new one on Connect a tool.', null, true);
        }
        $tenantId = (int) $key['tenant_id'];
        $profileId = (int) $key['profile_id'];
        if (!$this->isActiveMember($tenantId, $profileId)) {
            return new FeedRefusal(401, 'Unauthorized', 'This feed key\'s person is no longer in the workspace, so the key has stopped working.', null, true);
        }
        $can = ($this->permissionsFor)($profileId, $tenantId);
        if (!$can(CorePermissions::FEED_USE)) {
            return new FeedRefusal(403, 'Forbidden', 'This feed key\'s person can no longer connect reporting tools, so the key has stopped working.');
        }
        if (!($this->workspaceFeedOn)($tenantId)) {
            return new FeedRefusal(403, 'FeedOff', 'This workspace has turned its data feed off. An owner can turn it back on in Settings, Connect a tool.');
        }
        $wait = $this->access->admit($tenantId, (int) $key['id']);
        if ($wait !== null) {
            return new FeedRefusal(429, 'TooManyRequests', 'Too many requests with this key or this workspace just now. The tool will try again on its own.', $wait);
        }
        $volume = ($this->volume)($tenantId);
        if ($volume !== null && $volume['used'] >= $volume['limit']) {
            $this->access->release((int) $key['id'], $tenantId);
            $retry = $volume['resets_at'] !== null ? max(1, strtotime($volume['resets_at']) - time()) : 3600;

            return new FeedRefusal(
                429,
                'DailyVolumeReached',
                sprintf('This workspace has read its %s rows for today. The feed answers again after midnight in the workspace\'s time zone.', number_format($volume['limit'])),
                $retry,
            );
        }

        // The key names the workspace. Set once per request; a context already
        // holding another workspace means something upstream disagrees, and
        // the key is not answered.
        $current = TenantContext::getTenantId();
        if ($current === null) {
            TenantContext::setTenantId($tenantId);
        } elseif ($current !== $tenantId) {
            $this->access->release((int) $key['id'], $tenantId);

            return new FeedRefusal(401, 'Unauthorized', 'This feed key belongs to another workspace.', null, true);
        }

        return new FeedCaller($tenantId, $profileId, (int) $key['id'], $can, $key['datasets']);
    }

    /** Counts the answer, frees the key's slot, and audits its first use of the day. */
    public function finish(Request $request, FeedCaller $caller, int $rows): void
    {
        $this->access->release($caller->keyId, $caller->tenantId);
        try {
            $day = ($this->todayFor)($caller->tenantId);
            $first = $this->keys->recordUse(
                $caller->tenantId,
                $caller->keyId,
                $day,
                $rows,
                $this->access->ipHash(ClientIp::fromRequest($request)),
                $request->getHeader('User-Agent'),
            );
            if ($rows > 0) {
                ($this->countRows)($caller->tenantId, $rows);
            }
            if ($first) {
                $this->audit?->record('feed.key.used', [
                    'tenant_id' => $caller->tenantId,
                    'actor_user_id' => $caller->profileId,
                    'target_type' => 'feed_key',
                    'target_id' => $caller->keyId,
                    'metadata' => ['day' => $day, 'agent' => mb_substr((string) $request->getHeader('User-Agent'), 0, 120)],
                ]);
            }
        } catch (\Throwable $e) {
            \Whity\Core\Log\ScrubbedErrorLog::failure('[FeedGate] counting a feed request failed', $e);
        }
    }

    /** Frees the key's slot when no answer was counted. */
    public function release(FeedCaller $caller): void
    {
        $this->access->release($caller->keyId, $caller->tenantId);
    }

    private function isActiveMember(int $tenantId, int $profileId): bool
    {
        $stmt = $this->pdo->prepare(
            "SELECT 1 FROM memberships m JOIN profiles p ON p.id = m.profile_id
              WHERE m.tenant_id = :tenant_id AND m.profile_id = :profile_id AND m.status = 'active' AND p.status <> 'inactive' LIMIT 1"
        );
        $stmt->execute([':tenant_id' => $tenantId, ':profile_id' => $profileId]);

        return $stmt->fetchColumn() !== false;
    }
}
