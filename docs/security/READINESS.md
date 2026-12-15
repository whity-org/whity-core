# Security readiness: pen test and ISO 27001

Whity and its services are being prepared for an outside penetration test and an ISO/IEC 27001:2022 audit. In November 2026 an internal audit (WHIT-1335) checked whity-core, Whity ID, the first-party plugins and Whity Builder against:

- **OWASP ASVS 4.0.3, Level 2**, and
- **ISO/IEC 27001:2022 Annex A, technological controls (A.8.1 to A.8.34)**.

This page records how the audit was done, the controls it confirmed and the findings that are closed. Finding IDs (CE, CO and TM for whity-core; WID, WP and WB for the other repositories; RS for repository settings) are cited in the code and tests that close them. Open findings are tracked privately until they are fixed. To report a vulnerability, see [SECURITY.md](../../SECURITY.md).

This is an internal review. It does not replace an independent penetration test.

Related: [Threat model](../wiki/Threat-Model.md) · [Pen-test scoping brief](../wiki/Pen-Test-Scoping-Brief.md) · [Tenant isolation](../wiki/TENANT_ISOLATION.md) · [Backups and restore](../wiki/Backups-and-Restore.md)

## 1. Scope and method

| Repository | Commit audited | What it is |
| --- | --- | --- |
| whity-org/whity-core | `2a7247613` (develop) | Core API (PHP 8.4, FrankenPHP), web app (Next.js), render service, plugin SDK, CLI |
| whity-org/whity-id | `b83f27f` (main) | Whity ID: OIDC provider and OAuth 2.1 server (Laravel) |
| whity-org/whity-plugins | `d35318c` (main) | First-party plugins (Whity Pay, plugin store, appointments, themes, templates) |
| whity-org/whity-builder | `3eebbdf` (main) | Whity Builder (Laravel) and its MCP toolset |

Not in scope: whity-web (marketing sites), whity-agent (desktop), whity-builder-connector, the live server and its `.env`, Cloudflare settings, GitHub organisation settings.

Method: source review of every repository at the commits above, read-only `gh api` calls for alerts and repository settings, and a local image build plus Trivy scan for the base-image question. No test ran against a shared or live database. About 80 security issues fixed in the November lanes (identity confinement, token epochs and refresh-family revocation, the role grant guard, MCP grants, SSRF, chat leaks) were rechecked only where they touched a finding.

### Severity

| Severity | Meaning here |
| --- | --- |
| Critical | Exploitable from the internet now, cross-tenant or full takeover. Fix before anything else. |
| High | A pen tester or auditor will report it as a major finding, or it removes a control that other controls rely on. Fixed (or owner-decided) before the pen test. |
| Medium | A normal ASVS L2 or A.8 finding. Fixed before the audit, or the risk is accepted and recorded. |
| Low | Defence in depth, hygiene, or only reachable with access we already trust. |
| Info | Recorded for the auditor; no change needed or a product decision. |

## 2. Summary

The architecture holds up: tenant isolation has a CI guard, a table-classification test and a route probe that attacks every route; tokens are short-lived, epoch-bound and revocable; OAuth in Whity ID follows the current security BCP; payment webhooks are signed and never trust amounts from the payload.

## 3. Closed findings

