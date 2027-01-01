<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Auth\RoleChecker;
use Whity\Core\Branding\MenuStyle;
use Whity\Core\Mail\MailerFactory;
use Whity\Core\Navigation\HiddenNavIds;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\i18n\SchemaLabels;
use Whity\Core\i18n\ServerLabels;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\SettingWhy;
use Whity\Core\Settings\SettingsValidationException;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;

/**
 * Website Settings API handler (Website Settings feature).
 *
 * Exposes the global + per-tenant website settings as an RBAC-protected,
 * tenant-scoped surface:
 *  - GET   /api/v1/settings        (settings:read)   — the caller tenant's
 *        effective values, the registry shape, and which keys are overridden.
 *  - PATCH /api/v1/settings        (settings:write)  — upsert the CURRENT
 *        tenant's overrides; a null/empty value clears an override.
 *  - GET   /api/v1/settings/global (settings:manage) — the global defaults.
 *  - PATCH /api/v1/settings/global (settings:manage) — upsert global defaults.
 *
 * API-layer separation: this handler issues NO SQL — every read/write goes
 * through {@see SettingsService} and its repositories, which carry the explicit
 * `tenant_id` predicate for the tenant-owned `tenant_settings` table. The
 * tenant always comes from {@see TenantContext}, never from the request body, so
 * a caller can only ever edit ITS OWN tenant's overrides.
 *
 * Plugin-declared keys (#713 item 1)
 * ----------------------------------
 * Every read and write here goes through {@see \Whity\Core\Settings\SettingsCatalog}
 * — the union of core's static registry and whatever the loaded plugins
 * declared — rather than the core registry alone. A plugin key that opted in
 * with `admin => true` therefore appears in the same `registry` descriptor list
 * and the same `effective`/`global` value maps as `site_name`, with the same
 * type, default and validation. That is the point: one settings store, one
 * catalogue, one screen.
 *
 * A plugin key that did NOT opt in is absent from BOTH the read and the write
 * surface, and the two must stay in lockstep. A key that is writable here but
 * invisible here would be exactly the failure this whole change removes — a
 * value you can set and cannot see. These endpoints are gated on the core
 * `settings:read`/`write`/`manage` permissions, which are not the same
 * population as the holders of a plugin's own permissions, so publication is the
 * plugin's decision to make and not the installer's.
 *
 * The route-level guard ({@see \Whity\Http\RbacMiddleware}) enforces the
 * required permission; this handler RE-checks it against the authoritative
 * {@see RoleChecker} as defence in depth, so the endpoint stays safe even if it
 * were ever mounted without the route gate. Failures use the uniform
 * `{ error, details? }` envelope ({@see Response::error()}); raw exceptions are
 * never leaked and validation failures return 422 with per-field details.
 *
 * Holds no request state — safe for a FrankenPHP worker.
 */
final class SettingsApiHandler
{
    private SettingsService $settings;
    private RoleChecker $roleChecker;

    /**
     * @param ServerLabels $labels Serving-time translator for the tab names (#1044).
     *        REQUIRED rather than optional: an optional one silently served English
     *        from `public/index.php` once already, with every check green.
     */
    public function __construct(
        SettingsService $settings,
        RoleChecker $roleChecker,
        ServerLabels $labels,
        // WHIT-1168: checks that turning password sign-in off leaves a way in.
        private readonly ?\PDO $pdo = null,
        // WHIT-1308: switches whose every change is in the audit log.
        private readonly ?\Whity\Core\Audit\AuditLoggerInterface $audit = null,
        /** @var array<string, \Closure(int): bool> what a tab's `visibleIf` asks about the workspace; one nobody answers stays hidden */
        private readonly array $tabConditions = [],
        // WHIT-2114: a plugin answers before its own setting changes.
        private readonly ?\Whity\Core\Settings\SettingsGuards $guards = null,
    ) {
        $this->settings = $settings;
        $this->roleChecker = $roleChecker;
        $this->labels = $labels;
    }

    /**
     * The settings console's tab bar, in display order. Each tab optionally
     * declares `requiredPermission` and/or `systemTenantOnly` — mirrors
     * {@see NavigationApiHandler}'s item-gate shape so the same client-side
     * filtering mental model applies, but this is a small, FIXED, core-only
     * list (not hook/plugin-extensible like the sidebar), so it lives here
     * rather than behind the `navigation.register` hook.
     *
     * @var list<array{id: string, href: string, label: string, requiredPermission?: string, orPermission?: string|list<string>, requiredRole?: string, systemTenantOnly?: bool, workspaceOnly?: bool}>
     */
    /**
     * Key prefix for a tab's name. The id completes it.
     *
     * @i18n-keys admin
     *   settings.tab.general = General
     *   settings.tab.branding = Branding
     *   settings.tab.looks = Compare looks
     *   settings.tab.owners = Owners
     *   settings.tab.signup = Sign-up
     *   settings.tab.customer_signup = Sign-up
     *   settings.tab.customer_area = Customer area
     *   settings.tab.splash_screens = Splash screens
     *   settings.tab.private_chats = Private chats
     *   settings.tab.desktop = Desktop app
     *   settings.tab.sso = Single sign-on
     *   settings.tab.email = Email
     *   settings.tab.email_domains = Email domains
     *   settings.tab.public_forms = Public forms
     *   settings.tab.connections = Connections
     *   settings.tab.data_feed = Connect a tool
     *   settings.tab.printers = Printers
     *   settings.tab.messages = Chat
     *   settings.tab.storage = Storage
     *   settings.tab.feature_flags = Feature flags
     *   settings.tab.security = Security
     *   settings.tab.error_tracking = Error tracking
     *   settings.tab.ai_models = AI models
     */
    private ServerLabels $labels;

