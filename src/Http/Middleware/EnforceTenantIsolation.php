<?php

declare(strict_types=1);

namespace Whity\Http\Middleware;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Whity\Auth\ActiveTenantMembershipGuard;
use Whity\Auth\JwtParser;
use Whity\Core\ApiKeys\ApiKeyGate;
use Whity\Core\Audit\AuditContext;
use Whity\Core\RateLimit\ClientIp;
use Whity\Sdk\Http\Request;
use Whity\Sdk\Http\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Core\Tenant\TenantResolutionException;

/**
 * HTTP-layer tenant isolation enforcement middleware.
 *
 * Runs early in the request pipeline (before routing, RBAC and any database
 * access) and performs two jobs:
 *
 * 1. Resolution — decodes the request's JWT exactly once, stashes the claims on
 *    the Request as {@see Request::ATTR_JWT_CLAIMS} (WC-159), and delegates
 *    tenant extraction to {@see TenantContext::resolve()}, which reads the
 *    stashed claims, validates the tenant claim and locks the resolved tenant
 *    id into the request-scoped context. Downstream middleware (RBAC) and
 *    handlers consume the stashed claims instead of re-decoding the token.
 * 2. Enforcement — when the request addresses a resource that *declares* a
 *    tenant (a `/api/tenants/{id}` path segment, a `tenant_id` query parameter,
 *    or an `X-Tenant-Id` header), the caller's JWT-derived tenant is compared
 *    against it. A mismatch is refused with HTTP 403 *before* the handler runs,
 *    so a cross-tenant request never reaches the database.
 *
 * Trust boundary (WC-193). The JWT-derived {@see TenantContext} is the SOLE
 * source of truth for *who* the caller is. The path/query/header tenant signals
 * are attacker-suppliable *declared targets*: they say which tenant the request
 * claims to address, never who the caller is. They are consumed ONLY by this
 * gate and feed exactly one of three outcomes:
 *   - declared target == caller's JWT tenant  -> allow (it can only ever match);
 *   - declared target != caller's JWT tenant, caller has cross-tenant authority
 *     (system tenant 0 / system mode) -> allow + audit (the audited bypass);
 *   - declared target != caller's JWT tenant, ordinary caller -> 403 + audit.
 * A declared target can therefore NEVER widen a non-system caller's reach: the
 * only non-error path for such a caller is the match path, which by definition
 * keeps it inside its own JWT tenant. No handler reads these signals for
 * scoping — every tenant-owned query binds its `tenant_id` predicate from
 * {@see TenantContext} (WC-161/190/191), proven by the real-engine suites — so
 * even were this gate removed, the header/query could not select another
 * tenant's rows. The gate is the early, audited refusal; the predicate is the
 * structural guarantee.
 *
 * Bypass: callers with cross-tenant authority are allowed through. This is the
 * system tenant convention (tenant id 0) plus the explicit, non-request
 * {@see TenantContext::isSystemMode()} bypass used by trusted tooling. Every
 * bypass is recorded as a structured audit log entry that includes the caller's
 * tenant id, the target resource tenant id and the request path. This middleware
 * deliberately reuses the existing tenant-id-0 / system-mode mechanism rather
 * than introducing a parallel super-admin flag. Conversely, every *refused*
 * cross-tenant attempt is also audited (WC-193) so an attacker probing other
 * tenants via the header/query leaves a structured trail rather than a silent
 * 403.
 *
 * Client responses never leak internal details: all resolution failures collapse
 * to a generic 401 and isolation violations to a generic 403.
 *
 * The per-request {@see TenantContext::reset()} lifecycle is owned by the HTTP
 * kernel (see HttpKernel::resetRequestState()); this middleware only resolves.
 */
class EnforceTenantIsolation
{
    /**
     * The reserved identifier for the system tenant.
     *
     * A caller resolved to this tenant id holds cross-tenant authority, matching
     * the platform-wide convention established in TenantsApiHandler.
     */
    private const SYSTEM_TENANT_ID = 0;