| ID | Area | Closed by |
| --- | --- | --- |
| CE-4 | Rate limit / client IP | #2405 (WHIT-1346) |
| CE-5 | Password | Fixed in whity-core; the code cites the ID |
| CE-6 | Lockout | Fixed in whity-core; the code cites the ID |
| CE-7 | Password | Fixed in whity-core; the code cites the ID |
| CE-8 | Rate limit | Fixed in whity-core; the code cites the ID |
| CE-12 | Headers / CSP | Fixed in whity-core; the code cites the ID |
| CE-20 | Errors / config | Fixed in whity-core; the code cites the ID |
| CE-21 | Access control edge (functional) | WHIT-1415 |
| CO-1 | Log redaction | Fixed in whity-core; the code cites the ID |
| CO-5 | Audit integrity | #2392 (WHIT-1339) |
| CO-6 | Audit retention | #2392 (WHIT-1339) |
| CO-7 | Audit coverage: sign-in policy and break-glass | Fixed in whity-core; the code cites the ID |
| CO-8 | Audit coverage: tokens and credentials | Fixed in whity-core; the code cites the ID |
| CO-9 | Audit coverage: own password and email change | Fixed in whity-core; the code cites the ID |
| CO-20 | App image OS CVEs | #2384 (WHIT-1336) |
| CO-21 | Gates that never block | Fixed in whity-core; the code cites the ID |
| CO-22 | No SBOM | Fixed in whity-core; the code cites the ID |
| CO-24 | Dependabot gaps | Fixed in whity-core; the code cites the ID |
| CO-25 | Render service hardening | Fixed in whity-core; the code cites the ID |
| CO-26 | App image runs as root | Fixed in whity-core; the code cites the ID |
| CO-27 | Unpinned third-party actions | Fixed in whity-core; the code cites the ID |
| RS-1 | Code scanning, Dependabot alerts and secret scanning on every repository | Repository settings, 2026-11-22 |
| RS-2 | Branch protection on whity-plugins `main` | Repository settings, 2026-11-22 |
| TM-3 | Plugins / kill switch | #2390 (WHIT-1338) |
| TM-6 | MCP / tool dispatch | Fixed in whity-core; the code cites the ID |
| TM-7 | MCP / approvals | Fixed in whity-core; the code cites the ID |
| TM-9 | Whity ID SSO / confinement | Fixed in whity-core; the code cites the ID |
| TM-12 | Frame bridge | Fixed in whity-core; the code cites the ID |
| TM-14 | Usage meters / seats | Fixed in whity-core; the code cites the ID |
| TM-18 | Team chat | Fixed in whity-core; the code cites the ID |
| TM-19 | Public forms / booking | #2405 (WHIT-1346, WHIT-1348) |
| TM-20 | Public forms | Fixed in whity-core; the code cites the ID |
| TM-21 | Render service | Fixed in whity-core; the code cites the ID |
| WB-14 | Base images by tag, not digest | whity-builder #11 (WHIT-1337) |
| WB-15 | Supply chain: no dependency or security scanning | whity-builder #11 (WHIT-1337) |
| WB-16 | Supply chain: reusable workflows on @main | whity-builder #11 (WHIT-1337) |

## 4. Controls checked and confirmed

### whity-core: authentication, sessions, validation, files and headers