    private const LABEL_KEY_PREFIX = 'settings.tab.';

    /**
     * Keys a tenant write needs a further permission for, besides
     * settings:write. The default document themes are chosen by whoever
     * manages the workspace's themes (DOCUMENT-THEMES.md 5, editor M4d).
     *
     * @var array<string, string>
     */
    private const KEY_PERMISSIONS = [
        SettingsRegistry::DOCUMENTS_THEME => CorePermissions::DOCUMENTS_THEMES,
        SettingsRegistry::DOCUMENTS_THEME_BY_KIND => CorePermissions::DOCUMENTS_THEMES,
    ];

    /**
     * Global switches whose every change is audited: the action when it goes on,
     * and when it goes off (anything but 'true' is off).
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const AUDITED_SWITCHES = [
        // WHIT-1308 (#2189): letting unsigned store code onto the server is the operator's
        // call, and a temporary one; who turned it on or off, and when, is kept.
        SettingsRegistry::PLUGINS_STORE_ALLOW_UNSIGNED => ['plugin.store_unsigned.turned_on', 'plugin.store_unsigned.turned_off'],
    ];

    /**
     * Keys this PATCH never writes, with the route that does: their values
     * are checked against other data on the way in (a slot binding must name
     * a published template that fits the slot, WHIT-742), which a plain
     * settings write would skip.
     *
     * @var array<string, string>
     */
    private const WRITTEN_ELSEWHERE = [
        SettingsRegistry::DOCUMENTS_SLOT_BINDINGS => 'PUT /api/v1/document-template-slots/{key}',
        SettingsRegistry::DOCUMENTS_BACKGROUND_ISSUING => 'PUT /api/v1/document-background-issuing/{plugin}',
    ];

    /**
     * The catalogue key for a tab.
     *
     * The id is the slug, with one adjustment: three ids are hyphenated
     * (`email-domains`) and a translation key may not be — segments are
     * `[a-z][a-zA-Z0-9_]*`. Underscored here rather than renaming the tabs,
     * because the id is in URLs and in every client that filters on it.
     */
    private static function labelKey(string $id): string
    {
        return self::LABEL_KEY_PREFIX . str_replace('-', '_', $id);
    }

