<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Audit\AuditLogger;
use Whity\Core\Exception\PluginAlreadyInstalled;
use Whity\Core\Exception\PluginExtractionUnsafe;
use Whity\Core\Exception\PluginIncompatible;
use Whity\Core\Exception\PluginNameUnsafe;
use Whity\Core\Exception\PluginPackageInvalid;
use Whity\Core\Http\HttpFetcher;
use Whity\Core\Plugin\PluginOperatorGate;
use Whity\Core\Plugin\PluginRecords;
use Whity\Core\Plugin\Store\WhityStoreConnectException;
use Whity\Core\Plugin\Store\WhityStoreConnector;
use Whity\Core\Plugin\StoreCatalogueEntry;
use Whity\Core\Plugin\Tenant\TenantManifestPublisher;
use Whity\Core\Plugin\Tenant\TenantPluginRepository;
use Whity\Core\Plugin\Trust\PluginTrust;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;
use Whity\Sdk\Manifest\InvalidManifestException;
use Whity\Core\PluginInstaller;
use Whity\Core\PluginLoader;
use Whity\Core\PluginState;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;

/**
 * POST /api/plugins/install-from-store — fetch a plugin package from a TRUSTED
 * plugin store and install it (landing DISABLED) through the SAME hardened
 * {@see PluginInstaller} pipeline as a manual upload.
 *
 * SECURITY — this endpoint makes the SERVER fetch an operator-supplied URL, so
 * SSRF is the headline risk. Three layers, checked in order (all reachable
 * WITHOUT a live store — every negative path returns before any outbound call):
 *   0. MASTER SWITCH (WC-feature-flags-audit) — `plugins.store_enabled`
 *      (default 'true'). An additional global kill-switch, same shape as
 *      `auth.sso_enabled`: lets an operator instantly disable the WHOLE store
 *      integration (install-from-store + the catalogue browser) without losing
 *      the allowlist below. Checked FIRST, before the allowlist itself.
 *   1. PRIMARY — an operator ALLOWLIST of trusted store hosts
 *      (`plugins.store_allowed_hosts`). Empty ⇒ the feature is OFF (403). The
 *      store URL's host must EXACTLY match an allowlisted host, so the server can
 *      only be aimed at hosts the operator vetted, never arbitrary internal ones.
 *   2. DEFENSE-IN-DEPTH — {@see HttpFetcher} enforces https + public-IP-only + no
 *      redirects + TLS verification on the resolved URL (its documented DNS-rebind
 *      TOCTOU is why the allowlist, not the IP guard, is the primary control).
 * The fetched bytes are NEVER trusted: they run the full PluginInstaller
 * validation (zip-slip/bomb, name allowlist, SDK gate, isolated introspection),
 * identical to an upload. The store token is sent as a bearer and never logged.
 * Internal errors never leak to the client (WC-186).
 */
final class InstallFromStoreApiHandler
{
    /** @var \Closure(string, array<string, string>): ?string */
    private \Closure $fetchPackage;

    /** @var \Closure(string): ?array<string, mixed> */
    /** @var \Closure(string, array<string, string>=): ?array<mixed> */
    private \Closure $fetchJson;

    /** @var \Closure(string, array<string, mixed>, array<string, string>): ?array<mixed> */
    private \Closure $postStoreJson;

    /**
     * @param \Closure(string, array<string, string>): ?string|null $fetchPackage
     *   Injectable package fetcher (url, headers) => raw bytes|null. Defaults to a
     *   size-capped, SSRF-guarded HttpFetcher; stubbed in tests.
     * @param \Closure(string): ?array<string, mixed>|null $fetchJson
     *   Injectable JSON fetcher (url) => decoded array|null, used to read a store's
     *   public catalogue. Defaults to the same SSRF-guarded HttpFetcher; stubbed
     *   in tests.
     */
    public function __construct(
        private readonly string $pluginDir,
        private readonly SettingsService $settings,
        private readonly ?PluginLoader $pluginLoader = null,
        private readonly ?AuditLogger $auditLogger = null,
        ?\Closure $fetchPackage = null,
        ?\Closure $fetchJson = null,
        private readonly ?PluginRecords $records = null,
        private readonly ?TenantManifestPublisher $publisher = null,
        private readonly ?TenantPluginRepository $workspacePlugins = null,
        private readonly ?PluginTrust $trust = null,
        private readonly ?WhityStoreConnector $connector = null,
        private readonly ?\Whity\Sdk\Licensing\StoreLicence $licence = null,
        ?\Closure $postStoreJson = null,
        private readonly string $returnUrl = '',
        /** WHIT-2046: tells the other workers that an update changed what they run. */
        private readonly ?\Whity\Core\Plugin\PluginTopologyEpoch $epoch = null,
    ) {
        $this->postStoreJson = $postStoreJson ?? static fn (string $url, array $payload, array $headers): ?array
            => (new HttpFetcher(timeoutSeconds: 20))->postJson($url, $payload, $headers);
        $this->fetchPackage = $fetchPackage ?? static fn (string $url, array $headers): ?string
            => (new HttpFetcher(timeoutSeconds: 15, maxBytes: PluginInstaller::MAX_UPLOAD_BYTES))
                ->getBinary($url, $headers);
        $this->fetchJson = $fetchJson ?? static fn (string $url, array $headers = []): ?array
            => (new HttpFetcher(timeoutSeconds: 15))->getJson($url, $headers);
    }