    /**
     * Routes that are reachable without authentication / tenant context.
     *
     * CORE'S OWN ROUTES ONLY. A plugin makes its own route public with the
     * `'public'` key ({@see \Whity\Core\Plugin\PluginPublicRoutes}); core never
     * names one here. CorePublicRoutesTest fails on an entry core doesn't register.
     *
     * @var list<string>
     */
    private const PUBLIC_ROUTES = [
        // WHIT-2155: a computer that prints for a workspace. Each call carries
        // that computer's own credential (or, once, a pairing code), which
        // RunnerApiHandler checks and takes the workspace from.
        '/api/v1/runner/pair',
        '/api/v1/runner/me',
        '/api/v1/runner/printers',
        '/api/v1/runner/jobs/next',
        '/api/v1/runner/live',
        // WC-206: versioned auth surface under /api/v1/.
        '/api/v1/login',
        '/api/v1/login/2fa',
        // WC-235: public self-service registration. Unauthenticated by design —
        // it provisions a brand-new tenant + owner, so there is no session/tenant
        // to resolve yet; RegisterApiHandler validates + rate-limiting throttles.
        '/api/v1/register',
        // WC-235: public email verification. Both are unauthenticated by design —
        // request-verification is a pre-login resend (the owner has no session yet)
        // and verify consumes a token from an emailed link that carries no JWT.
        // EmailVerificationHandler rate-limits + audits; no tenant to resolve.
        '/api/v1/email/request-verification',
        '/api/v1/email/verify',
        // WC-password-reset-2fa-recovery: public self-service "forgot password"
        // (a locked-out user has no session) and the "lost my 2FA device"
        // recovery-request submission + confirmation. All four are
        // rate-limited + generic-response by PasswordResetHandler /
        // TwoFactorRecoveryHandler; no tenant to resolve.
        '/api/v1/auth/password/forgot',
        '/api/v1/auth/password/reset',
        '/api/v1/auth/2fa-recovery/request',
        '/api/v1/auth/2fa-recovery/confirm',
        // WHIT-1617: signing in with an emailed code. Nobody is signed in yet;
        // the form the person came from names the workspace, never the body.
        '/api/v1/auth/email-code',
        '/api/v1/auth/email-code/verify',
        '/api/v1/auth/email-code/returned',
        // WHIT-2175: the server's own sign-in page for apps. Nobody is signed in
        // yet; the steps are the ones of /login and /auth/email-code above.
        '/api/v1/auth/app/start',
        '/api/v1/auth/app/sign-in',
        // WHIT-1350: the one-time sign-in link `whity-cli auth operator-link`
        // prints. Whoever opens it has no session by definition (it exists for
        // an operator who cannot sign in), so it must be reachable without one.
        // OperatorLinkHandler throttles per IP, checks the signed token, and
        // lets each link work once.
        '/api/v1/auth/operator-link',
        // WHIT-417: the public end of a tenant invitation. Unauthenticated by
        // construction — the invitee has no session and, in the case this
        // feature exists for, may have no account at all. The invitation names
        // its own tenant, so there is nothing here for this middleware to
        // resolve; InvitationAcceptHandler rate-limits per IP and answers one
        // generic message for every way a token can fail.
        '/api/v1/invitations/accept',
        // WHIT-2025: that page notes it was opened. Rate-limited, one answer for every token.
        '/api/v1/invitations/opened',
        // WHIT-915: the emailed link of a workspace customer sign-up. Like an
        // invitation, the token names its own tenant.
        '/api/v1/public/signup/confirm',
        // ADR 0005 §6: multi-membership tenant selection. Public like login/2fa —
        // the caller holds only the short-lived selection cookie (no session yet);
        // AuthHandler::handleSelectTenant re-validates membership before minting.
        '/api/v1/auth/select-tenant',
        '/api/v1/me',
        '/api/v1/auth/refresh',
        '/api/v1/auth/logout',
        // WC-b-logout-others: sign out of all OTHER sessions/devices. Self-
        // validates the current access token (cookie or Bearer) via
        // resolveAccessClaims, then bumps the epoch + re-mints — same
        // self-authenticating pattern as /me and /auth/refresh above.
        '/api/v1/me/logout-others',
        // WC-175 (#191): /api/navigation is NO LONGER public. It is now
        // caller-aware — NavigationApiHandler resolves the authenticated user
        // and tenant and RBAC-filters items — so an unauthenticated request
        // must resolve to 401 here instead of enumerating gated items, exactly
        // like /api/frontend/features.
        // Health monitoring (WC-4): unauthenticated liveness/readiness probe.
        // Kept UNVERSIONED (/api/health, not /api/v1/health) so load-balancer
        // probes targeting /api/health always work regardless of the API version.
        // WC-206: /api/version is also unversioned and probe-safe.
        '/api/health',
        '/api/version',
        // #1049: build identity — which checkout this worker is running, and how
        // far the schema is behind it. Public and unversioned for the same
        // reasons as the two above, plus one of its own: the operator asking is
        // frequently the one who cannot authenticate, because a half-applied
        // update is what they are diagnosing (the incident behind it had
        // `profiles.auth_method` unmigrated — the column the login path reads).
        // Full reasoning, and the one line that undoes it, on
        // BuildApiHandler's docblock.
        '/api/build',
        // WC-209: the dynamic OpenAPI document. Unversioned and unauthenticated
        // (matching the static /openapi.json already served by Caddy) — it
        // exposes only route shapes, never tenant data, so it bypasses tenant
        // resolution like the other infrastructure probes.
        '/api/openapi.json',
        // WC-233: public effective branding endpoint — resolves tenant by host,
        // returns only branding fields (never other settings), no auth required.
        '/api/v1/branding',
        // #1068: how this tenant wants its interface to PRESENT itself (today,
        // one boolean: whether dates are shown at all). Public for branding's
        // reason and resolved on branding's ladder — the sign-in screen and the
        // public status page both render dates before any session exists, so a
        // gated answer would arrive after the screens it governs. It returns no
        // tenant data and no other setting.
        '/api/v1/ui/preferences',
        // WHIT-1606: whether this app build must or may update. The app asks
        // before anyone signs in; the answer is the same for every workspace
        // and holds no workspace data.
        '/api/v1/app-versions',
        // WHIT-1605: in-app messages for the apps, read before and after
        // sign-in like branding. Public text for the workspace a handle, the
        // session or the host names; never person or workspace data.
        '/api/v1/app-messages',
        // WC-b-device-tokens: device-credential exchange. Self-authenticating via
        // the long-lived device credential (type='device') — like the MCP bearer
        // surface, the standard access-token flow would reject it, so it bypasses
        // tenant resolution and validates the credential inside the handler. Only
        // the EXCHANGE is public; device register/list/revoke stay session-gated.
        '/api/v1/devices/token',
        // MCP Streamable-HTTP endpoint — handles its own auth via mcp token type
        // (ADR-0006); the per-call contract validates the token and sets
        // TenantContext inside the dispatcher. The standard access-token flow
        // would reject an mcp token here, so /mcp bypasses tenant resolution.
        '/mcp',
        // WHIT-709: OAuth Protected Resource Metadata (RFC 9728). Read by an MCP
        // client BEFORE it has any credential, to learn where to sign in; it
        // names no tenant and holds nothing tenant-specific.
        '/.well-known/oauth-protected-resource',
        '/.well-known/oauth-protected-resource/mcp',
        // WHIT-802: the OAuth authorization server's workspace lookup. Called
        // server to server BEFORE any tenant is chosen (choosing one is what it
        // is for); the handler verifies the issuer-signed assertion itself.
        '/api/v1/oauth/workspaces',
        // WHIT-2340: the same server links a person who agreed there, and reads
        // whom it may know. About a person in every workspace; each handler
        // verifies the issuer-signed assertion itself, and is off by default.
        '/api/v1/oauth/link',
        '/api/v1/identity/people',
        // WHIT-1635: Whity ID pushes account events (closed, reopened,
        // deleted). Server to server, about a person in every workspace at
        // once; the handler verifies the issuer-signed event itself.
        '/api/v1/identity/account-events',
        // i18n: public endpoints for language/translation discovery. Clients must
        // fetch available languages and translations before auth is possible
        // (to render the UI in the correct language during login). The settings
        // endpoint (/api/v1/settings/language) remains authenticated for updates.
        '/api/v1/languages',
        // WC-status-page: the public service-status feed behind /status. Public for
        // the same reason /api/health is — a reader who cannot sign in is exactly
        // the reader asking whether the service is down. Exposes component states
        // and uptime only, never deployment internals.
        '/api/v1/status',
        // #2386: the menu items and Settings pages the operator hid. Asked by
        // the web server's route guard before anyone signs in; instance-wide.
        '/api/v1/navigation/hidden',
        // WHIT-922: the instance's public signing keys, so anyone holding a
        // signature record can check its seal. Public keys only.
        '/api/v1/signing-keys',
        // WS.5, section 29: what whity.dev reads and posts. The plans are the
        // operator's global catalogue; the contact form files into the one
        // workspace the operator named, throttled per address before anything.
        '/api/v1/public/plans',
        '/api/v1/public/contact',
    ];

    /**
     * Route prefixes that are reachable without authentication / tenant context.
     * Any path that starts with one of these prefixes is treated as public.
     *
     * @var list<string>
     */
    private const PUBLIC_ROUTE_PREFIXES = [
        // WC-233: public asset-serving route for branding images. The full path
        // includes the tenant id and filename, so an exact-match list is not
        // practical — a prefix check is used instead.
        '/api/v1/branding/asset/',
        // WHIT-1722: a skin's own fonts and artwork, which the sign-in page
        // shows before anyone signs in. Only files the skin names are served.
        '/api/v1/skins/',
        // WC-ae16: federated sign-in. /start and /callback carry a {provider}
        // segment, so a prefix match is used. Both are unauthenticated by design
        // (a pre-login user has no session/tenant); the OIDC state/nonce/PKCE flow
        // is the safeguard, and the callback logs in only an already-linked identity.
        '/api/v1/auth/sso/',
    ];