    private const TABS = [
        ['id' => 'general', 'href' => '/admin/settings', 'label' => 'General', 'requiredPermission' => CorePermissions::SETTINGS_READ],
        ['id' => 'branding', 'href' => '/admin/settings/branding', 'label' => 'Branding', 'requiredPermission' => CorePermissions::SETTINGS_READ],
        // WHIT-1170: who owns the workspace, and handing it over. The system
        // workspace has no owners. Owners hold admin roles, so settings:read
        // shows it to them; the page itself checks who may act.
        ['id' => 'owners', 'href' => '/admin/settings/owners', 'label' => 'Owners', 'requiredPermission' => CorePermissions::SETTINGS_READ, 'workspaceOnly' => true],
        ['id' => 'signup', 'href' => '/admin/settings/signup', 'label' => 'Sign-up', 'requiredPermission' => CorePermissions::SETTINGS_MANAGE, 'systemTenantOnly' => true],
        // WHIT-915: a workspace's own customer sign-up. The platform's sign-up
        // above is the operator's and system-tenant only; this one is every other
        // workspace's, so the two never show together.
        ['id' => 'customer-signup', 'href' => '/admin/settings/customer-signup', 'label' => 'Sign-up', 'requiredPermission' => CorePermissions::SIGNUP_MANAGE, 'workspaceOnly' => true],
        // WHIT-1416: the workspace's customer area at /@handle (design section 41, CA.22).
        ['id' => 'customer-area', 'href' => '/admin/settings/customer-area', 'label' => 'Customer area', 'requiredPermission' => CorePermissions::SETTINGS_READ, 'workspaceOnly' => true],
        // WHIT-1804: splash screens after sign-in. In the system workspace, the operator's for all.
        ['id' => 'splash-screens', 'href' => '/admin/settings/splash-screens', 'label' => 'Splash screens', 'requiredPermission' => CorePermissions::SPLASH_MANAGE],
        // WHIT-1745: private chats. Only where a plugin supplies a list of people for them.
        ['id' => 'private-chats', 'href' => '/admin/settings/private-chats', 'label' => 'Private chats', 'requiredPermission' => CorePermissions::SETTINGS_WRITE, 'workspaceOnly' => true, 'visibleIf' => 'private-chats-possible'],
        // WHIT-1699: where each desktop module starts on people's computers.
        ['id' => 'desktop', 'href' => '/admin/settings/desktop', 'label' => 'Desktop app', 'requiredPermission' => CorePermissions::SETTINGS_READ, 'workspaceOnly' => true],
        ['id' => 'sso', 'href' => '/admin/settings/sso', 'label' => 'Single sign-on', 'requiredPermission' => CorePermissions::AUTH_PROVIDERS_MANAGE],
        ['id' => 'email', 'href' => '/admin/settings/email', 'label' => 'Email', 'requiredPermission' => CorePermissions::SETTINGS_MANAGE, 'systemTenantOnly' => true],
        // Email-domain policy (WC-ac35b6cf): follows the route's own permission,
        // so a deployment with a renamed administrative role still sees it.
        ['id' => 'public-forms', 'href' => '/admin/settings/public-forms', 'label' => 'Public forms', 'requiredPermission' => CorePermissions::PUBLIC_FORM_KEYS_MANAGE],
        // Settings › Connections (WHIT-1497, design section 46 §9): API keys, and the
        // way to Connect a tool below, which keeps a row of its own only for people
        // who cannot open this one.
        ['id' => 'connections', 'href' => '/admin/settings/connections', 'label' => 'Connections', 'requiredPermission' => CorePermissions::API_KEYS_USE, 'orPermission' => [CorePermissions::WEBHOOKS_MANAGE, CorePermissions::CONNECTIONS_MANAGE], 'workspaceOnly' => true],
        // Settings › Printers (WHIT-2155): the computers that print for Whity.
        ['id' => 'printers', 'href' => '/admin/settings/printers', 'label' => 'Printers', 'requiredPermission' => CorePermissions::PRINTERS_MANAGE, 'workspaceOnly' => true],
        // Settings › Connect a tool (WHIT-1470, design section 43 §7.1): feed keys
        // for Power BI, Excel and other reporting tools.
        ['id' => 'data-feed', 'href' => '/admin/settings/data-feed', 'label' => 'Connect a tool', 'requiredPermission' => CorePermissions::FEED_USE, 'workspaceOnly' => true],
        // Settings › Chat (design 3.5, UC.4, UC.12; was Messages, ADR 0016): web chat,
        // where email replies come back, the workspace's bots, and who it blocked.
        ['id' => 'messages', 'href' => '/admin/settings/messages', 'label' => 'Chat', 'requiredPermission' => CorePermissions::MESSAGES_MANAGE, 'workspaceOnly' => true],
        ['id' => 'email-domains', 'href' => '/admin/settings/email-domains', 'label' => 'Email domains', 'requiredPermission' => CorePermissions::EMAIL_DOMAINS_MANAGE],
        ['id' => 'storage', 'href' => '/admin/settings/storage', 'label' => 'Storage', 'requiredPermission' => CorePermissions::SETTINGS_MANAGE, 'systemTenantOnly' => true],
        // Feature Flags (WC-feature-flags-settings-page): a generic admin
        // surface over the registry's curated FEATURE_FLAG_KEYS boolean
        // settings (see SettingsRegistry::isFeatureFlag()). The underlying
        // data is global-only, so this mirrors Sign-up/Email/Storage's gate
        // exactly: settings:manage AND the system tenant only.
        ['id' => 'feature-flags', 'href' => '/admin/settings/feature-flags', 'label' => 'Feature flags', 'requiredPermission' => CorePermissions::SETTINGS_MANAGE, 'systemTenantOnly' => true],
        // WHIT-1819: only where there are two looks to compare.
        ['id' => 'looks', 'href' => '/admin/settings/looks', 'label' => 'Compare looks', 'requiredPermission' => CorePermissions::SETTINGS_MANAGE, 'systemTenantOnly' => true, 'visibleIf' => 'two-looks'],
        ['id' => 'security', 'href' => '/admin/settings/security', 'label' => 'Security', 'requiredPermission' => CorePermissions::SECURITY_MANAGE],
        // Error tracking (WC-error-tracking): operator-level observability —
        // the error_groups table is instance-wide, not tenant-scoped, and the
        // DSN is an instance credential. Same gate as Email/Storage:
        // settings:manage AND the system tenant only.
        ['id' => 'error-tracking', 'href' => '/admin/settings/error-tracking', 'label' => 'Error tracking', 'requiredPermission' => CorePermissions::SETTINGS_MANAGE, 'systemTenantOnly' => true],
        // AI models (WHIT-1631): Anthropic and Google keys. The system tenant sets
        // the operator's keys and whether workspaces share them; a workspace its own.
        ['id' => 'ai-models', 'href' => '/admin/settings/ai-models', 'label' => 'AI models', 'requiredPermission' => CorePermissions::SETTINGS_MANAGE],
    ];

