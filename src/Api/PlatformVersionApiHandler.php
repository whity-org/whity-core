<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Auth\RoleChecker;
use Whity\Core\CoreVersion;
use Whity\Core\Document\Render\RenderServiceClientInterface;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Tenant\TenantContext;
use Whity\Core\BuildIdentity;
use Whity\Core\Update\LatestReleaseCheck;
use Whity\Core\Update\ReleaseCheckResult;
use Whity\Core\Update\UpdatePreflight;
use Whity\Sdk\Sdk;

/**
 * Platform version state over HTTP (WHIT-587).
 *
 * "What version am I running, and is there a newer one?" was answerable only
 * from a shell (`update:check`). On a white-label platform the operator is the
 * CUSTOMER, who may well have no shell on their own deployment — so this is a
 * product surface, not a sysadmin task.
 *
 * OPERATOR-ONLY, gated on `settings:manage` AND the system tenant, mirroring
 * ErrorsApiHandler: version state describes the whole DEPLOYMENT, so on a
 * shared install a tenant admin has no business reading it (and no way to act
 * on it — updating is a host-level operation).
 *
 * READ-ONLY by design. There is deliberately no "apply update" action here: a
 * one-click apply cannot mean the same thing for a source checkout (fetch,
 * check out, migrate, rebuild the frontend) as for an image deployment (whose
 * running container cannot replace its own immutable image), and an apply
 * button in front of an unreliable pre-flight is just a one-click outage. The
 * runbook stays docs/wiki/Core-Update.md.
 *
 * The FRONTEND's build identity is deliberately NOT reported here — the web
 * tier serves it itself (`GET /web-build`), because only the process that
 * loaded a bundle knows which bundle it loaded. See that route for why.
 */
final class PlatformVersionApiHandler
{
    private const PERMISSION = CorePermissions::SETTINGS_MANAGE;

    /**
     * @param (\Closure(): list<array{name: string, version: string, core_constraint: string, dependencies: array<string, string>, currently_loaded: bool}>)|null $pluginRequirements
     *        Each installed plugin's declared requirements, read when the
     *        pre-flight runs (the plugin loader's {@see \Whity\Core\PluginLoader::getDeclaredRequirements()}).
     * @param string|null $deploymentSource Where the running build's commit came from
     *        ({@see BuildIdentity::SOURCE_BUILD} for an image, SOURCE_CHECKOUT for a
     *        source checkout), which decides what "rebuild the frontend" means.
     */
    public function __construct(
        private readonly RoleChecker $roleChecker,
        private readonly LatestReleaseCheck $releaseCheck,
        private readonly ?RenderServiceClientInterface $renderService = null,
        private readonly ?SettingsService $settings = null,
        private readonly ?\Closure $pluginRequirements = null,
        private readonly ?string $deploymentSource = null,
        private readonly ?\Whity\Core\Setup\SetupChecks $setupChecks = null,
    ) {
    }

    /**
     * GET /api/v1/platform/renderer — can this deployment print documents,
     * and if not, exactly what to change (WHIT-1001).
     *
     * Asks the render service afresh rather than reading the cached answer
     * the print paths use: an operator who just fixed the secret wants to see
     * it fixed now, not in a minute. It costs one `/health` and one
     * `/auth-check` call, neither of which spends a render.
     *
     * `printing` is what the document routes act on: the operator's switch
     * (`documents.render_enabled`) AND a ready service. The switch is reported
     * apart so "you switched it off" never reads as "it is broken".
     */
    public function renderer(Request $request): Response
    {
        if (($denied = $this->authorize($request)) !== null) {
            return $denied;
        }
        if ($this->renderService === null || $this->settings === null) {
            return Response::error('The render status is not available in this context', 503);
        }

        $switchedOn = ($this->settings->effective(SettingsService::SYSTEM_TENANT_ID)[SettingsRegistry::DOCUMENTS_RENDER_ENABLED] ?? 'true') === 'true';
        $readiness = $this->renderService->readiness(true);

        return Response::json($readiness->toArray() + [
            'switched_on' => $switchedOn,
            'printing' => $switchedOn && $readiness->isReady(),
        ], 200);
    }

    /**
     * GET /api/v1/platform/checks — what the operator should change on this
     * installation, each with its exact fix (WHIT-1760). Empty when nothing is
     * wrong. The same list as `whity-cli doctor`.
     */
    public function checks(Request $request): Response
    {
        if (($denied = $this->authorize($request)) !== null) {
            return $denied;
        }

        return Response::json([
            'data' => array_map(static fn (\Whity\Core\Setup\SetupCheck $c): array => $c->toArray(), $this->setupChecks?->run() ?? []),
        ], 200);
    }

    /**
     * GET /api/v1/platform/version — what this deployment is running.
     *
     * Local state only: no network call, so it stays answerable on an
     * air-gapped deployment and cheap enough to poll from an admin screen.
     */
    public function version(Request $request): Response
    {
        if (($denied = $this->authorize($request)) !== null) {
            return $denied;
        }

        return Response::json([
            'core_version' => CoreVersion::VERSION,
            // The plugin SDK contract version: what installed plugins declare
            // their sdk-constraint against. A plugin refusing to load after a
            // core update is nearly always this number moving, and until now
            // it appeared in no endpoint at all.
            'sdk_version' => Sdk::VERSION,
            'php_version' => PHP_VERSION,
        ], 200);
    }