    /**
     * Anchored public path SHAPES — the same discipline as
     * {@see self::PLUGIN_STORE_PUBLIC_GET_PATTERNS}, for routes whose public
     * form is parametrised but must not make everything beneath them public.
     *
     * @var list<string>
     */
    private const PUBLIC_ROUTE_PATTERNS = [
        // WHIT-2155: one job of a printing computer, authenticated as above.
        '#^/api/v1/runner/jobs/\d+/(document|result)$#',
        // i18n: the public translation BUNDLE, /translations/{language_code}/{domain}.
        // Clients fetch it before auth exists, to render the interface in the
        // right language.
        //
        // Anchored to exactly two segments, deliberately. This was an open
        // `/api/v1/translations/` prefix, which made every deeper path public
        // by default — and the first admin route added under it
        // (`/translations/coverage`) inherited that silently. It failed closed
        // (the handler needs a tenant context it never got) rather than open,
        // but "the next route under this prefix is public unless someone
        // notices" is not a property worth keeping.
        '#^/api/v1/translations/[^/]+/[^/]+$#',
        // #1036: the PUBLIC document verification page's data source. A courier,
        // a ministry clerk or a citizen holding a printed decision has no
        // session and never will — the paper is the whole of their relationship
        // with this system — so there is nothing here to resolve a tenant from.
        // The 256-bit token names its own tenant, exactly as an invitation does
        // above, and every read the handler makes after the lookup binds it.
        //
        // ANCHORED to exactly one segment, deliberately, following the lesson
        // `/api/v1/translations/` records above: an open prefix would make the
        // next route added under `/document-verifications/` public by default,
        // and this is the surface where that mistake would be worst.
        //
        // GET-only in practice: the route is registered for GET alone, so a
        // POST to this path is a 404 from the router rather than an
        // unauthenticated write that got this far.
        '#^/api/v1/document-verifications/[^/]+$#',
        // WHIT-1605: an app counting that it showed or someone tapped an
        // in-app message. An anonymous total on the message; nothing is read.
        '#^/api/v1/app-messages/\d+/(shown|tapped)$#',
        // #1730: "Check a file" on the same page, anchored the same way: the
        // token, `files`, and exactly 64 hexadecimal characters. GET only.
        '#^/api/v1/document-verifications/[^/]+/files/[0-9a-fA-F]{64}$#',
        // #billing: a payment provider's settlement callback. A BANK CANNOT HOLD
        // A SESSION — there is nothing here for this middleware to resolve, and
        // no amount of configuration would give a provider one. Without this
        // entry the route 401s before it is ever routed, so no callback can be
        // delivered, no invoice can ever settle, and a tenant who paid stays
        // locked out. That is exactly the state this shipped in: the handler was
        // correct, the route was registered unauthenticated, and every request
        // died a layer above it — which the handler's own tests could not see,
        // because they called it directly.
        //
        // WHAT MAKES IT SAFE IS NOT AUTHENTICATION. The payload is verified
        // inside the adapter, before it is parsed, with no way to obtain events
        // from an unverified body; the tenant comes from the invoice the typed
        // reference resolves to, never from anything the caller says; and a rail
        // with no configured secret refuses every callback outright. An
        // unregistered provider is a 404 from the handler, so this opens no
        // surface for a rail the operator has not switched on.
        //
        // ANCHORED to exactly one segment, following the lesson
        // `/api/v1/translations/` records above. An open `/api/v1/payments/`
        // prefix would make the next route added under it public by default,
        // and this is a surface where that mistake would be expensive.
        //
        // POST-only in practice: the route is registered for POST alone, so a
        // GET to this path is a 404 from the router rather than an
        // unauthenticated read that got this far.
        '#^/api/v1/payments/webhook/[^/]+$#',
        // WHIT-1518: a provider telling a WORKSPACE about one of its customers'
        // payments. Public for the same reason and as safe for the same one: the
        // gateway verifies the raw body with that workspace's own secret before
        // anything is read. The `key` in the query only names the workspace.
        // Exactly one segment, for the same reason again.
        '#^/api/v1/webhooks/payments/[^/]+$#',
        // Migration 149: the EXTERNAL billing service's notification endpoint.
        // Same reasoning as the callback above and the same non-negotiable
        // consequence: without this entry the route 401s before it is routed, so
        // no notification is ever delivered, no subscription change is ever
        // heard, and a tenant who paid waits for the reconciliation sweep to let
        // them in. That is a latency bug rather than a lockout — the sweep is
        // the real mechanism — but it silently throws away the thing that makes
        // access appear in a second instead of an hour.
        //
        // WHAT MAKES IT SAFE IS THE SIGNATURE, verified over the RAW bytes with
        // hash_equals before the payload is decoded, and refused outright when
        // no secret is configured. And the payload is not a write path at all:
        // the only thing taken from it is WHICH subject to go and ask about, so
        // even a correctly signed forgery can do no more than make this
        // deployment re-read its own state from the billing service.
        //
        // EXACTLY ONE SEGMENT AND NO PARAMETER, following the lesson
        // `/api/v1/translations/` records above. There is one sender and one
        // path; a parametrised form would make the next route added under
        // `/billing/` public by default, on the surface where that is worst.
        '#^/api/v1/billing/webhook$#',
        // The payment-provider twin of the entry above (WHIT-1010): a provider
        // such as Stripe, Paddle or Polar, through the billing plugin. Same
        // reasoning and the same safety: the plugin verifies the provider's
        // signature over the raw bytes, and the payload only names a subject to
        // go and ask about. One fixed path, no parameter, for the same reason.
        '#^/api/v1/billing/provider-webhook$#',
        // The page a payment provider's link opens (Paddle runs its checkout on
        // the seller's own page). The payer has no session there. The plugin
        // checks the transaction in the query with its provider before showing
        // anything, and the page carries no tenant data of its own.
        '#^/api/v1/billing/checkout-page$#',
        // Migration 132: an OPT-IN public form. The person filling in an
        // external application has no account and, in the case this exists for,
        // never will — so there is nothing here for this middleware to resolve.
        // The 256-bit slug names its own tenant, exactly as an invitation and a
        // verification token do above, and every read and write
        // {@see \Whity\Api\PublicFormsApiHandler} makes after the lookup binds
        // the tenant that lookup returned rather than anything the caller said.
        //
        // THREE ANCHORED SHAPES, not an open `/api/v1/public/` prefix. An open
        // prefix is a standing invitation for the next route added beneath it to
        // become public by accident — the `/api/v1/translations/` lesson three
        // entries up — and the word "public" in the path makes it likelier here
        // than anywhere, because it reads as a place to put things rather than as
        // three specific routes that were each argued for. The third was added a
        // migration later and had to be spelled out HERE to work at all, which is
        // exactly the property the anchored form buys.
        //
        // The second and third are the only PUBLIC WRITES on this list, which is
        // why each is spelled exactly and not as an optional trailing segment.
        // Both are throttled per IP and per form inside the handler, the tenant
        // never comes from the request, and CsrfGuard still applies to any caller
        // who arrives carrying an ambient cookie.
        //
        // `/uploads` (migration 133) writes BYTES rather than rows, so its bounds
        // are sized for that: a tighter per-IP ceiling than the submit, a size
        // limit half the authenticated one, a content-type allow-list checked
        // against the leading bytes, and a retention sweep that deletes anything
        // never submitted. It discloses nothing about the tenant — it returns one
        // opaque reference to the caller's own file — which is what separates it
        // from the person and unit pickers the public surface still strips.
        '#^/api/v1/public/forms/[^/]+$#',
        // WHIT-915: workspace customer sign-up. GET says whether sign-up is open
        // and POST asks to join; both name the workspace by slug, checked against
        // the host. PublicSignupApiHandler throttles before examining anything
        // and answers the same 202 for every address it accepts.
        '#^/api/v1/public/signup/workspaces/[a-z0-9-]+$#',
        // WHIT-2180: "Report a problem" on a public page. The workspace comes from
        // the page's own key or the host, never the body; the handler counts
        // per address before looking anything up. POST only.
        '#^/api/v1/public/problem-reports(/[a-z0-9-]{1,30}/[A-Za-z0-9_-]{1,255})?$#',
        // WHIT-942 (ADR 0017): the public booking page names its workspace by
        // slug, checked against the host; the manage link and the staff feed
        // name their own row by a 256-bit token. PublicBookingApiHandler
        // throttles per IP before looking anything up.
        '#^/api/v1/public/booking/[a-z0-9-]+$#',
        '#^/api/v1/public/booking/[a-z0-9-]+/slots$#',
        '#^/api/v1/public/booking/[a-z0-9-]+/bookings$#',
        // WHIT-1442 (AP.23): joining the waitlist names the workspace by slug,
        // as booking does; an offered time's page names its row by a 256-bit token.
        '#^/api/v1/public/booking/[a-z0-9-]+/waitlist$#',
        '#^/api/v1/public/waitlist-offers/[^/]+$#',
        '#^/api/v1/public/waitlist-offers/[^/]+/accept$#',
        // WHIT-1520: a workspace's menu and its photos, read-only, by slug
        // checked against the host. PublicMenuApiHandler throttles per IP
        // before looking anything up.
        '#^/api/v1/public/menu/[a-z0-9-]+$#',
        '#^/api/v1/public/menu/[a-z0-9-]+/photos/\d+$#',
        // WHIT-1179: the visitor's own name and email. The handler validates
        // the session cookie itself, as /api/v1/me does, and reads only the
        // caller's own profile; signed out, it answers null.
        '#^/api/v1/public/booking/[a-z0-9-]+/me$#',
        // WHIT-1519: a platform's own page, where a workspace applies to sell.
        // Its name, brand, words and categories, by @handle, throttled per IP;
        // nothing of its vendors. Applying itself needs a signed-in person.
        '#^/api/v1/public/platforms/[a-z0-9-]+$#',
        // WHIT-1445 (AP.24): the embed's frame-ancestors, by slug, throttled per IP.
        '#^/api/v1/public/booking/[a-z0-9-]+/embed$#',
        // Any single segment, so a mistyped link reaches the router and gets
        // its 404 instead of a 401 that would suggest signing in.
        '#^/api/v1/public/bookings/[^/]+$#',
        '#^/api/v1/public/bookings/[^/]+/(slots|move|cancel|accept|coming|ics)$#',
        '#^/api/v1/public/calendar/feeds/[^/]+$#',
        // WHIT-1415 (READINESS CE-21): a customer opening a quote link. The
        // 256-bit token names its quote and tenant and the handler rate-limits
        // by address. Any single segment, like bookings above, so a mistyped
        // link gets its 404 rather than a 401 asking them to sign in.
        '#^/api/v1/public/quotes/[^/]+$#',
        '#^/api/v1/public/quotes/[^/]+/(accept|decline)$#',
        // WHIT-1482 (PQ, design section 44 §10): a customer opening a proposal
        // link, and the printed QR's scope page. The same terms as quotes: the
        // 256-bit token names its proposal and tenant, throttled by address.
        '#^/api/v1/public/proposals/[^/]+(/pdf)?$#',
        '#^/api/v1/public/proposals/[^/]+/phases/[0-9]{1,18}/(accept|decline)$#',
        '#^/api/v1/public/proposal-scopes/[^/]+$#',
        '#^/api/v1/public/proposal-questions/[^/]+$#',
        // WHIT-1762: "Stop reminders" in an email. The 256-bit token names one person's
        // reminders about one form, and stopping them is all it does.
        '#^/api/v1/public/form-reminders/[^/]+/stop$#',
        // WHIT-1765: an error in somebody's browser. It only adds a line in a fixed shape to
        // the operator's error list, and reads nothing.
        '#^/api/v1/public/browser-errors$#',
        '#^/api/v1/public/forms/[^/]+/uploads$#',
        '#^/api/v1/public/forms/[^/]+/submissions$#',
        // WHIT-1707: which version a visitor is given while the form tests the guided way.
        '#^/api/v1/public/forms/[^/]+/guided-test$#',

        // The customer area (WHIT-1416, design section 41). The workspace is the
        // HANDLE, not the session's active workspace, so a customer of several
        // workspaces (or staff in one, a customer of another) opens each area
        // without switching. CustomerAreaApiHandler validates the session itself
        // (revocation, epoch, membership guard), requires an active membership
        // in the handle's workspace, honours confinement, and binds every query
        // to the caller's own contacts. Exactly these shapes.
        '#^/api/v1/customer-area/[a-z0-9][a-z0-9-]{0,63}$#',
        '#^/api/v1/customer-area/[a-z0-9][a-z0-9-]{0,63}/(join|home|bookings|bills|messages|loyalty|coupons|referral|account|leave)$#',
        // WHIT-1551: a friend opening a customer's link; public, limited per address, the same answer for every code.
        '#^/api/v1/customer-area/[a-z0-9][a-z0-9-]{0,63}/referral/open$#',
        '#^/api/v1/customer-area/[a-z0-9][a-z0-9-]{0,63}/loyalty/([0-9]{1,18}/join|wallet|code)$#',
        '#^/api/v1/customer-area/[a-z0-9][a-z0-9-]{0,63}/bookings/[0-9]{1,18}(/(slots|move|cancel))?$#',
        '#^/api/v1/customer-area/[a-z0-9][a-z0-9-]{0,63}/bills/quotes/[0-9]{1,18}(/(accept|decline))?$#',
        '#^/api/v1/customer-area/[a-z0-9][a-z0-9-]{0,63}/bills/(orders|invoices|receipts)/[0-9]{1,18}$#',
        '#^/api/v1/customer-area/[a-z0-9][a-z0-9-]{0,63}/bills/invoices/[0-9]{1,18}/pdf$#',
        '#^/api/v1/customer-area/[a-z0-9][a-z0-9-]{0,63}/bills/proposals/[0-9]{1,18}(/(pdf|phases/[0-9]{1,18}/(accept|decline)))?$#',
        '#^/api/v1/customer-area/[a-z0-9][a-z0-9-]{0,63}/messages/[0-9]{1,18}$#',
        // WHIT-1745: the same calls as /me/private-chats, in the handle's workspace.
        '#^/api/v1/customer-area/[a-z0-9][a-z0-9-]{0,63}/private-chats(/[a-z0-9/-]{1,120})?$#',
        // SDK 1.174 (WHIT-1424): a plugin's screen for customers, and its token.
        '#^/api/v1/customer-area/[a-z0-9][a-z0-9-]{0,63}/x/[a-z][a-z0-9-]{0,63}(/token)?$#',

        // Messages web chat (ADR 0016 §5). A visitor has no session; the workspace
        // is the slug, checked against the host, and web chat must be on.
        // PublicChatApiHandler throttles per address, per chat and per workspace
        // before writing anything, and a chat's token reaches only that chat.
        '#^/api/v1/public/chat/[a-z0-9-]+$#',
        '#^/api/v1/public/chat/[a-z0-9-]+/conversations$#',
        '#^/api/v1/public/chat/[a-z0-9-]+/messages$#',
        // A program posting to a channel's incoming webhook (WHIT-1501). The
        // 200-bit secret names the webhook, and its row the workspace; the only
        // thing it opens is adding a line to that one channel. Any single
        // segment, so an address that was deleted says so instead of a 401.
        '#^/api/v1/public/chat-webhooks/[^/]+$#',
        // Providers delivering to a message channel (ADR 0016 §3). A provider
        // cannot hold a session: the channel checks the provider's signature with
        // the workspace's own secret before anything is read, and every answer is
        // the same 202. Anchored to exactly the channel key and the slug.
        '#^/api/v1/public/messages/inbound/[a-z][a-z0-9_]*(?::|%3A)?[a-z0-9_]*/[a-z0-9-]+$#',

        // A customer's phone fetching its loyalty card (WHIT-1525). A wallet app
        // holds no session: the plugin that made the card checks the card's own
        // secret. Reaches only WalletPassServer::answer(), never another route.
        '#^/api/v1/public/wallet-cards/[0-9]{1,18}/[a-z][a-z0-9-]{1,39}/.{1,1000}$#',

        // What the page of a plugin's public form needs to show its bot check
        // (WHIT-906). The key in the path is the only thing it answers to.
        '#^/api/v1/public/plugin-forms/[^/]+$#',

        // Per-device licensing: redeeming an activation code. The person doing
        // it may be an end user or a student with NO account, so there is no
        // session to carry a tenant — the code itself resolves which tenant,
        // which unit and whether the grant is live, and nothing supplied by the
        // caller is trusted.
        //
        // THE SECOND OF THE TWO EDITS a public route needs. The route is
        // registered in public/index.php; without this line the middleware
        // refuses the request before routing and the endpoint 401s while
        // appearing correctly registered. That exact mistake shipped once
        // already (#1214), and was only caught by probing the deployed
        // instance — the whole suite was green.
        //
        // Fully anchored, so no future route under /public/licensing/ becomes
        // public by inheriting a prefix.
        '#^/api/v1/public/licensing/redeem$#',
    ];

