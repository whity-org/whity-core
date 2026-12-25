<?php

declare(strict_types=1);

namespace Whity\Api;

use Closure;
use PDO;
use Psr\Log\LoggerInterface;
use Whity\Auth\AuthHandler;
use Whity\Auth\TokenValidator;
use Whity\Core\Notification\Push\Native\NativePush;
use Whity\Core\RateLimit\RateLimited;
use Whity\Core\RateLimit\RateLimits;
use Whity\Core\Realtime\RealtimeHub;
use Whity\Core\Remote\RemoteCaller;
use Whity\Core\Remote\RemoteRelay;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Store\SharedStoreInterface;
use Whity\Http\JsonBody;

/**
 * Phones reach the Whity desktop app through the workspace's core
 * (whity-desktop ADR 0006, WHIT-1672): `/api/v1/remote/...`.
 *
 * Two kinds of caller, told apart by the token: a desktop signs in with its
 * device token (the access token from POST /api/v1/devices/token, which names
 * its device), a phone with a person's own sign-in, tied to that session so
 * signing out ends its pairings. Desktop routes refuse a phone and phone
 * routes refuse a desktop, with 403.
 *
 * Self-scoped like the push-device routes: no permission, every row bound to
 * the caller's workspace, device and session. Frames are opaque ciphertext;
 * core keeps them five minutes and never logs them.
 */
final class RemoteApiHandler
{
    /** The longest a GET /remote/frames waits for a frame. */
    public const MAX_WAIT_SECONDS = 25;

    /** A computer that shows a pairing code asks with no more than this. */
    private const SHORT_WAIT_SECONDS = 2;

    /** When a computer that found no place to wait asks again. */
    public const ASK_AGAIN_SECONDS = 20;

    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    /** @var Closure(int): void */
    private readonly Closure $sleep;

    /**
     * @param (Closure(int): void)|null                              $sleep waits that many seconds between long-poll checks; tests pass a no-op
     * @param (Closure(RemoteCaller): ((Closure(): void)|null))|null $place a place to wait, given back by calling it, or null when all are taken ({@see \Whity\Core\Remote\WaitingPlaces})
     */
    public function __construct(
        private readonly TokenValidator $tokenValidator,
        private readonly RemoteRelay $relay,
        private readonly PDO $db,
        private readonly ?NativePush $push = null,
        private readonly ?RealtimeHub $hub = null,
        private readonly string $hubUrl = '/.well-known/mercure',
        ?Closure $sleep = null,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?Closure $place = null,
        private readonly ?SharedStoreInterface $store = null,
    ) {
        $this->sleep = $sleep ?? static function (int $seconds): void {
            sleep($seconds);
        };
    }

    // ── Desktop ──────────────────────────────────────────────────────────

    /**
     * POST /remote/desktop/codes — store the hash of the code in the pairing QR.
     *
     * @param array<string, string> $params
     */
    public function storeCode(Request $request, array $params = []): Response
    {
        return $this->as($request, RemoteCaller::DESKTOP, function (RemoteCaller $desktop) use ($request): Response {
            $hash = JsonBody::parsed($request)['code_hash'] ?? null;
            if (!is_string($hash) || preg_match('/^[0-9a-f]{64}$/D', $hash) !== 1) {
                return Response::error('code_hash must be the lowercase hex SHA-256 of the code.', 422);
            }
            $expires = $this->relay->storeCode($desktop, $hash);

            return Response::json(['data' => ['expires_at' => RemoteRelay::iso($expires)]], 201);
        });
    }

    /**
     * GET /remote/desktop/pairings — this desktop's pending and active pairings.
     *
     * @param array<string, string> $params
     */
    public function desktopPairings(Request $request, array $params = []): Response
    {
        return $this->as($request, RemoteCaller::DESKTOP, fn (RemoteCaller $desktop): Response => $this->listOf($desktop));
    }