    /**
     * GET /api/v1/settings/tabs — the settings console's tab bar, RBAC-filtered
     * server-side (WC-tabs-nav-be) so every tab's visibility rule lives in ONE
     * place instead of being re-derived by every settings page. No single
     * required permission gates this route (registered permission-free, like
     * {@see NavigationApiHandler}): a caller who holds ONLY
     * `auth_providers:manage` (and not `settings:read`) must still see the
     * Single sign-on tab, so the route itself only requires a real
     * authenticated caller, and each tab's own gate is checked individually.
     */
    public function tabs(Request $request): Response
    {
        $tenantId = TenantContext::getTenantId();
        if ($tenantId === null) {
            return Response::error('Tenant context is required', 403);
        }

        $actor = $request->user;
        $userId = is_object($actor) && isset($actor->profile_id) && is_int($actor->profile_id)
            ? $actor->profile_id
            : null;
        if ($userId === null) {
            return Response::error('Authentication required', 403);
        }

        // #2386: a Settings page the operator hid (`settings.<id>`) is not a tab.
        $hidden = HiddenNavIds::split(HiddenNavIds::all($this->settings))['settings'];
        $visible = array_values(array_filter(
            self::TABS,
            fn (array $tab): bool => !in_array($tab['id'], $hidden, true) && $this->tabVisibleTo($tab, $userId, $tenantId)
        ));

        $data = array_map(
            fn (array $tab): array => [
                'id' => $tab['id'],
                'href' => $tab['href'],
                // #1044. The id is already a stable slug, so the key derives from
                // it and a new tab arrives carrying its own — no annotation on the
                // declaration, unlike the schema-driven screens where there is
                // often no identifier to derive from.
                'label' => $this->labels->label(
                    SchemaLabels::CORE_DOMAIN,
                    self::labelKey($tab['id']),
                    $tab['label']
                ),
            ],
            $visible
        );

        return Response::json(['data' => $data], 200);
    }

    /**
     * Whether the caller satisfies a tab's declared gate(s). Mirrors
     * {@see NavigationApiHandler::isVisibleTo()}'s ALL-gates-must-pass model.
     *
     * @param array{id: string, href: string, label: string, requiredPermission?: string, orPermission?: string|list<string>, requiredRole?: string, systemTenantOnly?: bool, workspaceOnly?: bool, visibleIf?: string} $tab
     */
    private function tabVisibleTo(array $tab, int $userId, int $tenantId): bool
    {
        // One of these is enough: a page can hold parts with permissions of their own.
        $either = array_filter([$tab['requiredPermission'] ?? '', ...(array) ($tab['orPermission'] ?? [])]);
        $holds = fn (string $permission): bool => \Whity\Mcp\Auth\McpCallerScope::permits(\Whity\Mcp\Auth\McpCallerScope::active(), $permission, true)
            && $this->roleChecker->hasPermissionForProfile($userId, $permission, $tenantId);
        if ($either !== [] && array_filter($either, $holds) === []) {
            return false;
        }

        $requiredRole = $tab['requiredRole'] ?? null;
        if (is_string($requiredRole) && $requiredRole !== ''
            && !$this->roleChecker->hasRoleForProfile($userId, $requiredRole, $tenantId)) {
            return false;
        }

        if (($tab['systemTenantOnly'] ?? false) === true && $tenantId !== SettingsService::SYSTEM_TENANT_ID) {
            return false;
        }

        if (($tab['workspaceOnly'] ?? false) === true && $tenantId === SettingsService::SYSTEM_TENANT_ID) {
            return false;
        }

        $condition = $tab['visibleIf'] ?? null;

        return $condition === null || (isset($this->tabConditions[$condition]) && ($this->tabConditions[$condition])($tenantId));
    }

    /**
     * GET /api/v1/settings — the caller tenant's effective settings.
     */
    public function get(Request $request): Response
    {
        $context = $this->authorize($request, CorePermissions::SETTINGS_READ);
        if ($context instanceof Response) {
            return $context;
        }
        ['tenantId' => $tenantId] = $context;

        try {
            // Per-tenant surface: text keys MINUS global-only governance keys
            // (those are operator-level, edited on /settings/global only, WC-696206d8).
            $catalog = $this->settings->catalog();
            $textKeys = array_flip($catalog->tenantTextKeys());
            $allEffective = $this->settings->effective($tenantId);
            $allOverridden = $this->settings->overriddenKeys($tenantId);

            return Response::json([
                'data' => [
                    // Asset-kind keys are excluded from the settings API surface:
                    // they are managed via the branding endpoints. Only text-kind
                    // keys are visible here (WC-233).
                    'effective' => array_intersect_key($allEffective, $textKeys),
                    'registry' => $catalog->describeTenantText(),
                    'overridden' => array_values(array_filter(
                        $allOverridden,
                        static fn (string $k): bool => isset($textKeys[$k])
                    )),
                    // WC-224: whether THIS caller's tenant has a per-tenant override
                    // layer. The system tenant (0) has globals only — it can never
                    // persist a per-tenant override — so the client must hide the
                    // editable tenant form and point the user at Global defaults
                    // instead of letting a write 422 (writeTenant rejects tenant 0).
                    'tenant_overridable' => $tenantId !== SettingsService::SYSTEM_TENANT_ID,
                ],
            ], 200);
        } catch (\Throwable $e) {
            error_log('[SettingsApiHandler] get failed: ' . $e->getMessage());
            return Response::error('Failed to fetch settings', 500);
        }
    }