    /**
     * Anchored path patterns for the whity-plugin-store READ surface reachable
     * without a host session (GET only — see {@see self::isPublicPluginStoreRead()}).
     * Exact SHAPES (single {slug}/{version} segments), not an open prefix, so the
     * exemption cannot silently grow if the store plugin adds deeper GET routes.
     *
     * @var list<string>
     */
    private const PLUGIN_STORE_PUBLIC_GET_PATTERNS = [
        '#^/api/v1/plugin-store/plugins$#',                               // catalogue list
        '#^/api/v1/plugin-store/index\.json$#',                          // registry index
        '#^/api/v1/plugin-store/plugins/[^/]+$#',                        // show {slug}
        '#^/api/v1/plugin-store/plugins/[^/]+/versions/[^/]+/download$#', // token-gated download
        '#^/api/v1/plugin-store/auth$#',                                  // which Whity ID to use (WHIT-1003)
        '#^/api/v1/plugin-store/keys$#',                                  // licence statement keys (PR-4)
        '#^/api/v1/plugin-store/licences/[^/]+$#',                        // signed licence, Whity ID token (PR-4)
    ];

    /**
     * The one store WRITE a consuming host makes without a session on the store: buying a plugin
     * or starting its trial (PR-4). Self-authenticating, like the download: the handler accepts
     * only a Whity ID access token for this store's resource.
     *
     * @var list<string>
     */
    private const PLUGIN_STORE_PUBLIC_POST_PATTERNS = [
        '#^/api/v1/plugin-store/plugins/[^/]+/checkout$#',
    ];