    /**
     * POST /remote/desktop/pairings/{id}/confirm — the person confirms the phone at the desktop.
     *
     * @param array<string, string> $params
     */
    public function confirm(Request $request, array $params = []): Response
    {
        return $this->as($request, RemoteCaller::DESKTOP, function (RemoteCaller $desktop) use ($params): Response {
            $id = self::id($params);
            $pairing = $id !== null ? $this->relay->confirm($desktop, $id) : null;
            if ($pairing === null) {
                return Response::error('Not found', 404);
            }

            return Response::json(['data' => RemoteRelay::present($pairing)]);
        });
    }

    /**
     * DELETE /remote/desktop/pairings/{id} — 204 whether or not it was still there.
     *
     * @param array<string, string> $params
     */
    public function desktopRemove(Request $request, array $params = []): Response
    {
        return $this->as($request, RemoteCaller::DESKTOP, fn (RemoteCaller $desktop): Response => $this->removeOne($desktop, $params));
    }

    /**
     * POST /remote/desktop/push — wake the phones of this desktop's active
     * pairings. The push says only "<desktop name> needs you"; the phone reads
     * the rest over its encrypted session.
     *
     * @param array<string, string> $params
     */
    public function wake(Request $request, array $params = []): Response
    {
        return $this->as($request, RemoteCaller::DESKTOP, function (RemoteCaller $desktop): Response {
            $device = $this->relay->device($desktop->tenantId, $desktop->profileId, $desktop->deviceId);
            $name = $device['name'] ?? '';
            $ar = $this->language($desktop->profileId, $desktop->tenantId) === 'ar';
            $sent = 0;
            foreach ($this->relay->claimWakes($desktop) as $pairing) {
                if ($this->push === null) {
                    continue;
                }
                $result = $this->push->toSession($desktop->profileId, (int) $pairing['session_id'], [
                    'title' => $name,
                    'body' => $ar ? 'بحاجة إليك' : 'Needs you',
                    'url' => '',
                    'tag' => 'remote.wake',
                    'tenant_id' => $desktop->tenantId,
                    'urgent' => true,
                    'type' => 'remote.wake',
                    'pairing' => (string) $pairing['id'],
                ]);
                $sent += $result['sent'];
            }

            return Response::json(['data' => ['sent' => $sent]], 202);
        });
    }

    // ── Phone ────────────────────────────────────────────────────────────

    /**
     * POST /remote/phone/pairings — pair with a desktop by the code from its QR.
     *
     * @param array<string, string> $params
     */
    public function pair(Request $request, array $params = []): Response
    {
        return $this->as($request, RemoteCaller::PHONE, function (RemoteCaller $phone) use ($request): Response {
            $body = JsonBody::parsed($request);
            $deviceId = $body['device_id'] ?? null;
            $code = $body['code'] ?? null;
            $name = is_string($body['name'] ?? null) ? trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', $body['name'])) : '';
            $key = $body['public_key'] ?? null;
            if (!is_int($deviceId) || $deviceId <= 0) {
                return Response::error('device_id must be the computer\'s id from the code.', 422);
            }
            if (!is_string($code) || $code === '' || strlen($code) > 256) {
                return Response::error('That code doesn\'t work. Make a new one on the computer.', 422);
            }
            if ($name === '' || mb_strlen($name) > 80) {
                return Response::error('Give this phone a name of 1 to 80 characters.', 422);
            }
            $decodedKey = is_string($key) && strlen($key) <= 8192 ? base64_decode($key, true) : false;
            if ($decodedKey === false || $decodedKey === '' || strlen($decodedKey) > RemoteRelay::PUBLIC_KEY_MAX_BYTES) {
                return Response::error('public_key must be base64 of at most 4096 bytes.', 422);
            }

            $result = $this->relay->pair($phone, $deviceId, $code, $name, base64_encode($decodedKey));
            $refused = $result['refused'] ?? null;
            if ($refused === 'person') {
                return Response::error('Only the person signed in on that computer can pair with it.', 403, ['code' => 'other_person']);
            }
            if ($refused === 'full') {
                return Response::error('That computer has ' . RemoteRelay::MAX_PAIRINGS_PER_DEVICE . ' phones and computers paired. Remove one there first.', 409, ['code' => 'too_many_pairings']);
            }
            if (!isset($result['pairing'])) {
                return Response::error('That code doesn\'t work. Make a new one on the computer.', 422, ['code' => 'invalid_code']);
            }

            return Response::json(['data' => RemoteRelay::present($result['pairing'])], 201);
        });
    }