    /**
     * @param array<string, string> $params Route params (unused; none in the path).
     */
    public function install(Request $request, array $params = []): Response
    {
        $refusal = PluginOperatorGate::refusal();
        if ($refusal !== null) {
            return $refusal;
        }

        $body = json_decode($request->getBody(), true);
        if (!is_array($body)) {
            return Response::error('A JSON body is required.', 400);
        }

        $storeUrl = trim((string) ($body['store_url'] ?? ''));
        $slug = trim((string) ($body['slug'] ?? ''));
        $version = trim((string) ($body['version'] ?? ''));
        $token = (string) ($body['token'] ?? '');

        if ($storeUrl === '' || $slug === '' || $version === '') {
            return Response::error('store_url, slug and version are required.', 422);
        }
        // Safe path segments — never let slug/version inject into the download path.
        if (preg_match('/^[a-z0-9][a-z0-9._-]{0,127}$/', $slug) !== 1) {
            return Response::error('Invalid slug.', 422, ['code' => 'store_answer_wrong']);
        }
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9.+_-]{0,63}$/', $version) !== 1) {
            return Response::error('Invalid version.', 422, ['code' => 'store_answer_wrong']);
        }

        // ── SSRF allowlist (primary control) ─────────────────────────────────
        [$origin, $originError] = $this->resolveStoreOrigin($storeUrl);
        if ($originError !== null) {
            return $originError;
        }

        // ── Fetch (SSRF-guarded, token-authenticated) ────────────────────────
        $downloadUrl = $origin
            . '/api/v1/plugin-store/plugins/' . rawurlencode($slug)
            . '/versions/' . rawurlencode($version) . '/download';

        $headers = $this->authHeaders((string) $origin, $token);

        try {
            $bytes = ($this->fetchPackage)($downloadUrl, $headers);
        } catch (\Throwable $e) {
            // HttpFetcher guard refusal / transport error — logged, never leaked.
            error_log('[InstallFromStore] fetch refused/failed: ' . $e->getMessage());
            return Response::error('The store package could not be fetched.', 502, ['code' => 'store_unreachable']);
        }
        if ($bytes === null || $bytes === '') {
            return Response::error('The store rejected the request or the package was not found.', 502, ['code' => 'store_refused']);
        }

        // WHIT-1308 (#2189): Whity's signature on these exact bytes, before anything is unpacked.
        $unsigned = $this->signatureRefusal((string) $origin, $slug, $version, $bytes, 'install');
        if ($unsigned !== null) {
            return $unsigned;
        }

        // What the store says it reaches, for the consent record. Display data only.
        $listed = $this->records !== null ? $this->catalogueEntry((string) $origin, $slug) : null;

        // ── Install via the hardened pipeline (bytes never trusted) ───────────
        $installer = new PluginInstaller($this->pluginDir, $this->pluginLoader, $this->auditLogger);
        try {
            $entry = $installer->installFromBytes($bytes);
        } catch (PluginPackageInvalid | PluginNameUnsafe | PluginExtractionUnsafe $e) {
            return Response::error($e->clientMessage(), 400, $e->clientDetails());
        } catch (PluginIncompatible $e) {
            return Response::error($e->clientMessage(), 422, $e->clientDetails());
        } catch (PluginAlreadyInstalled $e) {
            return Response::error($e->clientMessage(), 409, $e->clientDetails());
        } catch (\Throwable $e) {
            error_log('[InstallFromStore] install failed: ' . $e->getMessage());
            return Response::error('Failed to install the plugin.', 500, ['code' => 'install_failed']);
        }

        $inspected = $installer->lastInspected();
        if ($inspected !== null && $this->records !== null) {
            $domains = StoreCatalogueEntry::domains($listed['outside_domains'] ?? null);
            $this->records->recordInstall(
                $inspected['name'],
                'store',
                (string) parse_url((string) $origin, PHP_URL_HOST),
                $slug,
                $inspected['version'],
                $inspected['sha256'],
                $inspected['permissions'],
                $domains,
                PluginOperatorGate::actorProfile($request)
            );
            // S.3: "Allow and continue" is the consent, kept with the person and the list.
            $this->auditLogger?->record('plugin.installed', [
                'target_type' => 'plugin',
                'metadata' => [
                    'plugin' => $inspected['name'],
                    'version' => $inspected['version'],
                    'sha256' => $inspected['sha256'],
                    'store' => $origin,
                    'permissions' => $inspected['permissions'],
                    'outside_domains' => $domains,
                ],
            ]);
        }

        return Response::json(['data' => $entry], 201);
    }

    /**
     * POST /api/workspace-plugins/install-from-store - put a declarative plugin
     * from a trusted store into this workspace (decision 2).
     *
     * It's a plugin.json, which is data: no publisher code runs anywhere. It goes
     * through the same validation and workspace policy as one written here, so a
     * store can't reach further than the workspace itself could. It lands turned
     * off, and only a signed attestation that checks out against a key pinned in
     * core turns it on (S.12): nothing in the manifest or the catalogue can.
     *
     * @param array<string, string> $params
     */
    public function installDeclarative(Request $request, array $params = []): Response
    {
        $tenantId = TenantContext::getTenantId();
        if ($tenantId === null || $tenantId <= 0) {
            return Response::error('A workspace is required', 403, ['code' => 'choose_workspace']);
        }
        if ($this->publisher === null || $this->workspacePlugins === null) {
            return Response::error('Workspace plugins are unavailable', 503, ['code' => 'not_available']);
        }

        $body = json_decode($request->getBody(), true);
        if (!is_array($body)) {
            return Response::error('A JSON body is required.', 400);
        }
        $storeUrl = trim((string) ($body['store_url'] ?? ''));
        $slug = trim((string) ($body['slug'] ?? ''));
        $version = trim((string) ($body['version'] ?? ''));
        $token = (string) ($body['token'] ?? '');
        if ($storeUrl === '' || $slug === '' || $version === '') {
            return Response::error('store_url, slug and version are required.', 422);
        }
        if (preg_match('/^[a-z0-9][a-z0-9._-]{0,127}$/', $slug) !== 1) {
            return Response::error('Invalid slug.', 422, ['code' => 'store_answer_wrong']);
        }
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9.+_-]{0,63}$/', $version) !== 1) {
            return Response::error('Invalid version.', 422, ['code' => 'store_answer_wrong']);
        }

        [$origin, $originError] = $this->resolveStoreOrigin($storeUrl);
        if ($originError !== null) {
            return $originError;
        }
        $origin = (string) $origin;

        try {
            $bytes = ($this->fetchPackage)(
                $origin . '/api/v1/plugin-store/plugins/' . rawurlencode($slug) . '/versions/' . rawurlencode($version) . '/manifest',
                $this->authHeaders($origin, $token)
            );
        } catch (\Throwable $e) {
            error_log('[InstallFromStore] manifest fetch refused/failed: ' . $e->getMessage());
            return Response::error('The store manifest could not be fetched.', 502, ['code' => 'store_unreachable']);
        }
        $manifest = is_string($bytes) ? json_decode($bytes, true) : null;
        if (!is_array($manifest)) {
            return Response::error('The store did not return a plugin manifest.', 502, ['code' => 'store_answer_wrong']);
        }

        $actor = PluginOperatorGate::actorProfile($request);
        try {
            $parsed = $this->publisher->check($tenantId, $manifest);
            if ($parsed->version() !== $version) {
                return Response::error('The manifest is a different version.', 422, ['code' => 'other_version']);
            }
            if ($this->workspacePlugins->liveVersionId($tenantId, $parsed->name()) !== null) {
                return Response::error('This plugin is already in this workspace.', 409, ['code' => 'plugin_here']);
            }
            $published = $this->publisher->publishTurnedOff($tenantId, $manifest, $actor);
        } catch (InvalidManifestException $e) {
            return Response::json(['error' => 'This plugin is not allowed in a workspace.', 'details' => ['errors' => $e->getErrors(), 'code' => 'not_allowed_here']], 422);
        } catch (\Throwable $e) {
            error_log('[InstallFromStore] declarative install failed: ' . $e->getMessage());
            return Response::error('Failed to install the plugin.', 500, ['code' => 'install_failed']);
        }

        $enabled = false;
        $attestation = $this->fetchAttestation($origin, $slug, $version);
        if ($attestation !== null && $this->trust !== null) {
            $verified = $this->trust->grant(
                $attestation,
                $published['plugin'],
                $published['version'],
                hash('sha256', (string) $bytes),
                $published['hash'],
                $actor,
                $tenantId
            );
            if ($verified) {
                $enabled = $this->workspacePlugins->setEnabled($tenantId, $published['plugin'], true);
                if ($enabled) {
                    $this->publisher->seedStarters($tenantId, $published['plugin']);
                }
            }
        }

        // S.3: "Allow and continue" is the consent, kept with the person and the list.
        $this->auditLogger?->record('tenant_plugin.installed', [
            'tenant_id' => $tenantId,
            'target_type' => 'tenant_plugin',
            'target_id' => $published['version_id'],
            'metadata' => [
                'plugin' => $published['plugin'],
                'version' => $published['version'],
                'hash' => $published['hash'],
                'store' => $origin,
                'permissions' => $parsed->permissions(),
            ],
        ]);

        return Response::json(['data' => [
            'plugin' => $published['plugin'],
            'slug' => \Whity\Sdk\PluginNamespace::slug($published['plugin']),
            'version' => $published['version'],
            'enabled' => $enabled,
        ]], 201);
    }

    /**
     * WHIT-1308 (#2189), owner decision 2026-11-20: a code plugin from a store
     * runs on this server, so it needs Whity's signed statement that these exact
     * bytes passed review before anything is unpacked. A package with no
     * statement (or none that can be checked, because no key is pinned in core
     * yet) is refused unless the operator turned on
     * {@see SettingsRegistry::PLUGINS_STORE_ALLOW_UNSIGNED}, and every package
     * that lets through is in the audit log. A statement that doesn't hold
     * (forged, another package, expired, withdrawn) is refused whatever that
     * setting says. A .zip the operator uploads by hand doesn't come through here.
     *
     * @param 'install'|'update' $during
     */
    private function signatureRefusal(string $origin, string $slug, string $version, string $bytes, string $during): ?Response
    {
        $sha256 = hash('sha256', $bytes);
        $envelope = $this->fetchAttestation($origin, $slug, $version);
        if ($envelope === null || $this->trust === null) {
            $check = ['ok' => false, 'reason' => $this->trust === null ? 'no_keys' : 'missing', 'plugin' => null];
        } else {
            $check = $this->trust->checkStorePackage($envelope, $version, $sha256);
        }
        if ($check['ok']) {
            return null;
        }

        $metadata = [
            'store' => $origin,
            'slug' => $slug,
            'version' => $version,
            'sha256' => $sha256,
            'reason' => $check['reason'],
            'during' => $during,
        ];
        if (in_array($check['reason'], ['missing', 'no_keys'], true)) {
            if ($this->allowUnsigned()) {
                $this->auditLogger?->record('plugin.store_unsigned.installed', [
                    'target_type' => 'plugin',
                    'metadata' => $metadata,
                ]);

                return null;
            }
            $this->auditLogger?->record('plugin.store_unsigned.refused', [
                'target_type' => 'plugin',
                'metadata' => $metadata,
            ]);

            return Response::error(
                "This package isn't signed by Whity, so it can't be installed.",
                422,
                ['reason' => 'unsigned']
            );
        }

        $this->auditLogger?->record('plugin.store_unsigned.refused', [
            'target_type' => 'plugin',
            'metadata' => $metadata + ['attested_plugin' => $check['plugin']],
        ]);

        return Response::error(match ($check['reason']) {
            'list_stale' => "Whity's list of withdrawn plugins is out of date. Import a fresh list, then try again.",
            'revoked' => "Whity has withdrawn this version, so it can't be installed.",
            'expired' => "Whity's signature on this package has expired. Try again once the store has a fresh one.",
            default => "Whity's signature doesn't match this package, so it can't be installed.",
        }, 422, ['reason' => $check['reason']]);
    }

    /** The operator's temporary override for unsigned store packages; off unless turned on. */
    private function allowUnsigned(): bool
    {
        return ($this->settings->getGlobal()[SettingsRegistry::PLUGINS_STORE_ALLOW_UNSIGNED] ?? 'false') === 'true';
    }

    /** The store's signed statement about this version, if it has one. Checked by PluginTrust. */
    private function fetchAttestation(string $origin, string $slug, string $version): ?string
    {
        if ($this->trust === null) {
            return null;
        }
        try {
            $bytes = ($this->fetchPackage)(
                $origin . '/api/v1/plugin-store/plugins/' . rawurlencode($slug) . '/versions/' . rawurlencode($version) . '/attestation',
                []
            );
        } catch (\Throwable) {
            return null;
        }

        return is_string($bytes) && $bytes !== '' ? $bytes : null;
    }

    /**
     * GET /api/plugins/trust-status - whether Verified can work here, and how
     * fresh the revocation list is (decision 7's banner).
     *
     * @param array<string, string> $params
     */
    public function trustStatus(Request $request, array $params = []): Response
    {
        return Response::json(['data' => $this->trust?->status() ?? [
            'keys' => 0,
            'sequence' => null,
            'issued_at' => null,
            'expires_at' => null,
            'stale' => true,
        ]]);
    }

    /**
     * POST /api/plugins/revocations - apply a signed revocation list. How an
     * offline install keeps up: the signature is what's trusted, not the caller.
     *
     * @param array<string, string> $params
     */
    public function importRevocations(Request $request, array $params = []): Response
    {
        $refusal = PluginOperatorGate::refusal();
        if ($refusal !== null) {
            return $refusal;
        }
        if ($this->trust === null) {
            return Response::error('Verification is unavailable', 503);
        }
        $result = $this->trust->applyRevocationList($request->getBody());

        return $result['ok']
            ? Response::json(['data' => $this->trust->status()])
            : Response::error('This revocation list was refused.', 422, ['reason' => $result['reason']]);
    }

    /**
     * GET /api/plugins/updates - newer versions of store-installed plugins, and
     * updates waiting for approval. An operator's list; a workspace gets none.
     *
     * @param array<string, string> $params
     */
    public function availableUpdates(Request $request, array $params = []): Response
    {
        if ($this->records === null || !PluginOperatorGate::isOperator()) {
            return Response::json(['data' => [], 'meta' => ['stores_unreachable' => 0]]);
        }

        $catalogues = [];
        $unreachable = [];
        $updates = [];
        foreach ($this->records->installs() as $name => $install) {
            if (($install['source'] ?? null) !== 'store' || !is_string($install['store_host'] ?? null)) {
                continue;
            }
            $host = $install['store_host'];
            if (!array_key_exists($host, $catalogues)) {
                $catalogues[$host] = $this->catalogue('https://' . $host);
                if ($catalogues[$host] === null) {
                    $unreachable[$host] = true;
                }
            }
            $listed = null;
            foreach ($catalogues[$host] ?? [] as $entry) {
                if ($entry['slug'] === ($install['store_slug'] ?? null)) {
                    $listed = $entry;
                }
            }
            $latest = is_string($listed['latest_version'] ?? null) ? $listed['latest_version'] : null;
            if ($latest !== null && version_compare($latest, (string) $install['version'], '>')) {
                $updates[] = [
                    'plugin' => (string) $name,
                    'installed_version' => (string) $install['version'],
                    'latest_version' => $latest,
                ];
            }
        }

        return Response::json(['data' => $updates, 'meta' => ['stores_unreachable' => count($unreachable)]]);
    }

    /**
     * POST /api/plugins/{name}/update {token?} - fetch the store's latest version.
     *
     * Nothing updates by itself: this is a person asking for it, because an update
     * is new code on the server. The package goes through the same checks as an
     * install and waits beside the old version. With no new access it applies
     * straight away. With new permissions or outside domains it waits for approval,
     * and the old version keeps running (S.6).
     *
     * @param array<string, string> $params
     */
    public function update(Request $request, array $params): Response
    {
        $refusal = PluginOperatorGate::refusal();
        if ($refusal !== null) {
            return $refusal;
        }

        $name = $params['name'] ?? '';
        $install = $this->records?->install($name);
        if ($this->records === null || $install === null) {
            return Response::error('Plugin not found', 404, ['code' => 'plugin_gone']);
        }
        if ($install['source'] !== 'store' || !is_string($install['store_host']) || !is_string($install['store_slug'])) {
            return Response::error('This plugin was not installed from a store.', 422, ['code' => 'not_from_store']);
        }
        if ($this->records->removal($name) !== null) {
            return Response::error('This plugin was uninstalled. Reinstall it first.', 409, ['code' => 'plugin_uninstalled']);
        }

        [$origin, $originError] = $this->resolveStoreOrigin('https://' . $install['store_host']);
        if ($originError !== null) {
            return $originError;
        }

        $listed = $this->catalogueEntry((string) $origin, $install['store_slug']);
        $latest = is_string($listed['latest_version'] ?? null) ? $listed['latest_version'] : null;
        if ($latest === null) {
            return Response::error('The store has no version of this plugin.', 502, ['code' => 'no_version']);
        }
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9.+_-]{0,63}$/', $latest) !== 1) {
            return Response::error('Invalid version.', 502, ['code' => 'store_answer_wrong']);
        }
        if (!version_compare($latest, (string) $install['version'], '>')) {
            return Response::error('This plugin is up to date.', 409, ['code' => 'up_to_date']);
        }

        $body = json_decode($request->getBody(), true);
        $token = is_array($body) ? (string) ($body['token'] ?? '') : '';
        $headers = $this->authHeaders((string) $origin, $token);
        $downloadUrl = $origin
            . '/api/v1/plugin-store/plugins/' . rawurlencode($install['store_slug'])
            . '/versions/' . rawurlencode($latest) . '/download';

        try {
            $bytes = ($this->fetchPackage)($downloadUrl, $headers);
        } catch (\Throwable $e) {
            error_log('[InstallFromStore] update fetch refused/failed: ' . $e->getMessage());
            return Response::error('The store package could not be fetched.', 502, ['code' => 'store_unreachable']);
        }
        if ($bytes === null || $bytes === '') {
            return Response::error('The store rejected the request or the package was not found.', 502, ['code' => 'store_refused']);
        }

        // WHIT-1308 (#2189): an update is new code too, so it needs the same signature.
        $unsigned = $this->signatureRefusal((string) $origin, $install['store_slug'], $latest, $bytes, 'update');
        if ($unsigned !== null) {
            return $unsigned;
        }

        $installer = new PluginInstaller($this->pluginDir, $this->pluginLoader, $this->auditLogger);
        try {
            $staged = $installer->stageUpdate($bytes, $name);
        } catch (PluginPackageInvalid | PluginNameUnsafe | PluginExtractionUnsafe $e) {
            return Response::error($e->clientMessage(), 400, $e->clientDetails());
        } catch (PluginIncompatible $e) {
            return Response::error($e->clientMessage(), 422, $e->clientDetails());
        } catch (\Throwable $e) {
            error_log('[InstallFromStore] update failed: ' . $e->getMessage());
            return Response::error('The update could not be prepared.', 500, ['code' => 'update_failed']);
        }

        // The package decides what version it is, not the catalogue, and it may
        // never take a plugin backwards.
        if (!version_compare($staged['version'], (string) $install['version'], '>')) {
            // An update that already waits for a yes stays as it is.
            $installer->discardStagedUpdate($name, is_string($install['pending_sha256'] ?? null) ? $install['pending_sha256'] : null);
            return Response::error('The package is not newer than what is installed.', 422, ['code' => 'not_newer']);
        }

        $domains = StoreCatalogueEntry::domains($listed['outside_domains'] ?? null);
        $newPermissions = array_values(array_diff($staged['permissions'], PluginRecords::decodeList($install['permissions'])));
        $newDomains = array_values(array_diff($domains, PluginRecords::decodeList($install['outside_domains'])));

        if ($newPermissions !== [] || $newDomains !== []) {
            $this->records->setPending($name, $staged['version'], $staged['sha256'], $staged['permissions'], $domains);
            $installer->discardStagedUpdate($name, $staged['sha256']);
            $this->auditLogger?->record('plugin.update.waiting', [
                'target_type' => 'plugin',
                'metadata' => [
                    'plugin' => $name,
                    'from' => $install['version'],
                    'to' => $staged['version'],
                    'new_permissions' => $newPermissions,
                    'new_domains' => $newDomains,
                ],
            ]);

            return Response::json(['data' => [
                'status' => 'waiting_approval',
                'version' => $staged['version'],
                'new_permissions' => $newPermissions,
                'new_domains' => $newDomains,
            ]]);
        }

        return $this->applyUpdate($installer, $name, $install, $staged['version'], $staged['sha256'], $staged['permissions'], $domains);
    }

    /**
     * POST /api/plugins/{name}/update/approve - accept the waiting update's new access.
     *
     * The body names what the operator was shown (`version`, `new_permissions`,
     * `new_domains`). When another update waits now, nothing is applied and the
     * 409 carries the one that does.
     *
     * @param array<string, string> $params
     */
    public function approveUpdate(Request $request, array $params): Response
    {
        $refusal = PluginOperatorGate::refusal();
        if ($refusal !== null) {
            return $refusal;
        }

        $name = $params['name'] ?? '';
        $install = $this->records?->install($name);
        if ($this->records === null || $install === null || !is_string($install['pending_version'] ?? null)) {
            return Response::error('No update is waiting for this plugin.', 404, ['code' => 'no_update']);
        }
        // Signed when it was fetched; Whity may have withdrawn it while it waited.
        if ($this->trust?->isWithdrawn($name, $install['pending_version']) === true) {
            $this->auditLogger?->record('plugin.update.refused', [
                'target_type' => 'plugin',
                'metadata' => ['plugin' => $name, 'version' => $install['pending_version'], 'reason' => 'revoked'],
            ]);

            return Response::error("Whity has withdrawn this version, so it can't be installed.", 422, ['reason' => 'revoked']);
        }

        $shown = JsonBody::parsed($request);
        $waiting = PluginRecords::waiting($install) ?? [];
        foreach ($waiting as $field => $now) {
            // Left out counts as not seen, so nothing is approved unread.
            $seen = $shown[$field] ?? null;
            if (is_array($seen) && is_array($now)) {
                sort($seen);
                sort($now);
            }
            if ($seen !== $now) {
                return Response::error('The update changed. Look at it again.', 409, ['code' => 'update_changed'] + $waiting);
            }
        }

        return $this->applyUpdate(
            new PluginInstaller($this->pluginDir, $this->pluginLoader, $this->auditLogger),
            $name,
            $install,
            $install['pending_version'],
            is_string($install['pending_sha256'] ?? null) ? $install['pending_sha256'] : null,
            PluginRecords::decodeList($install['pending_permissions'] ?? null),
            PluginRecords::decodeList($install['pending_domains'] ?? null),
        );
    }

    /**
     * POST /api/plugins/{name}/update/reject - drop the waiting update and stay on this version.
     *
     * @param array<string, string> $params
     */
    public function rejectUpdate(Request $request, array $params): Response
    {
        $refusal = PluginOperatorGate::refusal();
        if ($refusal !== null) {
            return $refusal;
        }

        $name = $params['name'] ?? '';
        $install = $this->records?->install($name);
        if ($this->records === null || $install === null || !is_string($install['pending_version'] ?? null)) {
            return Response::error('No update is waiting for this plugin.', 404, ['code' => 'no_update']);
        }

        (new PluginInstaller($this->pluginDir, $this->pluginLoader, $this->auditLogger))->discardStagedUpdate($name);
        $this->records->clearPending($name);
        $this->auditLogger?->record('plugin.update.rejected', [
            'target_type' => 'plugin',
            'metadata' => ['plugin' => $name, 'version' => $install['pending_version']],
        ]);

        return Response::json(['data' => ['status' => 'rejected']]);
    }

    /**
     * Swap in the staged version, which lands turned off (see
     * {@see PluginInstaller::applyStagedUpdate()}), and record it.
     *
     * @param array<string, mixed> $install
     * @param list<string> $permissions
     * @param list<string> $domains
     */
    private function applyUpdate(
        PluginInstaller $installer,
        string $name,
        array $install,
        string $version,
        ?string $sha256,
        array $permissions,
        array $domains,
    ): Response {
        // Looked at before anything is turned off: what can't be replaced keeps running.
        if (!$installer->isStaged($name, $sha256)) {
            // Its files are gone, or wait where an older Whity put them: offered anew.
            $installer->discardStagedUpdate($name);
            $this->records?->clearPending($name);

            return Response::error('This update has to be fetched again. The plugin was not changed.', 409, ['reason' => 'update_gone']);
        }
        // Another update may have gone in while this one was fetched.
        $now = $this->records?->install($name)['version'] ?? null;
        if (is_string($now) && !version_compare($version, $now, '>')) {
            return Response::error('This plugin is up to date.', 409, ['code' => 'up_to_date']);
        }

        $loader = $this->pluginLoader;
        $turnedOff = [];
        try {
            if ($loader !== null) {
                foreach ($loader->getPluginMetadata() as $meta) {
                    if ($meta['name'] === $name) {
                        $loader->disablePlugin($meta['id']);
                        if ($meta['status'] === PluginState::Active->value) {
                            $turnedOff[] = $meta['id'];
                        }
                    }
                }
            }
            $installer->applyStagedUpdate($name, $sha256);
        } catch (\Throwable $e) {
            // Still staged: the old files are the ones in place, so they go on as they were.
            if ($installer->isStaged($name, $sha256)) {
                foreach ($turnedOff as $id) {
                    $loader?->reEnablePlugin($id);
                }
            }
            if ($e instanceof PluginPackageInvalid) {
                return Response::error($e->clientMessage(), 409, $e->clientDetails());
            }
            error_log('[InstallFromStore] update apply failed: ' . $e->getMessage());
            return Response::error('The update could not be applied.', 500, ['code' => 'update_failed']);
        }

        $this->records?->recordUpdated($name, $version, $sha256, $permissions, $domains);
        $this->epoch?->bump();
        $this->auditLogger?->record('plugin.updated', [
            'target_type' => 'plugin',
            'metadata' => [
                'plugin' => $name,
                'from' => $install['version'],
                'to' => $version,
                'sha256' => $sha256,
                'permissions' => $permissions,
                'outside_domains' => $domains,
            ],
        ]);

        return Response::json(['data' => [
            'status' => 'updated',
            'version' => $version,
            'state' => 'disabled',
            'worker_restart_required' => $loader?->isWorkerRecyclePending() ?? false,
        ]]);
    }

    /**
     * A store's catalogue, normalised, or null when it can't be read.
     *
     * @return list<array<string, mixed>>|null
     */
    private function catalogue(string $origin): ?array
    {
        try {
            $payload = ($this->fetchJson)($origin . '/api/v1/plugin-store/plugins', $this->authHeaders($origin, ''));
        } catch (\Throwable $e) {
            error_log('[StoreBrowse] catalogue fetch refused/failed: ' . $e->getMessage());
            return null;
        }
        if (!is_array($payload) || !isset($payload['data']) || !is_array($payload['data'])) {
            return null;
        }

        return array_values(array_filter(array_map(
            static fn (mixed $raw): ?array => is_array($raw) ? StoreCatalogueEntry::normalize($raw) : null,
            $payload['data']
        )));
    }

    /** @return array<string, mixed>|null */
    private function catalogueEntry(string $origin, string $slug): ?array
    {
        foreach ($this->catalogue($origin) ?? [] as $entry) {
            if ($entry['slug'] === $slug) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * GET /api/plugins/store/allowed — the trusted store hosts the operator has
     * configured, so the admin UI can offer a store picker and know whether the
     * feature is on. Read-only, no outbound request.
     *
     * @param array<string, string> $params
     */
    public function allowedStores(Request $request, array $params = []): Response
    {
        $hosts = $this->allowedHosts();

        return Response::json([
            'data' => [
                // Both gates must pass: the operator master switch AND a
                // non-empty allowlist. Reported together so the admin UI shows
                // one clear signal regardless of which gate is actually closed.
                'enabled' => $this->storeEnabled() && $hosts !== [],
                'hosts' => $hosts,
                // WHIT-869: whether this caller's tenant may install at all. The
                // page combines it with the plugins:install permission.
                'can_install' => PluginOperatorGate::isOperator(),
                // A declarative plugin goes into one workspace, so any workspace may.
                'can_install_declarative' => (TenantContext::getTenantId() ?? 0) > 0,
                // WHIT-1003: whether this installation is connected to a store through Whity ID.
                'connection' => $this->connectionForCaller(),
            ],
        ]);
    }

    /**
     * GET /api/plugins/store/catalog?store_url=…&q=… — browse (and search) a
     * trusted store's PUBLIC catalogue on the caller's behalf. The host must be
     * on the allowlist (same SSRF control as install); the browser never talks to
     * the store directly. `q` filters by slug/name/description/tags (substring,
     * case-insensitive). Never leaks internal errors.
     *
     * @param array<string, string> $params
     */
    public function browseCatalog(Request $request, array $params = []): Response
    {
        // Query params: at runtime Request::fromGlobals() strips the query from
        // getPath() (path only), so the reliable source is PHP's native $_GET.
        // In unit tests the query is carried in the path, so parse that first and
        // fall back to $_GET for the live request.
        $query = [];
        $qs = parse_url($request->getPath(), PHP_URL_QUERY);
        if (is_string($qs) && $qs !== '') {
            parse_str($qs, $query);
        } else {
            $query = $_GET;
        }
        // parse_str/$_GET can yield arrays (e.g. `?q[]=x`); accept only scalar strings.
        $storeUrlRaw = $query['store_url'] ?? '';
        $searchRaw = $query['q'] ?? '';
        $storeUrl = is_string($storeUrlRaw) ? trim($storeUrlRaw) : '';
        $search = is_string($searchRaw) ? strtolower(trim($searchRaw)) : '';

        if ($storeUrl === '') {
            return Response::error('store_url is required.', 422);
        }

        [$origin, $originError] = $this->resolveStoreOrigin($storeUrl);
        if ($originError !== null) {
            return $originError;
        }

        try {
            $payload = ($this->fetchJson)($origin . '/api/v1/plugin-store/plugins', $this->authHeaders((string) $origin, ''));
        } catch (\Throwable $e) {
            error_log('[StoreBrowse] catalogue fetch refused/failed: ' . $e->getMessage());
            return Response::error('The store catalogue could not be fetched.', 502, ['code' => 'store_unreachable']);
        }
        if (!is_array($payload) || !isset($payload['data']) || !is_array($payload['data'])) {
            return Response::error('The store returned an unexpected catalogue response.', 502, ['code' => 'store_answer_wrong']);
        }

        /** @var list<array<string, mixed>> $plugins */
        $plugins = array_values(array_filter($payload['data'], 'is_array'));

        if ($search !== '') {
            $plugins = array_values(array_filter(
                $plugins,
                static fn (array $p): bool => self::matchesSearch($p, $search)
            ));
        }

        // A store's fields are display data; only checked ones go on (StoreCatalogueEntry).
        $plugins = array_values(array_filter(array_map(StoreCatalogueEntry::normalize(...), $plugins)));

        return Response::json([
            'data' => $plugins,
            'store_url' => $origin,
            'count' => count($plugins),
        ]);
    }

    /**
     * Whether a catalogue entry matches a lower-cased search term across its
     * slug, name, description and tags.
     *
     * @param array<string, mixed> $plugin
     */
    private static function matchesSearch(array $plugin, string $needle): bool
    {
        $haystacks = [
            (string) ($plugin['slug'] ?? ''),
            (string) ($plugin['name'] ?? ''),
            (string) ($plugin['description'] ?? ''),
            (string) ($plugin['author'] ?? ''),
        ];
        if (isset($plugin['tags']) && is_array($plugin['tags'])) {
            foreach ($plugin['tags'] as $tag) {
                $haystacks[] = (string) $tag;
            }
        }
        foreach ($haystacks as $h) {
            if ($h !== '' && str_contains(strtolower($h), $needle)) {
                return true;
            }
        }

        return false;
    }

    // ── Store licensing (PR-4) ────────────────────────────────────────────────

    /**
     * POST /api/plugins/store/checkout {store_url, slug, plan, period, currency?, trial?} — buy a
     * paid plugin, or start its trial, for this installation. Buying returns the Whity Pay
     * checkout to send the operator to; it comes back to the store page.
     *
     * @param array<string, string> $params
     */
    public function checkout(Request $request, array $params = []): Response
    {
        $refusal = PluginOperatorGate::refusal();
        if ($refusal !== null) {
            return $refusal;
        }
        if ($this->connector === null) {
            return Response::error('Buying from a store is unavailable.', 503, ['code' => 'not_available']);
        }
        $body = json_decode($request->getBody(), true);
        if (!is_array($body)) {
            return Response::error('A JSON body is required.', 400);
        }
        $slug = trim((string) ($body['slug'] ?? ''));
        if (preg_match('/^[a-z0-9][a-z0-9._-]{0,127}$/', $slug) !== 1) {
            return Response::error('Invalid slug.', 422, ['code' => 'store_answer_wrong']);
        }
        [$origin, $originError] = $this->resolveStoreOrigin(trim((string) ($body['store_url'] ?? '')));
        if ($originError !== null) {
            return $originError;
        }
        $host = (string) parse_url((string) $origin, PHP_URL_HOST);
        $token = $this->connector->accessTokenFor($host);
        if ($token === null) {
            return Response::error('Connect this installation to the store first.', 409, ['code' => 'connect_first']);
        }

        $period = (string) ($body['period'] ?? '');
        $plan = (string) ($body['plan'] ?? 'standard');
        $payload = array_filter([
            'plan' => preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $plan) === 1 ? $plan : 'standard',
            'period' => in_array($period, ['month', 'year', 'once'], true) ? $period : 'month',
            'currency' => is_string($body['currency'] ?? null) && preg_match('/^[A-Z]{3}$/', $body['currency']) === 1 ? $body['currency'] : null,
            'trial' => ($body['trial'] ?? false) === true ? true : null,
            'return_url' => $this->returnUrl !== '' ? $this->returnUrl . '?bought=' . rawurlencode($slug) : null,
            'name' => (string) ($this->connector->status()['account']['name'] ?? ''),
            'email' => $this->connector->accountEmail(),
        ], static fn ($value): bool => $value !== null && $value !== '');

        try {
            $response = ($this->postStoreJson)(
                $origin . '/api/v1/plugin-store/plugins/' . rawurlencode($slug) . '/checkout',
                $payload,
                ['Authorization' => 'Bearer ' . $token],
            );
        } catch (\Throwable $e) {
            error_log('[StoreCheckout] refused/failed: ' . $e->getMessage());
            $response = null;
        }
        $data = is_array($response) && is_array($response['data'] ?? null) ? $response['data'] : null;
        if ($data === null) {
            // The store's own sentence when it gave one (a closed set of plain messages), with no code of ours.
            $reason = is_array($response) && is_string($response['error'] ?? null) ? mb_substr($response['error'], 0, 200) : null;

            return Response::error($reason ?? 'The store could not start the purchase.', 502, $reason === null ? ['code' => 'purchase_failed'] : []);
        }

        $this->auditLogger?->record('plugin_store.checkout', [
            'target_type' => 'plugin_store',
            'metadata' => ['store' => $host, 'slug' => $slug, 'trial' => ($body['trial'] ?? false) === true],
        ]);

        if (is_string($data['checkout_url'] ?? null) && str_starts_with($data['checkout_url'], 'https://')) {
            return Response::json(['data' => ['checkout_url' => $data['checkout_url']]]);
        }

        return Response::json(['data' => ['status' => (string) ($data['status'] ?? 'trialing')]]);
    }

    /**
     * GET /api/plugins/store/licences/{slug} — this installation's licence for a store plugin.
     *
     * @param array<string, string> $params
     */
    public function licenceStatus(Request $request, array $params = []): Response
    {
        // WHIT-1275 (#2242): an installation's licences are the operator's.
        $refusal = PluginOperatorGate::refusal();
        if ($refusal !== null) {
            return $refusal;
        }
        if ($this->licence === null) {
            return Response::json(['data' => \Whity\Sdk\Licensing\LicenceState::unlicensed('Licences are unavailable.')->toArray()]);
        }

        return Response::json(['data' => $this->licence->status((string) ($params['slug'] ?? ''))->toArray()]);
    }

    // ── Connect to Whity store (WHIT-1003) ───────────────────────────────────

    /**
     * GET /api/plugins/store/connection — whether this installation is connected to a store
     * through Whity ID, as which account, and whether it needs signing in again.
     *
     * @param array<string, string> $params
     */
    public function connection(Request $request, array $params = []): Response
    {
        return Response::json(['data' => $this->connectionForCaller()]);
    }

    /**
     * The store connection as this caller may see it (WHIT-1275, #2242). It is
     * the operator's own Whity ID account, so a workspace learns only whether
     * the installation is connected, to which store, and whether it needs
     * signing in again: never the account, its issuer or when it connected.
     *
     * @return array<string, mixed>
     */
    private function connectionForCaller(): array
    {
        $status = $this->connector?->status() ?? ['connected' => false];
        if (PluginOperatorGate::isOperator()) {
            return $status;
        }

        return array_intersect_key($status, array_flip(['connected', 'store_host', 'needs_reconnect']));
    }

    /**
     * POST /api/plugins/store/connect {store_url} — begin connecting. Returns the Whity ID URL
     * to send the operator's browser to; Whity ID sends them back to the plugin settings.
     *
     * @param array<string, string> $params
     */
    public function connect(Request $request, array $params = []): Response
    {
        $refusal = PluginOperatorGate::refusal();
        if ($refusal !== null) {
            return $refusal;
        }
        if ($this->connector === null) {
            return Response::error('Connecting to a store is unavailable.', 503, ['code' => 'not_available']);
        }

        $body = json_decode($request->getBody(), true);
        $storeUrl = is_array($body) ? trim((string) ($body['store_url'] ?? '')) : '';
        if ($storeUrl === '') {
            $hosts = $this->allowedHosts();
            $storeUrl = $hosts === [] ? '' : 'https://' . $hosts[0];
        }
        if ($storeUrl === '') {
            return Response::error('store_url is required.', 422);
        }

        [$origin, $originError] = $this->resolveStoreOrigin($storeUrl);
        if ($originError !== null) {
            return $originError;
        }

        try {
            $url = $this->connector->start((string) $origin, PluginOperatorGate::actorProfile($request));
        } catch (WhityStoreConnectException $e) {
            return Response::error($e->clientMessage(), $e->status, $e->details());
        }

        return Response::json(['data' => ['authorize_url' => $url]]);
    }

    /**
     * POST /api/plugins/store/connect/complete {code, state} — finish connecting with what
     * Whity ID sent back to the plugin settings page.
     *
     * @param array<string, string> $params
     */
    public function completeConnect(Request $request, array $params = []): Response
    {
        $refusal = PluginOperatorGate::refusal();
        if ($refusal !== null) {
            return $refusal;
        }
        if ($this->connector === null) {
            return Response::error('Connecting to a store is unavailable.', 503, ['code' => 'not_available']);
        }

        $body = json_decode($request->getBody(), true);
        $code = is_array($body) ? (string) ($body['code'] ?? '') : '';
        $state = is_array($body) ? (string) ($body['state'] ?? '') : '';
        if ($code === '' || $state === '' || strlen($code) > 2048 || strlen($state) > 512) {
            return Response::error('code and state are required.', 422);
        }

        try {
            $status = $this->connector->complete($code, $state, PluginOperatorGate::actorProfile($request));
        } catch (WhityStoreConnectException $e) {
            return Response::error($e->clientMessage(), $e->status, $e->details());
        }

        $this->auditLogger?->record('plugin_store.connected', [
            'target_type' => 'plugin_store',
            'metadata' => [
                'store' => $status['store_host'] ?? null,
                'issuer' => $status['issuer'] ?? null,
                'account' => $status['account']['email'] ?? null,
            ],
        ]);

        return Response::json(['data' => $status]);
    }

    /**
     * DELETE /api/plugins/store/connection — disconnect: revoke at Whity ID and forget the tokens.
     *
     * @param array<string, string> $params
     */
    public function disconnect(Request $request, array $params = []): Response
    {
        $refusal = PluginOperatorGate::refusal();
        if ($refusal !== null) {
            return $refusal;
        }
        if ($this->connector === null) {
            return Response::error('Connecting to a store is unavailable.', 503, ['code' => 'not_available']);
        }

        $before = $this->connector->status();
        $this->connector->disconnect();
        $this->auditLogger?->record('plugin_store.disconnected', [
            'target_type' => 'plugin_store',
            'metadata' => ['store' => $before['store_host'] ?? null],
        ]);

        return Response::json(['data' => ['connected' => false]]);
    }

    /**
     * The Authorization header for a call to this store: the operator's own token when one was
     * given, else a fresh Whity ID token when this installation is connected to that store.
     * That connection is the operator's account, so a workspace's call goes without it and
     * meets what the store shows everyone.
     *
     * @return array<string, string>
     */
    private function authHeaders(string $origin, #[\SensitiveParameter] string $token): array
    {
        if ($token === '' && $this->connector !== null && PluginOperatorGate::isOperator()) {
            try {
                $token = $this->connector->accessTokenFor((string) parse_url($origin, PHP_URL_HOST)) ?? '';
            } catch (\Throwable $e) {
                error_log('[WhityStore] token unavailable: ' . $e->getMessage());
                $token = '';
            }
        }

        return $token !== '' ? ['Authorization' => 'Bearer ' . $token] : [];
    }

    /**
     * Validate that $storeUrl is a BARE https origin whose host is on the operator
     * allowlist — the single SSRF gate shared by install + browse. Rejecting any
     * path/query/fragment/userinfo and any non-443 port keeps the fetch on the
     * vetted host AND blocks aiming the server at other TCP ports of that host
     * (e.g. a co-located Redis).
     *
     * @return array{0: ?string, 1: ?Response} [normalized `https://host` origin, error-to-return]
     */
    private function resolveStoreOrigin(string $storeUrl): array
    {
        // Master switch FIRST (WC-feature-flags-audit): checked before the
        // allowlist itself, and before anything else in this method, so a
        // disabled instance never even evaluates the allowlist — mirrors
        // the document render routes' flag-first pattern.
        if (!$this->storeEnabled()) {
            return [null, Response::error(
                'Installing from a store is disabled on this instance.',
                403,
                ['code' => 'stores_off']
            )];
        }

        $allowed = $this->allowedHosts();
        if ($allowed === []) {
            return [null, Response::error(
                'Installing from a store is disabled (no trusted store hosts are configured).',
                403,
                ['code' => 'no_stores']
            )];
        }

        $parts = parse_url($storeUrl);
        if (!is_array($parts)) {
            return [null, Response::error('The store URL is malformed.', 422, ['code' => 'store_address_wrong'])];
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $port = $parts['port'] ?? null;
        $path = (string) ($parts['path'] ?? '');
        if ($scheme !== 'https' || $host === '' || !in_array($host, $allowed, true)) {
            return [null, Response::error('The store host is not in the trusted allowlist.', 403, ['code' => 'store_not_trusted'])];
        }
        if (($port !== null && $port !== 443)
            || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])
            || ($path !== '' && $path !== '/')
        ) {
            return [null, Response::error('The store URL must be a bare https origin (no path, query, port or credentials).', 422, ['code' => 'store_address_wrong'])];
        }

        return ['https://' . $host, null];
    }

    /**
     * The operator master switch (WC-feature-flags-audit): read fresh per
     * request, like {@see SsoAuthHandler::ssoEnabled()}. Default 'true' — see
     * {@see SettingsRegistry::PLUGINS_STORE_ENABLED} for why the default is
     * opt-out rather than opt-in.
     */
    private function storeEnabled(): bool
    {
        return ($this->settings->getGlobal()[SettingsRegistry::PLUGINS_STORE_ENABLED] ?? 'true') === 'true';
    }

    /**
     * @return list<string> Lower-cased trusted store hosts (empty ⇒ feature off).
     */
    private function allowedHosts(): array
    {
        $raw = (string) ($this->settings->getGlobal()[SettingsRegistry::PLUGINS_STORE_ALLOWED_HOSTS] ?? '');
        $hosts = array_map(
            static fn (string $h): string => strtolower(trim($h)),
            explode(',', $raw),
        );

        return array_values(array_filter($hosts, static fn (string $h): bool => $h !== ''));
    }
}