    private JwtParser $jwtParser;

    /**
     * Audit sink for privileged cross-tenant bypasses.
     *
     * Defaults to a {@see NullLogger} so the middleware is silent unless a real
     * PSR-3 logger is wired in (keeps test output clean; production injects the
     * application logger).
     */
    private LoggerInterface $logger;

    /**
     * Optional membership gate for the new {profile_id, active_tenant_id}
     * claims (WC-d4340daf, ADR 0005 §5). When wired, a new-claims token whose
     * active_tenant_id is not backed by a live membership is refused with a
     * typed 403 before any handler runs. Legacy tokens (no new claims) are
     * never gated — the dual-window fallback path. Null (e.g. CLI wiring)
     * disables the gate entirely, preserving prior behaviour.
     */
    private ?ActiveTenantMembershipGuard $membershipGuard;

    /**
     * @param JwtParser                        $jwtParser        JWT validator used by TenantContext::resolve().
     * @param LoggerInterface|null             $logger           Optional PSR-3 audit logger. When null,
     *                                                            a {@see NullLogger} is used.
     * @param ActiveTenantMembershipGuard|null $membershipGuard  Optional active_tenant_id membership
     *                                                            gate (WC-d4340daf); null disables it.
     */
    public function __construct(
        JwtParser $jwtParser,
        ?LoggerInterface $logger = null,
        ?ActiveTenantMembershipGuard $membershipGuard = null,
        /**
         * Resolves which route answers a request, so a plugin's public webhook
         * is admitted only when its OWN handler is the one that would run
         * (WHIT-671). Null admits no plugin webhook at all.
         */
        private readonly ?\Whity\Core\Router $router = null,
        /**
         * Whether an access token's session still stands (not revoked, epoch
         * current). Null skips that check, for CLI wiring and unit tests.
         *
         * @var (\Closure(array<string, mixed>): bool)|null
         */
        private readonly ?\Closure $accessTokenLive = null,
        /**
         * Checks an API key sent as the bearer token (WHIT-1497). Null admits
         * none: the key is then just a token that does not parse.
         */
        private readonly ?ApiKeyGate $apiKeys = null,
    ) {
        $this->jwtParser = $jwtParser;
        $this->logger = $logger ?? new NullLogger();
        $this->membershipGuard = $membershipGuard;
    }

