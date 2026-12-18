<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Auth\RoleChecker;
use Whity\Core\Ai\AiKeys;
use Whity\Core\Ai\AiUsageLedger;
use Whity\Core\Ai\HostModels;
use Whity\Core\Ai\LocalRunnerProvider;
use Whity\Core\Ai\Provider;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;
use Whity\Sdk\Ai\ModelRefused;
use Whity\Sdk\Ai\Models;

/**
 * Settings › AI models (WHIT-1631): the API keys for Anthropic and Google, for
 * the operator and for one workspace.
 *
 * KEYS ARE WRITE-ONLY, like the SMTP password and the error-tracking DSN: a
 * read says whether there is a key, its last four characters and where it
 * comes from, never the key. A key is sent once, in the body of a PUT, stored
 * encrypted ({@see AiKeys}) and never returned, logged or put in an error.
 *
 * - `/api/settings/ai…` is the OPERATOR's: `settings:manage` in the system
 *   workspace, as Email and Error tracking are. It also says whether the
 *   server has a local runner and whether workspaces may use the operator's
 *   keys.
 * - `/api/workspace/ai…` is the calling WORKSPACE's own: `settings:manage`
 *   there. It also shows the workspace's usage for the last 30 days and lets
 *   it choose which provider answers first.
 *
 * "Test connection" (`…/test`) checks a key typed in the screen before it is
 * saved, or the stored one, with a token count: it costs nothing and sends
 * nothing of the workspace's.
 */
final class AiSettingsApiHandler
{
    private const NAMES = [Models::ANTHROPIC => 'Anthropic (Claude)', Models::GOOGLE => 'Google (Gemini)'];

    /** @param array<string, Provider> $providers by id */
    public function __construct(
        private readonly AiKeys $keys,
        private readonly array $providers,
        private readonly AiUsageLedger $ledger,
        private readonly TenantSettingsRepository $tenantSettings,
        private readonly RoleChecker $roleChecker,
    ) {
    }

    /** GET /api/settings/ai */
    public function instanceStatus(Request $request): Response
    {
        if (($denied = $this->authorize($request, true)) !== null) {
            return $denied;
        }
        $local = $this->providers[Models::LOCAL] ?? null;

        return Response::json(['data' => [
            'providers' => array_map(fn (string $id): array => $this->describe($id, $this->keys->status(null, $id)), AiKeys::PROVIDERS),
            'local_runner' => $local instanceof LocalRunnerProvider && $local->configured(),
            'share_with_workspaces' => $this->keys->sharesInstanceKeys(),
        ]], 200);
    }

    /**
     * PUT /api/settings/ai/keys/{provider} — body {"key": "..."}.
     *
     * @param array<string, mixed> $params
     */
    public function setInstanceKey(Request $request, array $params = []): Response
    {
        return $this->setKey($request, $params, true);
    }

    /**
     * DELETE /api/settings/ai/keys/{provider}
     *
     * @param array<string, mixed> $params
     */
    public function removeInstanceKey(Request $request, array $params = []): Response
    {
        return $this->removeKey($request, $params, true);
    }

    /**
     * POST /api/settings/ai/keys/{provider}/test — body {"key": "..."} to test one before saving it.
     *
     * @param array<string, mixed> $params
     */
    public function testInstanceKey(Request $request, array $params = []): Response
    {
        return $this->testKey($request, $params, true);
    }

    /** PUT /api/settings/ai/sharing — body {"share": true}. */
    public function setSharing(Request $request): Response
    {
        if (($denied = $this->authorize($request, true)) !== null) {
            return $denied;
        }
        $share = JsonBody::parsed($request)['share'] ?? null;
        if (!is_bool($share)) {
            return Response::error('Validation failed', 422, ['share' => 'share is true or false.']);
        }
        $this->keys->setSharing($share);

        return Response::json(['data' => ['share_with_workspaces' => $share]], 200);
    }

    /** GET /api/workspace/ai */
    public function workspaceStatus(Request $request): Response
    {
        if (($denied = $this->authorize($request, false)) !== null) {
            return $denied;
        }
        $tenantId = (int) TenantContext::getTenantId();
        $providers = [];
        foreach (AiKeys::PROVIDERS as $id) {
            $row = $this->describe($id, $this->keys->status($tenantId, $id));
            $row['in_use'] = $this->keys->resolve($tenantId, $id)['source'] ?? null;
            $providers[] = $row;
        }
        $chosen = $this->tenantSettings->valuesFor($tenantId, [HostModels::DEFAULT_PROVIDER_SETTING])[HostModels::DEFAULT_PROVIDER_SETTING] ?? null;

        return Response::json(['data' => [
            'providers' => $providers,
            'default_provider' => is_string($chosen) && in_array($chosen, Models::PROVIDERS, true) ? $chosen : null,
            'usage' => $this->ledger->totals($tenantId, gmdate('Y-m-d H:i:s', time() - 30 * 86400)),
        ]], 200);
    }

    /**
     * PUT /api/workspace/ai/keys/{provider}
     *
     * @param array<string, mixed> $params
     */
    public function setWorkspaceKey(Request $request, array $params = []): Response
    {
        return $this->setKey($request, $params, false);
    }

    /**
     * DELETE /api/workspace/ai/keys/{provider}
     *
     * @param array<string, mixed> $params
     */
    public function removeWorkspaceKey(Request $request, array $params = []): Response
    {
        return $this->removeKey($request, $params, false);
    }

    /**
     * POST /api/workspace/ai/keys/{provider}/test
     *
     * @param array<string, mixed> $params
     */
    public function testWorkspaceKey(Request $request, array $params = []): Response
    {
        return $this->testKey($request, $params, false);
    }