    /**
     * PATCH /api/v1/settings — upsert the current tenant's overrides.
     *
     * Body: `{ "settings": { "<key>": <value|null>, ... } }`. A null or empty
     * value clears the override (falls back to global/default).
     */
    public function patch(Request $request): Response
    {
        $context = $this->authorize($request, CorePermissions::SETTINGS_WRITE);
        if ($context instanceof Response) {
            return $context;
        }
        ['tenantId' => $tenantId, 'userId' => $userId] = $context;

        // Some keys belong to a capability of their own as well as
        // settings:write: the workspace's default document themes are set by
        // whoever manages its themes (documents:themes, editor M4d).
        $settings = JsonBody::parsed($request)['settings'] ?? null;
        $elsewhere = self::writtenElsewhere($settings);
        if ($elsewhere !== null) {
            return $elsewhere;
        }
        foreach (is_array($settings) ? array_keys($settings) : [] as $key) {
            $required = self::KEY_PERMISSIONS[$key] ?? null;
            if ($required !== null
                && (!\Whity\Mcp\Auth\McpCallerScope::permits($request->user, $required, false)
                    || !$this->roleChecker->hasPermissionForProfile($userId, $required, $tenantId))) {
                return Response::error('Insufficient permissions', 403, ['required' => $required, 'setting' => $key]);
            }
        }

        // SK.4 (WHIT-2332): refused, not stored where nobody would see it work.
        $menu = is_array($settings) ? ($settings[SettingsRegistry::BRANDING_MENU_STYLE] ?? '') : '';
        if ($menu !== '' && !MenuStyle::choice($this->settings, $tenantId)['allowed']) {
            return Response::error('Validation failed', 422, SettingWhy::details([
                SettingsRegistry::BRANDING_MENU_STYLE => 'Whoever runs this installation chooses the menu for every workspace.',
            ]));
        }

        $before = $this->settings->effective($tenantId);
        $response = $this->applyWrites(
            $request,
            fn (string $key, ?string $value): null => $this->writeTenant($tenantId, $key, $value),
            fn (int $tenantIdInner): array => array_intersect_key(
                $this->settings->effective($tenantIdInner),
                array_flip($this->settings->catalog()->tenantTextKeys())
            ),
            $tenantId,
            // Per-tenant path: reject global-only governance keys (managed globally).
            allowGlobalOnly: false
        );
        if ($response->getStatusCode() === 200) {
            $this->auditChanges($tenantId, $before, $this->settings->effective($tenantId));
        }

        return $response;
    }

    /**
     * One row for each saved change of settings, with each key's old and new
     * value (READINESS CO-7): sign-in policy, mail, plugins and every other
     * switch. Secrets are never settings (SMTP and provider secrets are kept
     * apart), and a value is cut short so a long text can't swell the trail.
     * The switches with their own action are left to it.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    private function auditChanges(int $tenantId, array $before, array $after): void
    {
        $changes = [];
        foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $key) {
            $key = (string) $key;
            if (isset(self::AUDITED_SWITCHES[$key])) {
                continue;
            }
            $from = $before[$key] ?? null;
            $to = $after[$key] ?? null;
            if ($from === $to) {
                continue;
            }
            // A key that names a secret is recorded as changed, never with values.
            $changes[] = preg_match('/secret|password|token|encrypted|credential/i', $key) === 1
                ? ['key' => $key, 'changed' => true]
                : ['key' => $key, 'from' => self::auditValue($from), 'to' => self::auditValue($to)];
        }
        if ($changes === []) {
            return;
        }
        $this->audit?->record('settings.changed', [
            'tenant_id'   => $tenantId,
            'target_type' => 'setting',
            'metadata'    => ['changes' => $changes],
        ]);
    }

    private static function auditValue(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $text = is_scalar($value) ? (string) $value : (string) json_encode($value);

        return mb_strlen($text) > 200 ? mb_substr($text, 0, 200) . '…' : $text;
    }

    /** A 422 naming the route for a key this PATCH doesn't write, or null. */
    private static function writtenElsewhere(mixed $settings): ?Response
    {
        foreach (is_array($settings) ? array_keys($settings) : [] as $key) {
            $route = self::WRITTEN_ELSEWHERE[$key] ?? null;
            if ($route !== null) {
                return Response::error("{$key} is set with {$route}", 422, ['setting' => $key, 'route' => $route]);
            }
        }

        return null;
    }