    /**
     * Resolve the tenant and enforce HTTP-layer tenant isolation.
     *
     * @param Request  $request The incoming HTTP request.
     * @param callable $next     The next middleware/handler in the pipeline.
     * @return Response HTTP response.
     */
    public function handle(Request $request, callable $next): Response
    {
        $path = $this->pathWithoutQuery($request->getPath());

        // Public endpoints carry no tenant context; let them through untouched.
        if ($this->isPublicRoute($path) || $this->isPublicPluginStoreRead($request->getMethod(), $path)) {
            return $next($request);
        }
        // A plugin's declared webhook (WHIT-671): the exact method and served
        // path it registered, and only when its own route is what would run.
        if (\Whity\Core\Plugin\PluginPublicRoutes::admits($request, $this->router, $path)) {
            return $next($request);
        }
        // A plugin's SERVICE route (WHIT-1011): no person and no tenant, so it
        // never reaches the session path below. It runs only with a verified
        // token from the trusted issuer for exactly this route's scope; anything
        // else, a person's session included, is refused here.
        $serviceScope = \Whity\Core\Plugin\PluginServiceRoutes::scopeFor($request, $this->router);
        if ($serviceScope !== null) {
            return \Whity\Core\Plugin\PluginServiceRoutes::admit($request, $serviceScope)
                ? $next($request)
                : Response::error('Unauthorized', 401)->withHeaders([
                    'WWW-Authenticate' => 'Bearer error="invalid_token"',
                    'Cache-Control' => 'no-store',
                ]);
        }

        // Single decode (WC-159): parse the JWT exactly once per request and
        // stash the claims (array|null) on the Request. Downstream consumers —
        // TenantContext::resolve() below, RbacMiddleware, handlers — read the
        // stashed claims instead of re-decoding the token.
        //
        // An API key (WHIT-1497) takes the token's place: its claims are made
        // here, never signed, and go through every step below like a session's.
        // From the Authorization header only, never a cookie or the address.
        $bearer = $this->bearerFromHeader($request);
        if ($this->apiKeys !== null && ApiKeyGate::inAddress($request->getPath(), $_GET)) {
            return ApiKeyGate::addressRefusal();
        }
        if ($this->apiKeys !== null && $bearer !== null && ApiKeyGate::isKey($bearer)) {
            $payload = $this->apiKeys->admit($request, $bearer);
            if ($payload instanceof Response) {
                return $payload;
            }
        } else {
            $token = $this->extractToken($request) ?? $this->codeAppSetUpCookie($request, $path);
            $payload = $token === null ? null : $this->jwtParser->parse($token);
            $payload = $this->signedInClaims($payload, $path, $request);
        }
        $request->setAttribute(Request::ATTR_JWT_CLAIMS, $payload);

        // Dual-claim membership gate (WC-d4340daf, ADR 0005 §5): when the token
        // carries the new {profile_id, active_tenant_id} claims, the declared
        // active tenant must be backed by a live 'active' membership (or the
        // system tenant 0). A suspended/revoked membership is refused here with
        // a typed 403 — the HTTP layer, before any handler/database work —
        // without waiting for token expiry; a malformed/partial new-claim set
        // (a shape this codebase never issues) is refused with 401 like any
        // other invalid token. Responses stay generic — the typed detail is
        // logged, never leaked. Legacy tokens (no new claims) skip the gate:
        // pre-migration users have no membership rows yet.
        //
        // ORDERING: the gate runs BEFORE TenantContext::resolve() so a refused
        // tenant is never locked into the request-scoped context — nothing
        // (audit hooks, observers) can ever read an unapproved tenant id.
        if ($this->membershipGuard !== null && $payload !== null) {
            try {
                $this->membershipGuard->assert($payload);
            } catch (\Whity\Auth\Exception\InvalidMembershipException $e) {
                $claimedTenant = $payload['active_tenant_id'] ?? null;
                $this->logger->warning('Tenant isolation: active tenant membership refused', [
                    'event' => 'tenant_isolation.membership_denied',
                    'http_status' => $e->httpStatus,
                    'reason' => $e->getMessage(),
                    'tenant_id' => is_numeric($claimedTenant) ? (int) $claimedTenant : null,
                    'user_id' => $this->userIdFromPayload($payload),
                    'path' => $path,
                ]);

                return $e->httpStatus === 401
                    ? Response::error('Authentication required', 401)
                    : Response::error('Access to the requested tenant is forbidden', 403);
            }
        }

        // #2249: a session from a workspace's own sign-in provider is confined to
        // that workspace. It may act there, but not on the person's global
        // account nor in any other workspace — System Tenant 0 included.
        if ($payload !== null) {
            $confinedTenantId = \Whity\Auth\TenantConfinement::of($payload);
            if ($confinedTenantId !== null
                && (($payload['active_tenant_id'] ?? null) !== $confinedTenantId
                    || !\Whity\Auth\TenantConfinement::allows($request->getMethod(), $path))
            ) {
                $this->logger->warning('Tenant isolation: confined session refused', [
                    'event' => 'tenant_isolation.confined_session_refused',
                    'tenant_id' => $confinedTenantId,
                    'user_id' => $this->userIdFromPayload($payload),
                    'path' => $path,
                ]);

                return Response::error(\Whity\Auth\TenantConfinement::REFUSAL, 403);
            }
        }

        // Delegate token -> tenant extraction and validation to the context. Any
        // failure (missing/invalid token, missing/invalid tenant claim) collapses
        // to a generic 401 so internals are never leaked to the client.
        try {
            $tenantId = TenantContext::resolve($request, $this->jwtParser);
        } catch (TenantResolutionException) {
            return Response::error('Authentication required', 401);
        }

        // Expose the decoded payload to downstream handlers via Request::$user,
        // mirroring the prior contract.
        if ($payload !== null) {
            $request->user = (object) $payload;
        }

        // Populate the request-scoped audit context (WC-34) so the AuditLogger —
        // which subscribes to hooks deep inside the handlers and has no access to
        // the Request — can stamp the acting user and client IP on every entry.
        // Reset between requests by the kernel and the worker loop.
        //
        // WC-c35c4ce0 security follow-up (a): use userIdFromPayload() rather than
        // reading payload['user_id'] inline, so post-cutover tokens that carry
        // only profile_id (no legacy user_id) still stamp a non-null audit actor.
        AuditContext::set($this->userIdFromPayload($payload), $this->clientIp($request));
        // WHIT-1988: only a person's own sign-in, never an API key's, an agent's or an app's token.
        \Whity\Auth\SignedInPerson::set(
            \Whity\Auth\SignedInPerson::ownsToken((object) $payload) ? $this->userIdFromPayload($payload) : null
        );

        // Determine the tenant the request *declares* it is addressing, if any.
        // This is an attacker-suppliable target (path/query/header), NOT the
        // caller's identity — $tenantId (from the JWT) is the source of truth.
        $resourceTenantId = $this->resolveResourceTenantId($request, $path);

        // No tenant-scoped target declared: defer finer-grained checks to the
        // route handler, whose queries carry explicit TenantContext-derived
        // tenant_id predicates (WC-161 — there is no query-rewriting layer;
        // isolation is proven per table by CrossTenantRejectionRealEngineTest).
        if ($resourceTenantId === null) {
            return $next($request);
        }

        // Same-tenant access is always permitted. For an ordinary caller this is
        // the ONLY non-error continuation, and it keeps the request inside the
        // caller's own JWT tenant by construction — a declared target can match
        // or be refused, never escalate. (WC-193)
        if ($resourceTenantId === $tenantId) {
            return $next($request);
        }

        // Cross-tenant access: only the system tenant (id 0) or an explicit
        // system-mode bypass may proceed, and the privileged access is audited.
        if ($this->hasCrossTenantAuthority($tenantId)) {
            $this->auditCrossTenantBypass($tenantId, $resourceTenantId, $payload, $path);
            return $next($request);
        }

        // Otherwise refuse before any handler/database work runs. The refusal is
        // audited (WC-193): a non-system caller declaring another tenant via the
        // path/query/header is an escalation probe, not a silent 403.
        $this->auditCrossTenantDenied($tenantId, $resourceTenantId, $payload, $path);

        return Response::error('Access to the requested tenant is forbidden', 403);
    }

    /**
     * Whether the resolved caller holds cross-tenant authority.
     *
     * Reuses the established mechanisms: the system tenant id (0) and the
     * explicit, non-request {@see TenantContext::isSystemMode()} bypass.
     *
     * @param int $tenantId The caller's resolved tenant id.
     * @return bool True when the caller may cross tenant boundaries.
     */
    private function hasCrossTenantAuthority(int $tenantId): bool
    {
        return $tenantId === self::SYSTEM_TENANT_ID || TenantContext::isSystemMode();
    }

    /**
     * Emit a structured audit record for a permitted cross-tenant access.
     *
     * @param int                       $tenantId         The caller's tenant id.
     * @param int                       $resourceTenantId The target resource tenant id.
     * @param array<string, mixed>|null $payload          The decoded JWT payload, if available.
     * @param string                    $path             The request path (without query string).
     * @return void
     */
    private function auditCrossTenantBypass(
        int $tenantId,
        int $resourceTenantId,
        ?array $payload,
        string $path
    ): void {
        $this->logger->warning('Tenant isolation: cross-tenant access permitted via privileged bypass', [
            'event' => 'tenant_isolation.cross_tenant_bypass',
            'tenant_id' => $tenantId,
            'resource_tenant_id' => $resourceTenantId,
            'user_id' => $this->userIdFromPayload($payload),
            'system_mode' => TenantContext::isSystemMode(),
            'path' => $path,
        ]);
    }

