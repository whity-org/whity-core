<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Identity\WhityIdConnectException;
use Whity\Core\Identity\WhityIdConnector;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Tenant\TenantContext;

/**
 * Connect to Whity ID, in the operator's Sign-in settings (WHIT-1623).
 *
 * Routes (public/index.php), all gated on `auth_providers:manage` and, here, on the system
 * tenant: the provider it makes is global trust, which only the operator may configure.
 *   GET    /api/whity-id/connection        status()
 *   POST   /api/whity-id/connect           connect()   → {url} to send the browser to
 *   POST   /api/whity-id/connect/complete  complete()  {code, state} from the return page
 *   POST   /api/whity-id/check             check()
 *   DELETE /api/whity-id/connection        disconnect()
 */
final class WhityIdConnectionApiHandler
{
    public function __construct(
        private readonly WhityIdConnector $connector,
        private readonly ?AuditLoggerInterface $audit = null,
    ) {}

    /** @param array<string, string> $params */
    public function status(Request $request, array $params = []): Response
    {
        $refusal = self::refusal();
        if ($refusal !== null) {
            return $refusal;
        }

        return Response::json(['data' => $this->connector->status()]);
    }

    /** @param array<string, string> $params */
    public function connect(Request $request, array $params = []): Response
    {
        $refusal = self::refusal();
        if ($refusal !== null) {
            return $refusal;
        }
        try {
            $url = $this->connector->start(self::actor($request));
        } catch (WhityIdConnectException $e) {
            return Response::error($e->clientMessage(), $e->status, ['code' => $e->why]);
        }

        return Response::json(['data' => ['url' => $url]]);
    }

    /** @param array<string, string> $params */
    public function complete(Request $request, array $params = []): Response
    {
        $refusal = self::refusal();
        if ($refusal !== null) {
            return $refusal;
        }
        $body = json_decode($request->getBody(), true);
        $code = is_array($body) && is_string($body['code'] ?? null) ? $body['code'] : '';
        $state = is_array($body) && is_string($body['state'] ?? null) ? $body['state'] : '';
        if ($code === '' || $state === '' || strlen($code) > 2048 || strlen($state) > 512) {
            return Response::error('code and state are required.', 422);
        }

        try {
            $status = $this->connector->complete($code, $state, self::actor($request));
        } catch (WhityIdConnectException $e) {
            return Response::error($e->clientMessage(), $e->status, ['code' => $e->why]);
        }

        $this->record('auth.whity_id.connected', $status);

        return Response::json(['data' => $status]);
    }

    /** @param array<string, string> $params */
    public function check(Request $request, array $params = []): Response
    {
        $refusal = self::refusal();
        if ($refusal !== null) {
            return $refusal;
        }
        try {
            $status = $this->connector->check();
        } catch (WhityIdConnectException $e) {
            return Response::error($e->clientMessage(), $e->status, ['code' => $e->why]);
        }
        $this->record('auth.whity_id.checked', $status);

        return Response::json(['data' => $status]);
    }

    /** @param array<string, string> $params */
    public function disconnect(Request $request, array $params = []): Response
    {
        $refusal = self::refusal();
        if ($refusal !== null) {
            return $refusal;
        }
        $before = $this->connector->status();
        $switchedOff = $this->connector->disconnect();
        $this->record('auth.whity_id.disconnected', $before + ['switched_off' => $switchedOff]);

        return Response::json(['data' => $this->connector->status() + ['switched_off' => $switchedOff]]);
    }

    private static function refusal(): ?Response
    {
        if (TenantContext::getTenantId() === SettingsService::SYSTEM_TENANT_ID) {
            return null;
        }

        return Response::error('Whity ID is connected by the platform operator.', 403, ['code' => 'operator_only']);
    }

    private static function actor(Request $request): ?int
    {
        $user = $request->user;

        return is_object($user) && isset($user->profile_id) && is_int($user->profile_id) ? $user->profile_id : null;
    }

    /** @param array<string, mixed> $status */
    private function record(string $event, array $status): void
    {
        $this->audit?->record($event, [
            'target_type' => 'identity_provider',
            'target_id' => isset($status['provider_id']) ? (int) $status['provider_id'] : null,
            'metadata' => [
                'issuer' => $status['issuer'] ?? null,
                'instance_id' => $status['instance_id'] ?? null,
                'status' => $status['status'] ?? null,
                'switched_off' => $status['switched_off'] ?? null,
            ],
        ]);
    }
}