    /**
     * GET /remote/phone/pairings — the pairings made from this sign-in.
     *
     * @param array<string, string> $params
     */
    public function phonePairings(Request $request, array $params = []): Response
    {
        return $this->as($request, RemoteCaller::PHONE, fn (RemoteCaller $phone): Response => $this->listOf($phone));
    }

    /**
     * DELETE /remote/phone/pairings/{id} — 204 whether or not it was still there.
     *
     * @param array<string, string> $params
     */
    public function phoneRemove(Request $request, array $params = []): Response
    {
        return $this->as($request, RemoteCaller::PHONE, fn (RemoteCaller $phone): Response => $this->removeOne($phone, $params));
    }

    // ── Relay ────────────────────────────────────────────────────────────

    /**
     * POST /remote/frames — store a frame for the other party of an active pairing.
     *
     * @param array<string, string> $params
     */
    public function postFrame(Request $request, array $params = []): Response
    {
        return $this->as($request, null, function (RemoteCaller $caller) use ($request): Response {
            $body = JsonBody::parsed($request);
            $pairingId = $body['pairing'] ?? null;
            $frame = $body['frame'] ?? null;
            if (!is_string($pairingId) || preg_match(self::UUID, $pairingId) !== 1) {
                return Response::error('pairing must be a pairing id.', 422);
            }
            if (!is_string($frame) || $frame === '') {
                return Response::error('frame must be base64.', 422);
            }
            if (strlen($frame) > intdiv(RemoteRelay::FRAME_MAX_BYTES + 2, 3) * 4 + 4) {
                return Response::error('A frame is at most 256 KiB.', 413);
            }
            $bytes = base64_decode($frame, true);
            if ($bytes === false || $bytes === '') {
                return Response::error('frame must be base64.', 422);
            }
            if (strlen($bytes) > RemoteRelay::FRAME_MAX_BYTES) {
                return Response::error('A frame is at most 256 KiB.', 413);
            }

            $result = $this->relay->post($caller, $pairingId, base64_encode($bytes));
            $refused = $result['refused'] ?? null;
            if ($refused === 'pending') {
                return Response::error('Confirm this pairing at the computer first.', 409, ['code' => 'pairing_pending']);
            }
            if ($refused === 'busy') {
                return RateLimited::response($result['retry_after'] ?? 60);
            }
            if (!isset($result['seq'], $result['pairing'])) {
                return Response::error('Not found', 404);
            }
            $seq = $result['seq'];
            $pairing = $result['pairing'];
            if ($this->hub !== null) {
                $topic = $caller->isDesktop()
                    ? RealtimeHub::remoteSessionTopic($caller->tenantId, (int) $pairing['session_id'])
                    : RealtimeHub::remoteDeviceTopic($caller->tenantId, (int) $pairing['device_id']);
                $this->hub->toRemote($topic, ['remote' => 'frames', 'seq' => $seq]);
            }
            // Only that a pair exchanged a frame, never what it said.
            $this->logger?->debug('[remote] frame relayed', ['tenant_id' => $caller->tenantId, 'pairing' => $pairing['id'], 'to' => $caller->otherSide()]);

            return Response::json(['data' => ['seq' => $seq]], 202);
        });
    }