    /**
     * Emit a structured audit record for a refused cross-tenant access (WC-193).
     *
     * A non-system caller whose declared resource tenant (path/query/header)
     * differs from its JWT tenant is refused. Recording the attempt turns an
     * otherwise-silent 403 into a structured signal for detecting escalation
     * probes, while the response itself stays generic.
     *
     * @param int                       $tenantId         The caller's tenant id.
     * @param int                       $resourceTenantId The declared target tenant id.
     * @param array<string, mixed>|null $payload          The decoded JWT payload, if available.
     * @param string                    $path             The request path (without query string).
     * @return void
     */
    private function auditCrossTenantDenied(
        int $tenantId,
        int $resourceTenantId,
        ?array $payload,
        string $path
    ): void {
        $this->logger->warning('Tenant isolation: cross-tenant access denied', [
            'event' => 'tenant_isolation.cross_tenant_denied',
            'tenant_id' => $tenantId,
            'resource_tenant_id' => $resourceTenantId,
            'user_id' => $this->userIdFromPayload($payload),
            'path' => $path,
        ]);
    }

    /**
     * Extract the acting user id from a decoded JWT payload, if present.
     *
     * Post-cutover: profile_id is the canonical actor identity (ADR 0005 §1).
     *
     * @param array<string, mixed>|null $payload The decoded JWT payload.
     * @return int|null The profile_id, or null when absent.
     */
    private function userIdFromPayload(?array $payload): ?int
    {
        if ($payload === null) {
            return null;
        }

        // Post-cutover: profile_id is the canonical actor identity (ADR 0005 §1).
        if (isset($payload['profile_id']) && is_int($payload['profile_id'])) {
            return $payload['profile_id'];
        }

        return null;
    }

    /**
     * Determine the tenant id the request *declares* it is addressing.
     *
     * SECURITY (WC-193): the return value is a *declared target*, never the
     * caller's identity. All three signals are attacker-suppliable, so the
     * value is treated as untrusted input: it is only ever compared against the
     * JWT-derived {@see TenantContext} by the caller of this method, and can
     * therefore only match-or-403 for a non-system caller (see handle()). It is
     * NEVER used as a scoping input by any handler. Parsing fails closed —
     * anything that is not a plain non-negative decimal integer resolves to
     * null (no declared target), so a crafted value (`-1`, `+2`, `0x2`, ` 2 `,
     * `2; …`) cannot coincide with a real tenant id or smuggle past the gate.
     *
     * Recognised signals, in priority order:
     *  - a trailing/segment tenant id under the `/api/tenants/{id}` resource;
     *  - a `tenant_id` query-string parameter;
     *  - an `X-Tenant-Id` request header.
     *
     * @param Request $request The incoming HTTP request.
     * @param string  $path    The request path with the query string stripped.
     * @return int|null The declared resource tenant id, or null if none/invalid.
     */
    private function resolveResourceTenantId(Request $request, string $path): ?int
    {
        // Path-encoded tenant resource: /api/tenants/{id}. The {id} is a run of
        // ASCII digits only, so it shares the same fail-closed parsing as the
        // header/query below.
        if (preg_match('#^/api(?:/v1)?/tenants/(\d+)(?:/.*)?$#', $path, $matches) === 1) {
            return (int) $matches[1];
        }

        // tenant_id query parameter. At runtime FrankenPHP strips the query
        // string from getPath() (Request::fromGlobals() keeps the path only), so
        // $_GET is the live source; the path-query form is how the test suite
        // builds a Request. $_GET wins when both are present (mirrors
        // DelegationsApiHandler::queryParams() / AuditLogApiHandler::parseQuery()
        // — WC-167 review: path-only parsing silently dropped this signal at
        // runtime, meaning a `?tenant_id=` cross-tenant probe never reached the
        // audit-and-refuse gate below in production).
        $queryTenant = $this->tenantIdFromQuery($request->getPath()) ?? $this->tenantIdFromSuperglobal();
        if ($queryTenant !== null) {
            return $queryTenant;
        }

        // Explicit X-Tenant-Id header. ctype_digit() accepts ONLY a non-empty
        // run of ASCII digits — it rejects signs, decimals, hex, whitespace and
        // the empty string — so a malformed header resolves to "no declared
        // target" and defers to the handler's JWT-derived scoping.
        $header = $request->getHeader('X-Tenant-Id');
        if ($header !== null && ctype_digit($header)) {
            return (int) $header;
        }

        return null;
    }

    /**
     * Extract a numeric `tenant_id` value from the query component of a raw path.
     *
     * @param string $rawPath The request path, possibly including a query string.
     * @return int|null The parsed tenant id, or null when absent/non-numeric.
     */
    private function tenantIdFromQuery(string $rawPath): ?int
    {
        $query = parse_url($rawPath, PHP_URL_QUERY);
        if (!is_string($query) || $query === '') {
            return null;
        }

        parse_str($query, $params);

        return self::numericTenantId($params['tenant_id'] ?? null);
    }

    /**
     * Extract a numeric `tenant_id` value from PHP's native `$_GET` superglobal
     * — the live runtime source (see {@see self::resolveResourceTenantId()}).
     *
     * @return int|null The parsed tenant id, or null when absent/non-numeric.
     */
    private function tenantIdFromSuperglobal(): ?int
    {
        return self::numericTenantId($_GET['tenant_id'] ?? null);
    }

    /**
     * A `tenant_id` value is trusted ONLY when it is a plain non-negative
     * decimal integer string (ctype_digit) — anything else (signed, decimal,
     * hex, whitespace, an array from `?tenant_id[]=`) resolves to "no declared
     * target" rather than being coerced, matching the fail-closed parsing this
     * gate relies on throughout.
     */
    private static function numericTenantId(mixed $value): ?int
    {
        return is_string($value) && ctype_digit($value) ? (int) $value : null;
    }

    /**
     * Strip the query string from a request path.
     *
     * @param string $rawPath The raw request path.
     * @return string The path component only.
     */
    private function pathWithoutQuery(string $rawPath): string
    {
        $path = parse_url($rawPath, PHP_URL_PATH);

        return is_string($path) ? $path : $rawPath;
    }

    /**
     * Extract a JWT from the Authorization Bearer header or access_token cookie.
     *
     * Mirrors the extraction performed inside {@see TenantContext::resolve()} so
     * the claims can be decoded once here and stashed for the whole pipeline.
     *
     * @param Request $request The incoming HTTP request.
     * @return string|null The token, or null when none is present.
     */
    /**
     * The claims of a token that may act as a signed-in person on this path, or
     * null, which every later step treats as an invalid token (401).
     *
     * A valid signature only proves Whity issued the token, not what for. Every
     * token type carries the same identity claims, so without this a password
     * step's `temp` token skips the second factor, and a refresh, device or MCP
     * token acts with the person's full permissions, past its scope and its
     * revocation. MCP tokens authenticate on /mcp, which returns before here.
     *
     * JwtParser::parse() refuses a token with no `type`, so an absent type can
     * only come from a stubbed parser.
     *
     * @param array<string, mixed>|null $payload
     * @return array<string, mixed>|null
     */
    private function signedInClaims(?array $payload, string $path, Request $request): ?array
    {
        if ($payload === null || !array_key_exists('type', $payload)) {
            return $payload;
        }

        $type = $payload['type'];
        if ($type === 'access') {
            return $this->accessTokenLive === null || ($this->accessTokenLive)($payload) ? $payload : null;
        }

        // An embedded plugin screen's token (#1688): only as a Bearer header, only
        // on a route of the plugin it names, and only while its session stands.
        if ($type === \Whity\Core\Plugin\PluginFrameTokens::TYPE
            && \Whity\Core\Plugin\PluginFrameTokens::admits(
                $payload,
                $request,
                $this->router,
                $this->bearerFromHeader($request) !== null,
                $this->accessTokenLive,
            )
        ) {
            return $payload;
        }

        // Required two-step setup runs before a session exists, on these routes only.
        if ($type === 'two_factor_enrollment'
            && preg_match('#^/api(?:/v1)?/auth/2fa/(?:setup|confirm|status)$#', $path) === 1) {
            return $payload;
        }

        $this->logger->warning('Tenant isolation: token type refused as a sign-in', [
            'event' => 'tenant_isolation.token_type_refused',
            'type'  => is_string($type) ? $type : 'invalid',
            'path'  => $path,
        ]);

        return null;
    }