- **Short access token and server-side revocation.** Access tokens last 15 min (`src/Auth/AuthHandler.php:1002`). Every non-public request checks the token's session is still live (revoked jti, token epoch) (`public/index.php:1471`; `src/Auth/TokenValidator.php`).
- **Refresh rotation with reuse detection.** Reusing a refresh token revokes the whole family (`src/Auth/AuthHandler.php:2320`; `src/Auth/SessionService.php:108-224`).
- **Cookie flags.** `HttpOnly; SameSite=Lax` always, and `Secure` whenever `APP_ENV` isn't `development` (production is the default) (`src/Auth/CookieManager.php:23`, `:40-45`).
- **CSRF.** Any state-changing request that carries an auth cookie needs `X-Requested-With`, and the login/refresh/logout/select/switch/SSO-workspace POSTs always do (`src/Http/Middleware/CsrfGuard.php`).
- **JWT handling.** HS256 is pinned and `exp`, `jti` and `type` are required (`src/Auth/JwtParser.php:52-80`). The secret must be at least 32 characters in production (`src/Auth/JwtSecretGuard.php:18`, `:36-42`). The TOTP key has a dev fallback only when `APP_ENV=development` (`src/Auth/TotpService.php:81-93`).
- **Password change.** It needs the current password, bumps `token_epoch`, revokes the current tokens and sends a security email (`src/Auth/AuthHandler.php:1690-1696`, `:1776-1852`). Accounts backed by an identity provider are refused clearly (`:1676-1682`).
- **Login brute force.** Throttled per IP (20), per profile (10) and per email (10) over 15 min, checked before the database lookup. Login errors all return "Invalid credentials" (`src/Auth/LoginThrottleService.php:21-23`; `src/Auth/AuthHandler.php:303-430`).
- **TOTP.** ±1 step window, with a per-profile step floor that blocks replay (`src/Auth/TotpService.php:169-220`; `src/Auth/TotpStepFloor.php`). 2FA disable and regenerate are throttled (`src/Api/TwoFactorHandler.php:288`, `:475`). An admin can enforce 2FA through a policy (`src/Auth/TwoFactorPolicyResolver.php`).
- **Backup codes.** 15 codes of 12 random characters (`random_int`), stored as bcrypt hashes and single use (`src/Auth/BackupCodesService.php:42-74`).
- **Reset and verification links.** Reset links last 1 h and email verification links 24 h (`src/Core/Identity/PasswordResetService.php:53`; `src/Core/Identity/EmailVerificationService.php:34`). The forgot-password step is limited per email and per IP and doesn't reveal whether an account exists (`src/Api/PasswordResetHandler.php:87-103`).
- **Backend API headers.** `default-src 'none'; frame-ancestors 'none'`, `X-Frame-Options: DENY`, `nosniff`, `Referrer-Policy: no-referrer`, and HSTS for 1 year with includeSubDomains outside development (`src/Http/SecurityHeaders.php:73-100`). A handler's own CSP is always forced into a sandbox (`:120-170`). The 500 and OPTIONS responses carry the same headers (`public/index.php:7546`, `:7578`).
- **Frontend headers (other than CSP).** `X-Frame-Options: DENY`, `nosniff`, `no-referrer`, and HSTS outside development (`web/next.config.ts:91-106`).
- **CORS.** Exact-match origin allow-list from env, credentials only for allow-listed origins, and `Vary: Origin` (`src/Http/Cors.php`). Website CORS (plans, contact) sends no credentials (`src/Http/WebsiteCors.php`).
- **Error responses.** The top-level catch returns a generic 500 with a reference ID and logs the trace on the server only (`public/index.php:7571-7598`). The Next proxy returns a generic 502-style body (`web/app/api/[...path]/route.ts:168-176`). I checked 28 places where handlers use `getMessage()`: all go to logs except `PasswordPolicy`'s fixed message (`src/Auth/AuthHandler.php:1772`), which is safe.
- **PHP hardening.** `expose_php=Off` and `session.upload_progress.enabled=0` (`Dockerfile:86-89`). The release image ships without composer or git (`Dockerfile:95+`).
- **Request bodies.** Capped at 1 MiB, content type and JSON object checked before CSRF, tenant or RBAC run (`src/Http/Middleware/RequestBodyValidator.php:69`).
- **Upload type checks.** File types are sniffed from the bytes and a mismatch with the declared type is refused. Form uploads are capped at 10 MiB, public ones at 5 MiB (`src/Core/Form/FormUploadPolicy.php`). DOCX files are inspected with entry-count, size and `..` checks (`src/Core/Form/WordDocumentInspector.php:105-142`).
- **Zip handling.** Plugin zips are guarded against zip-slip and zip bombs (entries, per-entry size, total size, compression ratio) (`src/Core/PluginInstaller.php:42-58`, `:545+`). The XLSX reader refuses DOCTYPE (no XXE) and caps entry size (`src/Core/Contacts/Import/SpreadsheetReader.php:284-300`).
- **SVG.** SVG is allowed only for logos, goes through an allow-list sanitizer, and is served with its own CSP and `nosniff` (`src/Core/Branding/BrandingAssetValidator.php:29-64`; `src/Api/BrandingApiHandler.php:99-106`). Form banners refuse SVG (`src/Api/FormBannerApiHandler.php:21-22`).
- **Served files.** Download filenames are sanitized (`src/Api/FormSubmissionsApiHandler.php:608-617`; `src/Api/DocumentSourcesApiHandler.php:787`; `src/Api/ChatApiHandler.php:561`). Files are stored outside the webroot (`public/index.php:3546`, `STORAGE_ROOT`, default `/app/storage`). Stored files are served `private` with `nosniff`.
- **Webhooks.** Signatures are verified (`src/Api/ExternalBillingApiHandler.php:333`, `:655`; `src/Api/PaymentWebhookApiHandler.php:31`).
- **Client IP headers at the proxy.** The Next proxy strips client-supplied IP headers and sets the internal one itself (`web/app/api/[...path]/route.ts:57-72`).
- **Auth tokens in the browser.** The web app keeps no tokens in `localStorage`. The only `dangerouslySetInnerHTML` uses are three static bootstrap scripts.

### whity-core: operations, logging, audit, isolation, cryptography and supply chain