    /**
     * GET /api/v1/settings/global — the global defaults.
     */
    public function getGlobal(Request $request): Response
    {
        $context = $this->authorize($request, CorePermissions::SETTINGS_MANAGE, systemTenantOnly: true);
        if ($context instanceof Response) {
            return $context;
        }

        try {
            $catalog = $this->settings->catalog();
            $textKeys = array_flip($catalog->textKeys());
            $allGlobal = $this->settings->getGlobal();

            return Response::json([
                'data' => [
                    // Asset-kind keys excluded from the settings API surface (WC-233).
                    'global' => array_intersect_key($allGlobal, $textKeys),
                    'registry' => $catalog->describeText(),
                ],
            ], 200);
        } catch (\Throwable $e) {
            error_log('[SettingsApiHandler] getGlobal failed: ' . $e->getMessage());
            return Response::error('Failed to fetch global settings', 500);
        }
    }

    /**
     * PATCH /api/v1/settings/global — upsert the global defaults.
     *
     * Body: `{ "settings": { "<key>": <value|null>, ... } }`. A null value
     * clears the global default (falls back to the registry default).
     *
     * `mail_password_cleared: true` in the answer: the mail server moved, so its
     * password has to be entered again.
     */
    public function patchGlobal(Request $request): Response
    {
        $context = $this->authorize($request, CorePermissions::SETTINGS_MANAGE, systemTenantOnly: true);
        if ($context instanceof Response) {
            return $context;
        }
        $elsewhere = self::writtenElsewhere(JsonBody::parsed($request)['settings'] ?? null);
        if ($elsewhere !== null) {
            return $elsewhere;
        }

        // WHIT-1168: never let the switch lock everybody, or its operator, out.
        $written = JsonBody::parsed($request)['settings'] ?? null;
        $wanted = is_array($written) ? ($written[\Whity\Core\Identity\PasswordSignIn::SETTING] ?? null) : null;
        if ($this->pdo !== null && ($wanted === false || $wanted === 'false')) {
            $problem = \Whity\Core\Identity\PasswordSignIn::cannotTurnOff($this->pdo, $context['userId']);
            if ($problem !== null) {
                return Response::error($problem, 422, SettingWhy::details([\Whity\Core\Identity\PasswordSignIn::SETTING => $problem]));
            }
        }

        $before = $this->switchStates();
        $globalsBefore = $this->settings->getGlobal();
        $hadMailPassword = $this->hasMailPassword();
        $view = fn (): array => array_intersect_key(
            $this->settings->getGlobal(),
            array_flip($this->settings->catalog()->textKeys())
        );
        $response = $this->applyWrites(
            $request,
            fn (string $key, ?string $value): null => $this->writeGlobal($key, $value),
            $view,
            deployment: true
        );
        if ($response->getStatusCode() === 200) {
            $this->auditChanges(0, $globalsBefore, $this->settings->getGlobal());
            foreach ($this->switchStates() as $key => $on) {
                if ($on !== $before[$key]) {
                    $this->audit?->record(self::AUDITED_SWITCHES[$key][$on ? 0 : 1], [
                        'tenant_id' => 0,
                        'target_type' => 'setting',
                        'metadata' => ['key' => $key, 'enabled' => $on],
                    ]);
                }
            }
            if ($hadMailPassword && !$this->hasMailPassword()) {
                return Response::json(['data' => $view(), 'mail_password_cleared' => true], 200);
            }
        }

        return $response;
    }

    private function hasMailPassword(): bool
    {
        return ($this->settings->storedGlobals()[MailerFactory::SMTP_PASSWORD_SETTING_KEY] ?? '') !== '';
    }

    /** @return array<string, bool> Each audited switch, on or off right now. */
    private function switchStates(): array
    {
        $globals = $this->settings->getGlobal();
        $states = [];
        foreach (array_keys(self::AUDITED_SWITCHES) as $key) {
            $states[$key] = ($globals[$key] ?? 'false') === 'true';
        }

        return $states;
    }