    /**
     * GET /remote/frames?after=&wait= — frames addressed to the caller, long-polled.
     *
     * Whoever waits holds a worker, so only a few do at once (WHIT-2079). A
     * computer that finds no place is told when to ask again.
     *
     * A phone, and a computer that shows a pairing code, are answered at once
     * instead. Their apps ask again without a pause after an empty answer, and
     * pause after a refusal, but a phone takes three refusals in a row for
     * "offline". So they get an empty answer and a refusal in turn.
     *
     * @param array<string, string> $params
     */
    public function frames(Request $request, array $params = []): Response
    {
        return $this->as($request, null, function (RemoteCaller $caller) use ($request): Response {
            $query = self::query($request);
            $after = $query['after'] ?? '0';
            $wait = $query['wait'] ?? '0';
            if (preg_match('/^\d{1,18}$/D', $after) !== 1 || preg_match('/^\d{1,3}$/D', $wait) !== 1) {
                return Response::error('after and wait must be whole numbers.', 422);
            }
            $after = (int) $after;
            $wait = min(self::MAX_WAIT_SECONDS, (int) $wait);

            $frames = $this->relay->frames($caller, $after);
            if ($frames === [] && $wait > 0) {
                $giveBack = $this->place === null ? static function (): void {
                } : ($this->place)($caller);
                if ($giveBack === null) {
                    if ($caller->isDesktop() && $wait > self::SHORT_WAIT_SECONDS) {
                        return RateLimited::response(self::ASK_AGAIN_SECONDS);
                    }
                    $who = $caller->isDesktop() ? 'computer:' . $caller->deviceId : 'phone:' . $caller->sessionId;
                    $pause = $this->store === null ? null : RateLimits::remoteWithoutAPlace()->take($this->store, 'remote_no_place:' . $who);
                    if ($pause !== null) {
                        return $pause;
                    }
                }
                try {
                    for ($left = $giveBack === null ? 0 : $wait; $frames === [] && $left > 0; $left--) {
                        ($this->sleep)(1);
                        if (connection_aborted() === 1) {
                            break;
                        }
                        $frames = $this->relay->frames($caller, $after);
                    }
                } finally {
                    if ($giveBack !== null) {
                        $giveBack();
                    }
                }
            }
            $next = $frames === [] ? $after : $frames[count($frames) - 1]['seq'];

            return Response::json(['data' => $frames, 'next' => $next])->withHeaders(['Cache-Control' => 'no-store']);
        });
    }

    /**
     * GET /remote/subscribe — the caller's private topic on the hub, or 404 without one.
     *
     * @param array<string, string> $params
     */
    public function subscribe(Request $request, array $params = []): Response
    {
        return $this->as($request, null, function (RemoteCaller $caller): Response {
            if ($this->hub === null || !$this->hub->available()) {
                return Response::error('This workspace has no live hub. Use GET /api/v1/remote/frames.', 404);
            }
            $topic = $caller->isDesktop()
                ? RealtimeHub::remoteDeviceTopic($caller->tenantId, $caller->deviceId)
                : RealtimeHub::remoteSessionTopic($caller->tenantId, $caller->sessionId);
            $sub = $this->hub->remoteSubscription($topic);

            return Response::json(['data' => [
                'hub' => $this->hubUrl,
                'topic' => $sub['topic'],
                'token' => $sub['token'],
                'expires_in' => $sub['expires_in'],
            ]])->withHeaders(['Cache-Control' => 'no-store']);
        });
    }

    // ── Inside ───────────────────────────────────────────────────────────

    private function listOf(RemoteCaller $caller): Response
    {
        return Response::json(['data' => array_map(
            static fn (array $p): array => RemoteRelay::present($p),
            $this->relay->pairingsFor($caller),
        )]);
    }

    /** @param array<string, mixed> $params */
    private function removeOne(RemoteCaller $caller, array $params): Response
    {
        $id = self::id($params);
        if ($id !== null) {
            $this->relay->remove($caller, $id);
        }

        return new Response(204, '', ['Content-Type' => 'application/json']);
    }

    /**
     * Resolve the caller, check the kind the route is for, and run it.
     *
     * @param RemoteCaller::DESKTOP|RemoteCaller::PHONE|null $kind null for either
     * @param Closure(RemoteCaller): Response $then
     */
    private function as(Request $request, ?string $kind, Closure $then): Response
    {
        $caller = $this->caller($request);
        if ($caller instanceof Response) {
            return $caller;
        }
        if ($kind === RemoteCaller::DESKTOP && !$caller->isDesktop()) {
            return Response::error('Only the desktop app calls this, with its device token.', 403, ['code' => 'desktop_only']);
        }
        if ($kind === RemoteCaller::PHONE && $caller->isDesktop()) {
            return Response::error('Only a phone signed in as a person calls this.', 403, ['code' => 'phone_only']);
        }

        return $then($caller);
    }

