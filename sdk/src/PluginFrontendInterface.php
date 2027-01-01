<?php

declare(strict_types=1);

namespace Whity\Sdk;

/**
 * Optional frontend feature declaration for plugins (SDK v1.2; `'embed'`
 * screens and multipart `action` file fields added in SDK v1.13, #246/#247).
 *
 * A plugin MAY implement this interface — in addition to
 * {@see PluginInterface} — to describe the admin-UI screens it contributes.
 * Like {@see PluginRequirementsInterface}, it is a sibling capability
 * interface: PluginInterface itself stays backend-only and plugins that do
 * not implement this load exactly as before.
 *
 * Descriptors are UI METADATA ONLY — they grant NOTHING. Data access is
 * always enforced by the route-level RBAC of the underlying API routes
 * (`requiredRole` / `requiredPermission` on the plugin's route declarations);
 * the host additionally filters the descriptor listing per caller server-side
 * (`GET /api/frontend/features` only returns descriptors whose
 * `requiredPermission` the caller actually holds).
 *
 * Descriptor shape
 * ----------------
 * Each entry of the returned list is an associative array:
 *
 * - `id` (string, REQUIRED): unique kebab-case slug matching
 *   `/^[a-z][a-z0-9-]*$/`. Ids are unique across ALL plugins; when two
 *   plugins claim the same id the host keeps the first (discovery order),
 *   drops the duplicate, and logs a warning.
 * - `label` (string, REQUIRED, non-empty): human-readable menu/screen title.
 * - `screen` (string, REQUIRED): one of
 *   - `'crud'` — the host renders a schema-driven list/create/edit/delete
 *     screen over the declared `resource`;
 *   - `'action'` — the host renders a generic form (declared by `action.fields`)
 *     that submits a JSON body to the plugin's `action.{method,path}` route and
 *     either downloads a returned file (response carries `Content-Disposition`)
 *     or shows the returned JSON report — for upload/transform/run-style tools
 *     that are not CRUD resources, with zero per-app frontend code;
 *   - `'custom'` — the host application must register a bespoke component for
 *     this id in its UI registry, otherwise a placeholder renders.
 *   - `'blocks'` — the host renders a platform-neutral block tree the plugin
 *     declares in `blocks` (SDK 1.6, WC-225). Like `'embed'` it needs ZERO
 *     host-application edits, but unlike `'embed'` the UI is DESCRIBED rather
 *     than framed: the host renders it with its own components, so the screen
 *     inherits the host's theme, RTL handling and every renderer improvement,
 *     and the same declaration also renders on the desktop offline host.
 *     Prefer it over `'embed'` for anything the block vocabulary can express,
 *     and over `'custom'` whenever the plugin must work with no host edits.
 *   - `'embed'` — the host renders an iframe pointed at the plugin's own
 *     declared `embed.path` route (RBAC-protected like any other plugin
 *     route) — for a bespoke UI a backend-only, deploy-copied plugin can ship
 *     with ZERO host-application edits, unlike `'custom'`. The framed
 *     response can be any self-contained HTML document (inline
 *     `<script>`/`<style>`); it is NOT constrained to the strict JSON-API
 *     default `Content-Security-Policy`/`X-Frame-Options` — the host lets a
 *     handler-set CSP with a non-`'none'` `frame-ancestors` survive, and also
 *     drops the legacy `X-Frame-Options: DENY` in that case.
 *     The page runs ISOLATED (WHIT-1217): the iframe is
 *     `sandbox="allow-scripts allow-forms"` with no `allow-same-origin`, and
 *     the host adds `sandbox allow-scripts allow-forms` to the page's CSP
 *     (replacing any `sandbox` the handler wrote), so it has an opaque origin
 *     even when opened in a tab. It cannot read the host page, cookies or
 *     storage, and its own calls to the API carry no session. Render the data
 *     into the HTML on the server, or, since SDK 1.150 (#1688), call the
 *     plugin's OWN routes through the app with
 *     {@see \Whity\Sdk\Frontend\FrameBridge::script()}: the app makes each
 *     call with a five-minute token bound to this plugin's routes (never the
 *     cookies), checked against the person's permissions as usual; a core or
 *     another plugin's route refuses it. The same bridge sets the frame's
 *     height, opens an app page and shows a toast.
 * - `requiredPermission` (string, REQUIRED — fail-closed, there are no
 *   permissionless screens): must match
 *   `/^[a-z][a-z0-9_]*:[a-z][a-z0-9_]*$/` and be a permission this plugin
 *   genuinely OWNS. Ownership is not self-asserted: the permission must be
 *   declared via {@see PluginInterface::getPermissions()}, must NOT be a core
 *   permission name (self-declaring e.g. `users:read` does not make it
 *   ownable), and across plugins the FIRST declarant (discovery order) owns
 *   a name — a later plugin re-declaring it cannot gate descriptors on it.
 *   Anything else is REJECTED: a plugin cannot expose a screen over someone
 *   else's resource. The host enforces the permission server-side when
 *   exposing the descriptor to a caller.
 * - `resource` (array, REQUIRED when `screen` is `'crud'`; optional metadata
 *   for `'custom'` screens, validated identically when present):
 *     - `basePath` (string): the plugin's OWN REST collection path, starting
 *       with `'/api/'`, e.g. `'/api/hello/greetings'`. The host validates
 *       that the plugin ACTUALLY REGISTERED a GET route at exactly this path
 *       — a declared route the host refused (for example a path collision
 *       with a core route; first registration wins) does not count — and
 *       that this GET route's own `requiredPermission` EQUALS the
 *       descriptor's. A path the plugin does not serve, or a menu gate that
 *       differs from the data route's gate, is REJECTED.
 *     - `titleField` (string, optional): the item field used as the display
 *       name in confirmations.
 * - `action` (array, REQUIRED when `screen` is `'action'`): describes the form
 *   and where it submits:
 *     - `method` (string): `'POST'` or `'PUT'`.
 *     - `path` (string): the plugin's OWN handler path, starting with `'/api/'`.
 *       Validated like `resource.basePath` but against the plugin's ACTUALLY
 *       REGISTERED POST/PUT routes, and that route's `requiredPermission` must
 *       EQUAL the descriptor's.
 *     - `fields` (list, optional): the inputs the form renders, each
 *       `{name, label?, kind?: 'text'|'textarea'|'file', accept?, required?}`.
 *       When ANY field is `kind: 'file'`, the host submits the whole form as
 *       real `multipart/form-data` (file fields as actual binary parts, other
 *       fields as plain form fields) instead of JSON — read it via the
 *       standard SDK `Request::getUploadedFiles()`, the same mechanism the
 *       core plugin-upload route already uses. A descriptor with no `'file'`
 *       field submits as JSON exactly as before (non-breaking).
 *     - `submitLabel` (string, optional): the submit button label.
 * - `blocks` (array, REQUIRED when `screen` is `'blocks'`): the block tree,
 *   validated against {@see \Whity\Sdk\Frontend\Blocks\BlockContract} by
 *   {@see \Whity\Sdk\Frontend\Blocks\BlockValidator}. Declare it with the
 *   builders in that namespace rather than hand-writing arrays — the contract
 *   is a strict whitelist and an unknown type or prop is a rejection, not a
 *   warning.
 *   Two properties of the validation are worth knowing before you debug one:
 *     - It runs at SERVE time, not at load time. A malformed tree does NOT
 *       fail plugin discovery — the feature is simply OMITTED from
 *       `/api/frontend-features` and the validator's errors are logged
 *       server-side. So the symptom is a screen that silently does not appear
 *       for anyone, and the diagnosis is in the host's log, never in the
 *       response. The endpoint still returns 200 with every other feature; one
 *       bad tree can never 500 the request or hide a sibling plugin's screens.
 *     - It is FAIL-CLOSED and additional to the per-caller permission filter,
 *       never a substitute for it. `requiredPermission` still gates the whole
 *       descriptor, and a block's own `requiredPermission` still gates that
 *       subtree, both enforced server-side before anything reaches a renderer.
 * - `embed` (array, REQUIRED when `screen` is `'embed'`):
 *     - `path` (string): the plugin's OWN GET route, starting with `'/api/'`.
 *       Validated identically to `resource.basePath` — the plugin must have
 *       ACTUALLY REGISTERED this GET route, and its own `requiredPermission`
 *       must EQUAL the descriptor's.
 * - `icon` (string, optional): kebab-case tabler icon name. Default: none.
 * - `group` (string, optional non-empty): navigation group. Default `'plugins'`.
 * - `order` (int, optional): sort order within the group. Default `100`.
 * - `printable` (bool, optional, `'blocks'` screens only; SDK 1.232, #2864):
 *   `false` takes "Print or save as PDF" off the screen and makes the host
 *   refuse to print it. Default `true`: every blocks screen can be printed as a
 *   dated PDF snapshot of what the person sees, made with their own session.
 * - `printOrientation` (`'portrait'|'landscape'`, optional, `'blocks'` screens
 *   only; SDK 1.232): the paper the snapshot prints on. Default `'portrait'`.
 *   A wide table or a board of many columns reads better on `'landscape'`.
 * - `nav` (bool, optional): `false` keeps the screen out of every menu and
 *   the palette's pages, for a record or detail screen opened from a list. It
 *   stays routable at `/admin/x/{id}` and gated by `requiredPermission`.
 *   Default `true` (#2888).
 * - `navGroup` (array, optional): names this descriptor's `group` in the
 *   menus (#2887). `label` (string or `{en, ar}`, REQUIRED) is the heading;
 *   `after` (string, optional) is the group it follows, such as `'overview'`
 *   to sit right under Home. The first descriptor to declare a group names it;
 *   core's own groups (`work`, `people`, …) can't be renamed.
 * - `count` (array, optional; SDK 1.296): `['apiPath' => '/api/…']`, as on a
 *   customer screen: one of the plugin's OWN GET routes, under the same
 *   `requiredPermission`, that says how much waits behind this screen. It answers `{"data": {"count": 3, "urgent": true}}` for the person
 *   asking, and the menus show the number beside the entry; 0 shows nothing.
 *   `urgent` (optional) is for what is late or going wrong: the number turns
 *   red, and a screen reader hears it. The web app asks again on every page
 *   change, so answer from one quick query. Features that name the same route
 *   share one request. A route that fails shows no number.
 *
 * An invalid descriptor is DROPPED by the host with a logged warning naming
 * the plugin, the descriptor id (when present) and the exact reason; the
 * plugin itself still loads — descriptors are UI metadata, never a load gate.
 *
 * @deprecated 1.161 Use {@see \Whity\Sdk\Contribute\PluginFrontendInterface}, the same type under the name it keeps in 2.0 (D6).
 *             This name keeps working through 2.0.x.
 */
interface PluginFrontendInterface
{
    /**
     * @return list<array<string, mixed>> Frontend feature descriptors.
     */
    public function getFrontendFeatures(): array;
}