    /**
     * Shared write path for both PATCH endpoints: parse the `settings` map,
     * apply each key through $writer (registry-validated), and return the
     * recomputed view on success or a 422 with per-field details on the first
     * validation failure.
     *
     * @param Request                     $request The incoming request.
     * @param callable(string,?string):void $writer Persists one (key, value); null clears.
     * @param callable(int):array<string,string> $recompute Recomputes the response view.
     * @param int                         $tenantId Tenant for the recompute (0 for global).
     */
    private function applyWrites(
        Request $request,
        callable $writer,
        callable $recompute,
        int $tenantId = 0,
        bool $allowGlobalOnly = true,
        bool $deployment = false
    ): Response {
        $catalog = $this->settings->catalog();
        $body = JsonBody::parsed($request);
        $settings = $body['settings'] ?? null;

        if (!is_array($settings) || $settings === [] || array_is_list($settings)) {
            return Response::error(
                'Request body must include a non-empty "settings" object',
                400
            );
        }

        // Normalise + validate the WHOLE payload first so a partial write never
        // happens: any unknown key or invalid value rejects the entire request.
        $normalised = [];
        $details = [];
        foreach ($settings as $key => $value) {
            if (!is_string($key)) {
                $details['_'] = 'Setting keys must be strings.';
                continue;
            }
            if (!$catalog->isKnown($key)) {
                $details[$key] = "Unknown setting key: {$key}";
                continue;
            }
            // A plugin key that did not opt in with `admin => true` is stored,
            // resolved and validated exactly like any other — it is simply not
            // managed HERE. These endpoints are gated on the core `settings:*`
            // permissions, so accepting a write for an unpublished key would
            // hand a plugin's configuration to a population the plugin never
            // agreed to; the declaring plugin manages it on its own RBAC-gated
            // surface. Refused rather than silently written, so the caller
            // learns which surface owns the key instead of watching a write
            // vanish from a screen that never showed it.
            // A core key with its own screen (customer sign-up's starting role
            // must be customer-safe, which only that screen checks).
            if ($catalog->isCoreKey($key) && !$catalog->isAdminVisible($key)) {
                $details[$key] = "{$key} is managed on its own settings screen, not on the settings API.";
                continue;
            }
            if (!$catalog->isCoreKey($key) && !$catalog->isAdminVisible($key)) {
                $details[$key] = "{$key} is declared by the '"
                    . (string) $catalog->sourceOf($key)
                    . "' plugin and is not published on the settings API; "
                    . 'the declaring plugin manages it.';
                continue;
            }
            if (!$allowGlobalOnly && $catalog->isGlobalOnly($key)) {
                // Governance key submitted on the per-tenant surface — reject
                // rather than silently write an inert per-tenant override.
                $details[$key] = "{$key} is a global instance setting and cannot be set per-tenant.";
                continue;
            }

            // null or empty-string clears the override/default.
            if ($value === null || $value === '') {
                $normalised[$key] = null;
                continue;
            }
            if (!is_scalar($value)) {
                $details[$key] = 'Value must be a string (or null/empty to clear).';
                continue;
            }

            $stringValue = (string) $value;
            $reason = $catalog->validate($key, $stringValue);
            if ($reason !== null) {
                $details[$key] = $reason;
                continue;
            }
            $normalised[$key] = $stringValue;
        }

        if ($details !== []) {
            return Response::error('Validation failed', 422, SettingWhy::details($details));
        }

        $asked = $this->askPlugins($request, $body, $normalised, $tenantId, $deployment);
        if ($asked !== null) {
            return $asked;
        }

        try {
            foreach ($normalised as $key => $value) {
                $writer($key, $value);
            }

            return Response::json(['data' => $recompute($tenantId)], 200);
        } catch (SettingsValidationException $e) {
            // Defence in depth: the registry already validated above, but the
            // service revalidates — surface it as a clean 422, never the raw text.
            return Response::error('Validation failed', 422, SettingWhy::details([$e->settingKey() => $e->reason()]));
        } catch (\Throwable $e) {
            error_log('[SettingsApiHandler] write failed: ' . $e->getMessage());
            return Response::error('Failed to update settings', 500);
        }
    }