- **Repo security settings** (`gh api repos/whity-org/whity-core`): secret scanning, non-provider patterns, validity checks and **push protection** are on, and Dependabot security updates are on. 0 open secret-scanning alerts and 0 open Dependabot alerts.
- **Workflow token scope**: default workflow permissions are `read` and `can_approve_pull_request_reviews: false`. Every workflow has a top-level or per-job `permissions:` block (checked job by job in the 12 workflows without a top-level block).
- **Untrusted triggers**: no `pull_request_target` anywhere. The three `workflow_run` workflows check what triggered them: `develop-images.yml:50-52` requires `conclusion == success`, `event == push` and `head_branch == develop`, and checks out `head_sha`. `deploy-staging.yml` requires `conclusion == success`. `nightly-report.yml:31` runs only for `schedule`.
- **npm publishing** uses OIDC trusted publishing (`id-token: write`) in the five `publish-*` workflows, with no long-lived npm token.
- **Most third-party actions are pinned by SHA**: setup-php (17 of 18 uses), docker/login, build-push, trivy-action, dorny/paths-filter, appleboy ssh and scp, tauri-action.
- **Dependency audits**: `composer audit` on the PR gate (`automated-tests.yml:541`); `npm-audit-gate.mjs --level high` for the root and render-service (`:1525`, `:1976`); a weekly re-audit (`security-scan.yml`) and an advisory watch (`dependency-advisory-watch.yml`). The allowlist `.github/npm-audit-allowlist.json` has one entry, with the owner's decision and a "fails once patched" rule.
- **Dependabot** covers composer (`/` and `/sdk`), npm (root workspaces and `/render-service`), GitHub Actions including composite actions, and docker `/`.
- **App base image** is pinned to the exact patch `1-php8.4.27`, and `tests/Ops/BaseImagePinTest.php` enforces the pin. The release stage removes compilers and headers (`Dockerfile:155-175`).
- **SAST**: CodeQL (JS/TS, security-extended) is a required check and a develop ruleset blocks high or worse. Semgrep (PHP and JS) uploads SARIF. Trivy scans the app, web and render images on every develop and release build.
- **Encryption at rest**: `EncryptedSecretStore` uses defuse (AES-256-CTR plus HMAC) with a `keyId:` prefix, a retired-key ring (`ENCRYPTION_KEYS_RETIRED`) and `whity-cli secrets reencrypt` (`SecretReencryptor`). `EncryptionKeyGuard` requires a key of at least 32 characters outside development. These are encrypted: IdP client secrets, tenant S3/R2 storage secrets, plugin secrets, document seal signing keys, inbound email webhook secrets, the SMTP password and OAuth tokens, the error-tracker DSN, the bot-check secret, the VAPID private key, notification channel credentials, TOTP secrets (`TotpService`, with its own reencrypt) and Taskaat and store tokens (but see CO-18).
- **Credential hashing**: backup codes are hashed (`TwoFactorHandler.php:501,663`). Passwords use bcrypt. `JwtSecretGuard` requires `JWT_SECRET` in production and allowlists HS256. Document QR tokens are stored in plain text because they are public by design.
- **Error tracker** scrubbing (`ErrorScrubber`) runs at capture for both providers and redacts sensitive keys, JWTs, DSNs, emails and long hex strings.
- **Audit logger design**: it is the single writer. Metadata is sanitised (drops password, secret, token, code and hash keys). Provenance keys from callers are stripped, so they cannot be forged (#935). Plugin events are namespaced. The audit export is itself audited (`audit.exported`). No app code path runs UPDATE or DELETE on `audit_log`; the only deletes are in two integration tests. The API offers GET and export only.
- **Audited events present**: sign-in success, failure, 2FA-required and SSO; 2FA enable, disable and verify; refresh-token reuse; the whole password-reset and 2FA-recovery flows; role and permission CRUD and grants (`role.updated` fires from `changePermissions`); user, tenant and OU CRUD; membership add and remove; invitations; plugin install, update, uninstall, purge and trust marks; agent assignments and credentials; MCP grant changes; public form keys; 2FA policies; billing plan changes and refunds.
- **Tenant isolation**: `TenantOwnedTablesTest` fails when a migration adds a `tenant_id` table that is not listed. `CoreTablesTest` and `TableOwnershipRegistryTest` classify every core table. `scripts/ci-tenant-predicate-guard.php` runs on `src`, `database` and `plugins` in CI (`automated-tests.yml:612`), and the plugin tenant-conformance check covers plugins. `CrossTenantRouteProbeRealBootTest` boots the real app, attacks every route, requires at least 85% of routes to reach a handler, and includes decoy leaks for every kind so a blind probe fails.
- **Backups (repo side)**: `backup-db.sh` checks each dump (size, `gzip -t`, pg_dump trailer, table-data floor) before renaming it, and has optional AES-256 encryption, S3 upload, 14-day local retention and a `.last-success` marker. `restore-db.sh` refuses bad dumps. `backup-restore-drill.yml` runs a real round-trip weekly and on script changes, with encryption on, and reports the RTO. Freshness and validity alerts exist (`WhityBackupStale`, `WhityBackupLatestInvalid`, `WhityBackupMetricMissing`). The runbooks are `ops/RESTORE.md` and `docs/wiki/Backups-and-Restore.md`.
- **Network exposure (production compose)**: Postgres publishes no port. The app and web bind to `127.0.0.1` by default.
- **Committed files**: no `.env`, keys or PEM files are tracked (only `*.example`). `database.sqlite` is tracked but is an empty 0-byte file (Info).

### Whity ID

- **PKCE S256 only:** `app/Oidc/Pkce.php` rejects any method other than S256, enforces a verifier length of 43-128 and uses `hash_equals`. `AuthorizationRequest::fromRequest` requires a challenge and an S256 method. Tests: `AuthorizeEndpointTest.php:136` ("pkce plain is refused"), `TokenEndpointTest.php:19,40`.
- **Exact redirect_uri:** `app/Oidc/RedirectUri.php::matches` uses `hash_equals` on the full string. The only exception is RFC 8252 loopback-port flexibility, which is limited to `http://127.0.0.1` and `[::1]`, with host, path and query compared exactly. It is re-checked at `/oauth/token`. Registration rejects fragments, userinfo, non-loopback `http`, and dotless private-use schemes. Unregistered URIs get an error page and are never redirected to. Tests: `AuthorizeEndpointTest.php:26,41,60`, `TokenEndpointTest.php:139`.
- **state and nonce required:** `config/oidc.php` `require_state` and `require_nonce` are true and enforced in `AuthorizationRequest`. The nonce goes into the ID token.
- **Authorization code:** 40 random chars, stored as SHA-256 (`AuthorizationCodes.php`), TTL 60 s (`config/oidc.php`), atomic single-use `claim()` (`OauthAuthorizationCode.php:64`), bound to client, redirect_uri and resource. `response_type=code` only.
- **Refresh tokens:** 64 chars, hashed at rest, rotated on every use, reuse revokes the whole chain, cross-client presentation revokes the chain, 30-day absolute chain cap, revoked on password change and app disconnect (`RefreshTokens.php`, `ConnectedApps::disconnect`, `EndsOtherSessions`). Tests: `RefreshTokenTest.php:91,124,151,168,221,298,320`.
- **Client authentication:** secrets are bcrypt-hashed (`OauthClient::verifySecret`, `RegisterOauthClient`, `RegistrationController`, `RotateClientSecret`) and shown once. Public clients cannot present secrets. Disabled clients are refused at both /authorize and /token.
- **Tokens and IDs:** RS256 only (no HS/none). `kid` = RFC 7638 thumbprint. Claims `iss`, `aud`, `exp`, `iat`, `auth_time`, `at_hash`, `acr`/`amr`. JWKS also lists retired keys for overlap. Production refuses to auto-generate a key (`SigningKeys::generate`). Resource access tokens are `typ at+jwt` with `aud` = resource (RFC 8707/9068), and the resource is re-asserted on token and refresh.
- **Consent:** always required for third-party, dynamic, metadata-document and agent clients. `prompt=none` returns `consent_required`, `login_required` or `interaction_required`. No code is issued for an unverified email.
- **Token responses:** `Cache-Control: no-store` and `Pragma: no-cache`. `/userinfo` refuses the query-string token.
- **Sessions:** `session()->regenerate()` on every sign-in path (`CompleteSignIn.php:28`, `LoginController.php:150`, `PendingTwoStep.php:43`, `TwoStepChallengeController.php:301`, `SignUpController.php:127`, `AccountSwitchController.php:73`). `invalidate` + `regenerateToken` on logout. `http_only` true, `same_site` lax. JSON session serialization.
- **CSRF:** Laravel CSRF on all web POSTs. The only exception is `login/apple/callback` (cross-site form_post, protected by state, nonce and PKCE). Stateless OAuth endpoints carry no session.
- **Headers:** a nonce-based CSP with `frame-ancestors 'none'`, `object-src 'none'` and `base-uri 'self'`, plus `X-Frame-Options DENY`, `nosniff`, `Referrer-Policy no-referrer`, COOP, Permissions-Policy, and HSTS for 1 year with includeSubDomains (`SecurityHeaders.php`, `config/security.php`). Covered by `SecurityHeadersTest.php`.
- **SSRF:** `OutboundHost` resolves DNS, rejects private, reserved, CGNAT, IPv4-mapped and NAT64 addresses, and pins the address with `CURLOPT_RESOLVE`. Redirects are off, timeouts are 3/5 s and documents are capped at 5 KB (`ClientMetadataDocuments`, `ProtectedResourceCheck`, `WorkspaceDirectory`). Web Push endpoints are allow-listed to known push services, https on port 443 only, no IP literals (`PushEndpoint.php`). Social IdP URLs come from config, not users. `logo_uri` and `client_uri` are stored but never fetched server-side.
- **Second factors:** email codes are 6 digits, bcrypt-hashed, short TTL, capped attempts per code, and throttled per email|IP (`EmailCodes.php`, `EmailCodeSignInController.php:95`). TOTP secret and recovery codes use the `encrypted` cast, recovery codes are hashed, and a used-code table blocks replay. Passkeys require user verification and use a single-use session challenge plus the signature counter (`Passkeys.php`).
- **Push approvals:** number matching from 3 choices, a passkey assertion required, atomic pending-to-approved transition with expiry, single-use `approved`-to-`used` collection bound to a session token hash, 2-minute TTL (`Approvals.php`, `ApprovalController::answer`).
- **Account recovery and change:** forgot-password gives a uniform response (`ForgotPasswordController.php:20-63`). Password change or reset ends other sessions, access and refresh tokens, the remember token, and held browser accounts (`EndsOtherSessions.php:51-75`). Social linking to an existing account needs explicit confirmation, and an unverified provider email is refused (`SocialSignIn.php`). Social flows use state, nonce and PKCE with `iss`/`aud`/`nonce` validation.
- **Phone sign-in enumeration:** a non-existent email gets a fake number and a pending/expired flow that looks the same (`PhoneSignInController::ask`).
- **Logging hygiene:** all 28 `Log::` calls reviewed. None logs tokens, codes, OTPs, passwords or phone numbers. Context is ids, client_id, IP and reasons.
- **Mass assignment:** models with `$guarded = []` (ApprovalRequest, AuditLogEntry, EmailVerificationCode, Heartbeat, QrSignIn, SecurityEvent) are only filled from server-built arrays. There is no `$request->all()`, `fill($request…)` or `create($validated)`. `User` is `#[Fillable(['name','email','password'])]` with sensitive columns hidden.
- **Raw SQL:** every `whereRaw`/`selectRaw`/`DB::raw` is parameter-bound or constant.
- **Secrets in repo:** no private keys or API keys (pattern grep clean). `.env.example` has blank secrets. `.dockerignore` excludes `.env*`, `storage/oidc/` and `storage/backups/`.
- **Debug:** `config/app.php` `debug` defaults to false. The prod overlay sets `APP_DEBUG=false`. Preflight fails on debug. OAuth paths render JSON errors.
- **Dynamic client registration:** throttled 20/h/IP, `https` only for web clients, at most 10 redirect URIs, unused clients pruned after 24 h, `none`/basic/post auth only.
- **Staff console:** email allowlist plus required 2FA (`EnsureStaff.php`). All routes are GET and read-only.
- **Supply chain basics:** Dependabot for composer, npm and docker. Docker base pinned to an exact patch (`frankenphp:1-php8.4.27`). Workflow `permissions: contents: read`. Postgres client pinned to the server major. Lockfiles committed.
- **Tests present:** PKCE (wrong/missing verifier, plain refused), redirect mismatch (authorize and token), code replay (access-token half), refresh reuse and cross-client, expiry, chain cap, password-change revocation, end-session allowlist, rate limits on sign-in, reset and registration, security headers, SSRF refusal (`ClientMetadataDocumentTest`, `WhityInstanceTest.php:154`).