    /**
     * After a provider signed somebody in who must set up a code app first, the token for
     * that is in its own cookie (WHIT-2136): read on the two set-up steps only, when the
     * request carries no other sign-in, and held to its type like any other token.
     */
    private function codeAppSetUpCookie(Request $request, string $path): ?string
    {
        return $request->getMethod() === 'POST' && preg_match('#^/api(?:/v1)?/auth/2fa/(?:setup|confirm)$#', $path) === 1
            ? \Whity\Auth\CookieManager::getTwoFactorEnrollmentToken()
            : null;
    }

    private function bearerFromHeader(Request $request): ?string
    {
        $authHeader = $request->getHeader('Authorization');
        if ($authHeader !== null && preg_match('/^Bearer\s+(\S+)$/', $authHeader, $matches) === 1) {
            return $matches[1];
        }

        return null;
    }

    private function extractToken(Request $request): ?string
    {
        $bearer = $this->bearerFromHeader($request);
        if ($bearer !== null) {
            return $bearer;
        }

        $cookieHeader = $request->getHeader('Cookie');
        if ($cookieHeader !== null) {
            foreach (explode(';', $cookieHeader) as $cookie) {
                $parts = explode('=', trim($cookie), 2);
                if (count($parts) === 2 && $parts[0] === 'access_token') {
                    return $parts[1];
                }
            }
        }

        return null;
    }

    /**
     * Check whether a route is public (no JWT / tenant context required).
     *
     * Checks the exact-match list ({@see self::PUBLIC_ROUTES}), the prefix list
     * ({@see self::PUBLIC_ROUTE_PREFIXES}) and the anchored shape list
     * ({@see self::PUBLIC_ROUTE_PATTERNS}). Both of the latter exist for
     * parametrised paths that cannot be enumerated (a tenant id and filename in
     * an asset URL); prefer the ANCHORED form, since a prefix silently makes
     * every future route beneath it public too.
     *
     * @param string $path The request path (without query string).
     * @return bool True if the route is public.
     */
    private function isPublicRoute(string $path): bool
    {
        return self::pathBypassesTenantResolution($path);
    }

    /**
     * Whether a path is reachable WITHOUT tenant resolution — the same question
     * {@see self::isPublicRoute()} asks, published so another component can ask
     * it about a path other than the one it is currently serving (#868).
     *
     * The one caller today is {@see \Whity\Api\PermittedActionsApiHandler},
     * which answers "would the middleware admit this request?" for a batch of
     * paths. A public path never has a tenant resolved for it, so
     * {@see \Whity\Http\RbacMiddleware} refuses any gated route on one with
     * `401 Unresolved tenant context` before it ever consults RBAC — and the
     * resolver must report that as NOT permitted rather than answering the
     * narrower RBAC question and being right about the wrong layer.
     *
     * Reading the same three lists through the same predicate is the point:
     * a second copy of "which paths are public" is exactly the drift this
     * endpoint exists to avoid.
     *
     * @param string $path The request path (without query string).
     * @return bool True when the path bypasses tenant resolution.
     */
    public static function pathBypassesTenantResolution(string $path): bool
    {
        if (in_array($path, self::PUBLIC_ROUTES, true)) {
            return true;
        }
        // WHIT-765, WHIT-819: an MCP split or agent and its metadata, as /mcp and
        // its metadata above. Exactly those shapes, so nothing under them is ever
        // public by accident.
        if (preg_match('#^(/\.well-known/oauth-protected-resource)?/mcp/(agents/[a-z0-9][a-z0-9-]*|[a-z0-9][a-z0-9_.-]*)$#', $path) === 1) {
            return true;
        }
        // WHIT-1470: the data feed authenticates its own feed keys and takes the
        // workspace from the key (design section 43 §6), as /mcp does with its
        // tokens. Exactly its five shapes: the service document, $metadata, a
        // dataset and its $count. A dataset is any name the feed issues, a
        // plugin's `rentals_Leases` as well as `Invoices` (WHIT-1581).
        if (preg_match('#^/odata/v1(/|/\$metadata|/(?:' . \Whity\Core\Report\Feed\FeedDatasetRegistry::NAME . ')(/\$count)?)?$#', $path) === 1) {
            return true;
        }
        foreach (self::PUBLIC_ROUTE_PREFIXES as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }
        foreach (self::PUBLIC_ROUTE_PATTERNS as $pattern) {
            if (preg_match($pattern, $path) === 1) {
                return true;
            }
        }
        return false;
    }

    /**
     * The whity-plugin-store READ surface is reachable without a host session:
     * the catalogue browse (`GET /plugins`, `/plugins/{slug}`) and registry index
     * (`GET /index.json`) are PUBLIC (operator-global marketplace metadata, never
     * tenant data), and the package download
     * (`GET /plugins/{slug}/versions/{version}/download`) is SELF-AUTHENTICATING —
     * it validates its own opaque store token inside the handler, exactly like
     * `/mcp` and `/api/v1/devices/token` already listed above. A CONSUMING
     * whity-core host holds no session on the store, so these must bypass tenant
     * resolution or they are unreachable (the whole point of a marketplace).
     *
     * Scope is deliberately tight — ONLY GET, and only the `/plugin-store/plugins`
     * and `/index.json` paths. The operator PUBLISH route (`POST …/versions`) and
     * the token-management routes (`…/plugin-store/tokens`) are a DIFFERENT method
     * or path, so they are never matched here and keep full session + RBAC
     * enforcement (a `POST …/versions` or `GET …/tokens` without a valid session
     * still 401s, exactly as before).
     */
    private function isPublicPluginStoreRead(string $method, string $path): bool
    {
        if (strtoupper($method) === 'POST') {
            foreach (self::PLUGIN_STORE_PUBLIC_POST_PATTERNS as $pattern) {
                if (preg_match($pattern, $path) === 1) {
                    return true;
                }
            }

            return false;
        }
        if (strtoupper($method) !== 'GET') {
            return false;
        }

        // Anchored EXACT shapes of only the store's public/self-auth read routes
        // — NOT an open `/plugins/` prefix. If a future store version adds a
        // deeper GET path (e.g. `…/plugins/{slug}/stats`) it is NOT auto-public;
        // exposing it would require a deliberate addition here.
        foreach (self::PLUGIN_STORE_PUBLIC_GET_PATTERNS as $pattern) {
            if (preg_match($pattern, $path) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Trusted client-IP extraction for the audit context (WC-34, WC-b19ff21a).
     *
     * Delegates to {@see ClientIp}, which reads ONLY the internal proxy-set header
     * — raw client-supplied `X-Forwarded-For` / `X-Real-IP` are not trusted, so an
     * attacker can no longer poison audit IPs by sending a forwarding header.
     * Returns null when absent (capped at 45 chars for the audit column).
     *
     * @param Request $request The incoming request.
     * @return string|null The client IP, or null.
     */
    private function clientIp(Request $request): ?string
    {
        return ClientIp::fromRequest($request);
    }
}