    /**
     * Ask each changed plugin key's own plugin before anything is written
     * (WHIT-2114): the settings screen, API scripts and AI apps all come here.
     *
     * - Any refusal stops the whole request (409, the plugin's words by key).
     * - A plugin that throws or is too slow counts as no answer and stops it too,
     *   unless the platform operator sends `override_unanswered: true`.
     * - A warning needs the key in the body's `confirm` list; until then the
     *   answer is 409 with `confirm_needed`, and the caller asks the person.
     *
     * Core only asks: it never changes a plugin's stored data.
     *
     * @param array<string, mixed>        $body       The parsed request body.
     * @param array<string, string|null>  $normalised Validated writes, null clears.
     * @param int                         $tenantId   The workspace, or 0 for the deployment's own values.
     */
    private function askPlugins(Request $request, array $body, array $normalised, int $tenantId, bool $deployment): ?Response
    {
        // Only the deployment's own route asks about the deployment's value. A
        // workspace route in the system tenant (id 0) has no values of its own:
        // its write is refused below, so nothing is asked for it.
        if ($this->guards === null || (!$deployment && $tenantId === SettingsService::SYSTEM_TENANT_ID)) {
            return null;
        }
        $catalog = $this->settings->catalog();
        // Compare the value in effect, not the stored one: a workspace that
        // clears its value follows the deployment's (or the default), and a
        // value that ends up the same as now is not a change.
        $current = $this->settings->effective($tenantId);
        $fallback = $tenantId === 0 ? null : $this->settings->effective(0);
        $changes = [];
        foreach ($normalised as $key => $value) {
            if ($catalog->isCoreKey($key)) {
                continue;
            }
            $after = $value === null ? null : $catalog->normalize($key, $value);
            $before = $current[$key] ?? $catalog->defaultFor($key);
            $inEffect = $after ?? ($fallback[$key] ?? $catalog->defaultFor($key));
            if ($inEffect === $before) {
                continue;
            }
            $changes[$key] = [$before, $after, $inEffect];
        }
        if ($changes === []) {
            return null;
        }

        $answers = $this->guards->ask(
            $catalog,
            $deployment ? null : $tenantId,
            $changes,
            // The signed-in profile, the same one authorize() checked.
            is_object($request->user) && is_int($request->user->profile_id ?? null) ? $request->user->profile_id : null,
            $this->labels->languageCode(),
        );
        if ($answers['refused'] !== []) {
            return Response::error('This change was not saved.', 409, $answers['refused']);
        }
        // Only a person confirms, or saves without an answer: from an AI app
        // (also when a person approved its request on the Approvals page: the
        // saved request runs as the AI app) or an API key, `confirm` and
        // `override_unanswered` are ignored.
        if (self::isAgent($request)) {
            $stopped = $answers['unanswered'] + $answers['warnings'];
            if ($stopped !== []) {
                return Response::json([
                    'error' => self::PERSON_MUST,
                    'details' => $stopped,
                ], 409);
            }

            return null;
        }
        if ($answers['unanswered'] !== []
            && !(($body['override_unanswered'] ?? false) === true && \Whity\Core\Plugin\PluginOperatorGate::isOperator())) {
            return Response::error('This change could not be checked, so it was not saved.', 409, $answers['unanswered']);
        }
        $confirmed = is_array($body['confirm'] ?? null) ? array_filter($body['confirm'], 'is_string') : [];
        $needed = [];
        foreach ($answers['warnings'] as $key => $message) {
            if (!in_array($key, $confirmed, true)) {
                $needed[] = ['key' => $key, 'message' => $message];
            }
        }
        if ($needed !== []) {
            return Response::json([
                'error' => 'Confirm this change first.',
                'confirm_needed' => $needed,
            ], 409);
        }

        return null;
    }

    /** What an AI app is told when a plugin's warning, or no answer, stops its change. */
    public const PERSON_MUST = 'A person must make this change on the settings page: it needs to be confirmed there.';
    // Sent with an AI app's or an API key's request; the plugin's words follow under `details`.

    private static function isAgent(Request $request): bool
    {
        $user = $request->user;

        // An API key is a script, not a person: it cannot confirm either. No
        // key scope reaches settings today (ApiKeyScopes); this holds if one
        // ever does. Nothing of Whity's own saves settings with a key.
        return \Whity\Mcp\Auth\McpCallerScope::active() !== null || $request->isAgent()
            || \Whity\Core\ApiKeys\ActiveApiKey::current() !== null
            || (is_object($user) && (($user->type ?? null) === 'mcp'
                || ($user->principal_kind ?? null) === \Whity\Mcp\Auth\McpPrincipal::KIND_AGENT));
    }

    /**
     * Persist one per-tenant override (helper kept for a precise callable type).
     */
    private function writeTenant(int $tenantId, string $key, ?string $value): null
    {
        $this->settings->setTenant($tenantId, $key, $value);
        return null;
    }

    /**
     * Persist one global default (helper kept for a precise callable type).
     */
    private function writeGlobal(string $key, ?string $value): null
    {
        $this->settings->setGlobal($key, $value);
        return null;
    }

    /**
     * Resolve the tenant + acting user and re-assert the required permission.
     *
     * @param Request $request    The incoming request.
     * @param string  $permission The required `resource:action` permission.
     * @return array{tenantId: int, userId: int}|Response The context, or an error
     *         Response (403) when the tenant is unresolved or the permission is
     *         not held.
     */
    private function authorize(Request $request, string $permission, bool $systemTenantOnly = false): array|Response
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
            || !\Whity\Mcp\Auth\McpCallerScope::permits($request->user, $permission, strtoupper($request->getMethod()) === 'GET')
            || !$this->roleChecker->hasPermissionForProfile($userId, $permission, $tenantId)) {
            return Response::error('Insufficient permissions', 403, ['required' => $permission]);
        }

        // Global (platform-wide) settings are a SYSTEM-TENANT resource: they
        // affect the whole install / every tenant. A regular tenant's admin holds
        // settings:manage within its OWN tenant, but that must NEVER reach the
        // global defaults — otherwise any self-service-registered tenant owner
        // could edit platform settings (cross-tenant escalation, WC-235). The
        // permission is necessary but not sufficient: the caller must also be
        // acting in the system tenant (id 0).
        if ($systemTenantOnly && $tenantId !== SettingsService::SYSTEM_TENANT_ID) {
            return Response::error('Global settings are managed by the system tenant only', 403, ['code' => 'operator_only']);
        }

        return ['tenantId' => $tenantId, 'userId' => $userId];
    }
}