    /**
     * GET /api/v1/platform/version/latest — is there a newer release?
     *
     * Reaches out to the release stream, so it is a separate route from the
     * local snapshot above: an admin screen can render instantly and let this
     * one resolve (or fail) on its own.
     *
     * Always 200 on a reachable verdict INCLUDING `check_failed`. The endpoint
     * answered truthfully — "I could not tell" is information, and an HTTP
     * error would collapse it into "up to date" for every naive caller.
     */
    public function latest(Request $request): Response
    {
        if (($denied = $this->authorize($request)) !== null) {
            return $denied;
        }

        return Response::json($this->releaseCheck->run()->toArray(), 200);
    }

    /**
     * GET /api/v1/platform/version/preflight[?target=X.Y.Z] — what updating
     * to a version would do, before anyone applies it.
     *
     * The pre-flight is the half of an "apply" button that matters: applying
     * involves a backup, migrations, a frontend rebuild and possibly a plugin
     * quarantine, and an operator who finds the quarantine after the update
     * may have no shell to fix it with. So this says, in advance:
     *
     *  - which installed plugins the target version would quarantine, and why
     *    (the loader's own core-version and dependency gates, replayed against
     *    the target);
     *  - what kind of deployment this is, which decides what the update steps
     *    are (pull images, or check out and rebuild);
     *  - where the release notes are.
     *
     * Without `target`, the latest published release is the target, which
     * needs the release stream. When that cannot be reached, or there is
     * nothing newer, the answer is still a 200 with `status` saying so: "no
     * pre-flight to run" is information, not an error. A target that is not
     * newer than the running version is `not_an_upgrade`: downgrades are a
     * restore, not an update (docs/wiki/Core-Update.md, Upgrade paths).
     *
     * READ-ONLY, like the rest of this handler. Nothing here applies anything.
     */
    public function preflight(Request $request): Response
    {
        if (($denied = $this->authorize($request)) !== null) {
            return $denied;
        }

        $current = CoreVersion::VERSION;
        $requested = self::queryParam($request, 'target');
        $releaseStatus = null;
        $releaseUrl = null;
        $publishedAt = null;

        if ($requested !== null) {
            if (!UpdatePreflight::isVersion($requested)) {
                return Response::error('target must be a version like 0.3.0', 422, ['field' => 'target']);
            }
            $target = UpdatePreflight::normalise($requested);
            $targetSource = 'requested';
        } else {
            $release = $this->releaseCheck->run();
            $releaseStatus = $release->status;
            if ($release->status !== ReleaseCheckResult::STATUS_UPDATE_AVAILABLE || $release->latestVersion === null) {
                return Response::json([
                    'status' => 'no_target',
                    'current_version' => $current,
                    'release_status' => $release->status,
                ], 200);
            }
            $target = $release->latestVersion;
            $targetSource = 'latest';
            $releaseUrl = $release->releaseUrl;
            $publishedAt = $release->publishedAt;
        }

        if (!UpdatePreflight::isUpgrade($current, $target)) {
            return Response::json([
                'status' => 'not_an_upgrade',
                'current_version' => $current,
                'target_version' => $target,
            ], 200);
        }

        $requirements = $this->pluginRequirements !== null ? ($this->pluginRequirements)() : [];
        $plugins = UpdatePreflight::forecastPlugins($requirements, $target);

        return Response::json([
            'status' => 'ready',
            'current_version' => $current,
            'target_version' => $target,
            'target_source' => $targetSource,
            'release_status' => $releaseStatus,
            'release_url' => $releaseUrl,
            'published_at' => $publishedAt,
            'deployment' => match ($this->deploymentSource) {
                BuildIdentity::SOURCE_BUILD => 'image',
                BuildIdentity::SOURCE_CHECKOUT => 'source',
                default => 'unknown',
            },
            'plugins' => $plugins,
            'quarantine_count' => UpdatePreflight::newlyQuarantined($plugins),
            // The target's plugin SDK version is not known until it is
            // installed, so the SDK gate is NOT part of this forecast. Said
            // outright so a clean plugin list is not read as "safe on every axis".
            'sdk_checked' => UpdatePreflight::SDK_CHECKED,
            'runbook' => 'docs/wiki/Core-Update.md',
        ], 200);
    }

    /** A query-string value, from the request path or $_GET; null when absent or empty. */
    private static function queryParam(Request $request, string $name): ?string
    {
        $query = parse_url($request->getPath(), PHP_URL_QUERY);
        if (is_string($query) && $query !== '') {
            parse_str($query, $parsed);
            if (isset($parsed[$name]) && is_string($parsed[$name]) && trim($parsed[$name]) !== '') {
                return trim($parsed[$name]);
            }
        }

        $fromGet = $_GET[$name] ?? null;

        return is_string($fromGet) && trim($fromGet) !== '' ? trim($fromGet) : null;
    }

    /**
     * Operator-only: `settings:manage` AND the system tenant.
     *
     * The route registration already demands the permission; re-checking here
     * keeps the handler honest when it is called directly (tests, CLI wiring)
     * and is where the system-tenant half — which the router cannot express —
     * is enforced.
     */
    private function authorize(Request $request): ?Response
    {
        $tenantId = TenantContext::getTenantId();
        if ($tenantId === null) {
            return Response::error('Tenant context is required', 403);
        }

        $actor = $request->user;
        $userId = is_object($actor) && isset($actor->profile_id) && is_int($actor->profile_id)
            ? $actor->profile_id
            : null;

        if ($userId === null
            || !$this->roleChecker->hasPermissionForProfile($userId, self::PERMISSION, $tenantId)
        ) {
            return Response::error('Insufficient permissions', 403, ['required' => self::PERMISSION]);
        }

        if ($tenantId !== SettingsService::SYSTEM_TENANT_ID) {
            return Response::error('Platform version state is readable by the system tenant only', 403);
        }

        return null;
    }
}