    /** PUT /api/workspace/ai/default-provider — body {"provider": "google"} or null for the usual order. */
    public function setDefaultProvider(Request $request): Response
    {
        if (($denied = $this->authorize($request, false)) !== null) {
            return $denied;
        }
        $body = JsonBody::parsed($request);
        $provider = $body['provider'] ?? null;
        if ($provider !== null && !in_array($provider, Models::PROVIDERS, true)) {
            return Response::error('Validation failed', 422, ['provider' => 'provider is anthropic, google, local or null.']);
        }
        $tenantId = (int) TenantContext::getTenantId();
        if ($provider === null) {
            $this->tenantSettings->delete($tenantId, HostModels::DEFAULT_PROVIDER_SETTING);
        } else {
            $this->tenantSettings->set($tenantId, HostModels::DEFAULT_PROVIDER_SETTING, $provider);
        }

        return Response::json(['data' => ['default_provider' => $provider]], 200);
    }

    /** @param array<string, mixed> $params */
    private function setKey(Request $request, array $params, bool $instance): Response
    {
        if (($denied = $this->authorize($request, $instance)) !== null) {
            return $denied;
        }
        $provider = $this->provider($params);
        if ($provider === null) {
            return Response::error('Unknown provider', 404);
        }
        $key = JsonBody::parsed($request)['key'] ?? null;
        $key = is_string($key) ? trim($key) : '';
        $invalid = AiKeys::invalid($provider, $key);
        if ($invalid !== null) {
            return Response::error('Validation failed', 422, ['key' => $invalid]);
        }
        $tenantId = $instance ? null : (int) TenantContext::getTenantId();
        try {
            $this->keys->set($tenantId, $provider, $key);
        } catch (\Throwable $e) {
            // Never the key, never the body: only that it failed.
            \Whity\Core\Log\ScrubbedErrorLog::write('[AiSettingsApiHandler] could not store a key: ' . $e::class);

            return Response::error('The key could not be stored', 500);
        }

        return Response::json(['data' => $this->describe($provider, $this->keys->status($tenantId, $provider))], 200);
    }

    /** @param array<string, mixed> $params */
    private function removeKey(Request $request, array $params, bool $instance): Response
    {
        if (($denied = $this->authorize($request, $instance)) !== null) {
            return $denied;
        }
        $provider = $this->provider($params);
        if ($provider === null) {
            return Response::error('Unknown provider', 404);
        }
        $tenantId = $instance ? null : (int) TenantContext::getTenantId();
        $this->keys->remove($tenantId, $provider);

        return Response::json(['data' => $this->describe($provider, $this->keys->status($tenantId, $provider))], 200);
    }

    /** @param array<string, mixed> $params */
    private function testKey(Request $request, array $params, bool $instance): Response
    {
        if (($denied = $this->authorize($request, $instance)) !== null) {
            return $denied;
        }
        $provider = $this->provider($params);
        $adapter = $provider === null ? null : ($this->providers[$provider] ?? null);
        if ($provider === null || $adapter === null) {
            return Response::error('Unknown provider', 404);
        }
        $typed = JsonBody::parsed($request)['key'] ?? null;
        if (is_string($typed) && trim($typed) !== '') {
            $invalid = AiKeys::invalid($provider, trim($typed));
            if ($invalid !== null) {
                return Response::error('Validation failed', 422, ['key' => $invalid]);
            }
            $key = trim($typed);
        } else {
            $key = $this->keys->forTest($instance ? null : (int) TenantContext::getTenantId(), $provider);
            if ($key === null) {
                return Response::json(['data' => ['ok' => false, 'reason' => ModelRefused::NO_KEY, 'message' => 'There is no key to test yet.']], 200);
            }
        }
        try {
            $adapter->test($key);
        } catch (ModelRefused $e) {
            return Response::json(['data' => ['ok' => false, 'reason' => $e->reason, 'message' => $e->getMessage()]], 200);
        }

        return Response::json(['data' => ['ok' => true, 'reason' => null, 'message' => 'Connected. The key works.']], 200);
    }

    /**
     * @param array{has_key: bool, last4: string|null, source: string|null} $status
     * @return array<string, mixed>
     */
    private function describe(string $id, array $status): array
    {
        $adapter = $this->providers[$id] ?? null;

        return [
            'id' => $id,
            'name' => self::NAMES[$id] ?? $id,
            'has_key' => $status['has_key'],
            'last4' => $status['last4'],
            'source' => $status['source'],
            'models' => $adapter?->models(),
        ];
    }

    /** @param array<string, mixed> $params */
    private function provider(array $params): ?string
    {
        $id = $params['provider'] ?? null;

        return is_string($id) && in_array($id, AiKeys::PROVIDERS, true) ? $id : null;
    }

    private function authorize(Request $request, bool $instance): ?Response
    {
        $tenantId = TenantContext::getTenantId();
        if ($tenantId === null) {
            return Response::error('Tenant context is required', 403);
        }
        $actor = $request->user;
        $userId = is_object($actor) && isset($actor->profile_id) && is_int($actor->profile_id) ? $actor->profile_id : null;
        if ($userId === null || !$this->roleChecker->hasPermissionForProfile($userId, CorePermissions::SETTINGS_MANAGE, $tenantId)) {
            return Response::error('Insufficient permissions', 403, ['required' => CorePermissions::SETTINGS_MANAGE]);
        }
        if ($instance && $tenantId !== SettingsService::SYSTEM_TENANT_ID) {
            return Response::error('The operator\'s AI keys are managed by the system workspace only', 403);
        }

        return null;
    }
}