    private function caller(Request $request): RemoteCaller|Response
    {
        $claims = $this->tokenValidator->validateAccessToken();
        if ($claims === null) {
            $header = $request->getHeader('Authorization') ?? '';
            if (stripos($header, 'Bearer ') === 0 && trim(substr($header, 7)) !== '') {
                $claims = $this->tokenValidator->validateAccessTokenFromBearer(trim(substr($header, 7)));
            }
        }
        $profileId = is_array($claims) ? ($claims['profile_id'] ?? null) : null;
        $tenantId = is_array($claims) ? ($claims['active_tenant_id'] ?? null) : null;
        if (!is_int($profileId) || $profileId <= 0 || !is_int($tenantId) || $tenantId < 0) {
            return Response::error('Unauthenticated', 401);
        }

        $deviceId = $claims[AuthHandler::DEVICE_CLAIM] ?? null;
        if (is_int($deviceId)) {
            $device = $this->relay->device($tenantId, $profileId, $deviceId);
            if ($device === null) {
                return Response::error('This computer is not enrolled in this workspace.', 403, ['code' => 'unknown_device']);
            }
            if (!$device['live']) {
                return Response::error('This computer is locked out of the workspace.', 423, ['code' => 'device_locked']);
            }
            $caller = RemoteCaller::desktop($tenantId, $profileId, $deviceId);
        } else {
            $jti = $claims['jti'] ?? null;
            $sessionId = is_string($jti) ? $this->relay->session($profileId, $jti) : null;
            if ($sessionId === null) {
                return Response::error('Sign in again on this phone.', 403, ['code' => 'no_session']);
            }
            $caller = RemoteCaller::phone($tenantId, $profileId, $sessionId);
        }

        if (!$this->relay->isActiveMember($tenantId, $profileId)) {
            return Response::error('You are not an active member of this workspace.', 403, ['code' => 'not_member']);
        }

        return $caller;
    }

    /** @param array<string, mixed> $params */
    private static function id(array $params): ?string
    {
        $id = $params['id'] ?? null;

        return is_string($id) && preg_match(self::UUID, $id) === 1 ? $id : null;
    }

    /** The person's language, else the workspace's (as the push path decides it). */
    private function language(int $profileId, int $tenantId): string
    {
        try {
            // Profiles is a sanctioned GLOBAL identity table (ADR 0005 §1)
            $stmt = $this->db->prepare('SELECT language_code FROM profiles WHERE id = :id');
            $stmt->execute([':id' => $profileId]);
            $code = $stmt->fetchColumn();
            if (is_string($code) && $code !== '') {
                return str_starts_with(strtolower($code), 'ar') ? 'ar' : 'en';
            }
            $stmt = $this->db->prepare('SELECT value FROM tenant_settings WHERE tenant_id = :tenant_id AND setting_key = :key');
            $stmt->execute([':tenant_id' => $tenantId, ':key' => \Whity\Core\Settings\SettingsRegistry::LOCALE]);
            $locale = $stmt->fetchColumn();

            return is_string($locale) && str_starts_with(strtolower($locale), 'ar') ? 'ar' : 'en';
        } catch (\Throwable) {
            return 'en';
        }
    }

    /** @return array<string, string> */
    private static function query(Request $request): array
    {
        $query = [];
        foreach ($_GET as $k => $v) {
            if (is_string($k) && is_string($v)) {
                $query[$k] = $v;
            }
        }
        $qs = parse_url($request->getPath(), PHP_URL_QUERY);
        if (is_string($qs) && $qs !== '') {
            parse_str($qs, $parsed);
            foreach ($parsed as $k => $v) {
                if (is_string($k) && is_string($v)) {
                    $query[$k] = $v;
                }
            }
        }

        return $query;
    }
}
