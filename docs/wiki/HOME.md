# Whity Core Framework

Welcome to the Whity Core documentation.

## Quick Links

- **[Install Whity](Whity-CLI.md)** ([العربية](Whity-CLI-ar.md)) — Start here if you want to use Whity: your own server, step by step
- **[Installation from source](Installation.md)** — For developers: run it with Docker Compose, or deploy the published images
- **[Setup pitfalls](Setup-Pitfalls.md)** — Config problems people hit running Whity, and the fix for each
- **[Architecture](Architecture.md)** — How a request flows through the worker, the plugin loader and the tenant context
- **[Plugin Development](Plugin-Development.md)** ([العربية](Plugin-Development-ar.md)) — Build plugins
- **[Public forms for plugins](Plugin-Public-Forms.md)** — Take anonymous form submissions with no proxy
- **[Signing in from a plugin's own app](Plugin-Sign-In-Exchange.md)** — Swap a one-time code for a token before there is a session
- **[Translatable fields for plugins](Plugin-Localized-Text.md)** — Keep a plugin's data in Arabic and English

## System documentation

- **[Architecture](Architecture.md)** — Full system guide: request lifecycle, plugins, RBAC, multi-tenancy, schema, deployment (start here).
- **[Running headless](Headless.md)** — Your own frontend on the API and MCP: deploying without the bundled admin, `CORS_ALLOWED_ORIGINS` + `FRONTEND_URL`, cookie vs token-mode auth, OpenAPI discovery.
- **[Marketplaces](Marketplaces.md)** — One workspace runs a platform others sell on: joining, deciding about vendors, rules, plans, commission, permissions and events.
- **[REST API reference](REST-API-Reference.md)** — The map of the API: signing in, refusals, limits, every area, and the [rendered reference](https://docs.whity.dev/api/) of every operation.
- **[API keys](API-Keys.md)** — Call the API from another program: making a key, what it can reach, safe repeats with `Idempotency-Key`, limits and refusals.
- **[Loyalty](Loyalty.md)** — Stamps, points, tiers and rewards: setting up, the counter, what customers see, the ledger.
- **[Webhooks](Webhooks.md)** — Tell another program when something happens here: the events, checking the signature, retries, the worker.
- **[Printers](Printers.md)** — Print from a browser or phone on a printer in the shop or office: connecting a computer, who may print, what happens to a print.
- **[Data feed](Data-Feed.md)** — Let Power BI, Excel or Tableau read the workspace's figures over OData: feed keys, datasets, filters, paging and limits.
- **[Taking customers' payments](Payments.md)** — Gateways and cash, booking deposits, refunds, the API and events, writing a gateway plugin.
- **[AI models](AI-Models.md)** — Anthropic and Google keys (operator and workspace), the local runner, which model answers, usage, and the `Ai\Models` SDK service.
- **[KPI period calendars](KPI-Period-Calendars.md)** — KPIs by term, semester or fiscal year, KPIs for a unit and the units beneath it, and the `Metrics\PeriodCalendars` SDK service.
- **[Permission System](PERMISSION_SYSTEM.md)** — RBAC permissions, registry, role hierarchy, enforcement.
- **[Tenant Isolation](TENANT_ISOLATION.md)** — Multi-tenancy, `TenantContext`, query scoping.
- **[Monetization & Metering](Monetization-and-Metering.md)** — Entitlements → plans → subscriptions → payment wall → rate limits: the one runtime access gate, per-tenant enforcement modes, and plan-driven throughput (the operator never walls themselves).
- **[The menu, opening hours and coupons](Menu-And-Opening-Hours.md)** — What a workspace sells, with add-ons, photos, hours and coupons, and its public menu page.
- **[Customer sign-up for a workspace](Customer-Signup.md)** — Let customers join one workspace on their own: Off / Approval required / Open, customer-safe starting roles, allowed email domains, the approval queue, and how it differs from platform sign-up.
- **[Sign in with Google (SSO)](SSO-Google-Setup.md)** — End-to-end federated sign-in setup: Google OAuth client, provider config, trust tiers, first-login behaviour, troubleshooting.
- **[Sign in only with an identity provider](Whity-ID-Only-Sign-In.md)** — Turn password sign-in off so everyone signs in and up through the server's provider (Whity ID on app.whity.dev), and the break-glass that turns it back on.
- **[Email (SMTP) Setup](Email-SMTP-Setup.md)** — Configure outbound email end to end: cPanel/SMTP credentials, the `mail.*` settings + write-only encrypted password, local Mailpit testing, troubleshooting.
- **[Hook System](HOOK_SYSTEM.md)** — Plugin event/extension mechanism.
- **[Offline PHP plugin host](../../templates/tauri-desktop/README.md#the-offline-php-plugin-host)** — the Tauri desktop template's bundled FrankenPHP process that runs real, unmodified whity plugins fully offline (discovery, hooks, RBAC), plus `Whity\Sdk\Testing\OfflinePluginHostConformanceTestCase` (see `sdk/README.md`) for proving your own plugin works there.
- **[Desktop plugin releases](Desktop-Plugin-Releases.md)** — the `bin/desktop-plugin-release` pipeline that source-obfuscates a plugin, packages it in the shape the desktop installer requires, and catalogues it in `desktop_plugin_releases` for `GET /api/desktop-plugins`.
- **[Plugin Dashboard](Plugin-Dashboard.md)** — Setup points on Finish setting up and dashboard widgets (stat, list, chart, actions) from a plugin (SDK 1.115).
- **[Easy Mode for Plugins](Plugin-Easy-Mode.md)** — Big actions, what is next and easy versions of a plugin's screens in easy mode, and light or dark from a plugin (SDK 1.252).
- **[Workspace Templates](Plugin-Workspace-Templates.md)** — Ready starts for one kind of business, applied as the person choosing them, with a paid plugin offered on trial (SDK 1.116).
- **[Plugin UI Blocks](Plugin-UI-Blocks.md)** — Server-driven UI: the platform-neutral block contract (display / data-bound / interactive) plugins declare and each platform renders.
- **[Plugin Web Extensions](Plugin-Web-Extensions.md)** — A code plugin's own React screens, compiled into the web app and rendered inside Whity's shell, with their own addresses.
- **[Plugin Data Types](Plugin-Data-Types.md)** — `registerDataType`: a plugin declares its records' lifecycle (trashed ≠ retired) and reference graph as data; core owns the guard evaluation, the refusals, and the generated trash/restore/retire surface.
- **[Family Relations](RELATIONS.md)** — Person-node graph, relationship types, the relations API + admin hub.
- **[Document & Label Designer (removed)](Document-Designer.md)** — The old canvas designer was replaced by the document editor in 0.2.20: what the upgrade converts, what it leaves out, and what happens to documents issued from it.
- **[Document themes](Document-Themes.md)** — How a document's print colour and letterhead are chosen: Whity's standard theme, the workspace's themes and the document's own overrides, frozen when a template is published.
- **[Document Render Service](Document-Render-Service.md)** — Operating the optional `whity_render` PDF tier: the published `ghcr.io/<repo>/render` image, why its tag must match the app's, the memory a render actually costs, and the settings that bound it.
- **[Compatibility for products built on Whity](Downstream-Compatibility.md)** — What stays the same across minor releases (route manifest, nav ids, the #2386 variables and settings, theming keys), how removals are announced, and what can be themed today.
- **[Same-origin setup](Same-Origin-Setup.md)** — Whity and another app on one origin behind Caddy: paths, cookies, CSRF, SSO, client IP and the service worker (#2386).
- **[Build your product on Whity](Build-Your-Product.md)** ([العربية](Build-Your-Product-ar.md)) — From an empty folder to your own product running on a real Whity: `whity new`, `whity dev`, your screen, your brand (WHIT-1724).
- **[Brand your product: skins](Brand-Your-Product.md)** — Your colour, fonts, logo, menu, sign-in and words in one folder, with three sample brands, and how a product with many screens moves to it (WHIT-1738).
- **[Product file](Product-File.md)** — one `product.json` that sets a product's name, theme, home page, hidden menu items and default settings, without ever overwriting an administrator (WHIT-1723).
- **[Stable routes and ids](Stable-Routes-And-Ids.md)** — The route manifest at `/web-build/routes.json` and the nav and settings ids that stay the same across minor releases (#2386).
- **[Hiding pages](Hiding-Pages.md)** — Remove menu items and Settings pages from an installation by id (`navigation.hidden_ids`, `WHITY_HIDDEN_NAV_IDS`); their routes answer 404 (#2386).
- **[Home page and back link](Home-Page-And-Back-Link.md)** — Where people land after signing in (`navigation.home_path`, `WHITY_HOME_PATH`) and an optional link back to the product Whity runs beside (#2386).
- **[Operator credit](Operator-Credit.md)** — A line beside "Built on Whity" that names who runs the installation (`branding.credit_label`, `WHITY_CREDIT_LABEL`).
- **[Navigation Customization](Navigation-Customization.md)** — Design for a customizable sidebar: tenant default layout + per-user overrides gated by a tenant setting; server resolves RBAC ∩ tenant ∩ user.
- **[Internationalization](Internationalization.md)** — Translation keys derived from the code that renders them: `t('key', 'English')` → extracted catalogue → seeded rows → the console where a translator closes the gap. Includes the CI drift gate and how dynamic keys are declared.
- **[Feature Flags](Feature-Flags.md)** — The `SettingsRegistry`-based capability toggle mechanism: how a flag gates code, the generic admin page, the recipe for adding a new one, and the current inventory.

## Contributing

- **[Development Workflow](Development-Workflow.md)** — How work is planned and shipped: the Instruction Set (IS) and the Tasker flow (`WC-XX` numbering, task lifecycle, parallel execution).
- **[Testing Against PostgreSQL](Testing-Against-PostgreSQL.md)** — Closing the SQLite/PostgreSQL dialect gap: how to point core's and a plugin's suites at a real engine, and the catalogue of differences that pass silently on SQLite.
- **[Package Releases](Package-Releases.md)** — How the publishable packages (`@whity/ui`, the PHP plugin SDK) are versioned and released: monorepo + independently-versioned packages, changesets, version-gated publish.
- **[CONTRIBUTING.md](../../CONTRIBUTING.md)** — Dev setup, coding standards, testing, and the PR process.
- **[Plugin Development](Plugin-Development.md)** — Build plugins against `PluginInterface`.

## What is Whity Core?

Whity Core is a white-labeled multi-tenant PHP 8.4 framework for SaaS applications, served by FrankenPHP persistent workers over a shared PostgreSQL database.

**Features:**
- ✅ Multi-tenant (shared PostgreSQL, tenant isolation via `tenant_id` + request-scoped context)
- ✅ Extensible plugins (auto-discovery, hot-reload, lifecycle isolation)
- ✅ Built-in RBAC security (`resource:action` permissions, role hierarchy)
- ✅ FrankenPHP persistent workers

**Status:** `0.2.8`, pre-1.0. It runs a live deployment, but the API is not frozen — a minor
version can still change route shapes and schema. Pin an exact version, and read
[Core Update](Core-Update.md) before upgrading.

## Getting Started

Whity Core is a deployed application, not a library you pull into another project — there is
no `amroksaleh/whity-core` package on Packagist. Clone it and bring the stack up:

```bash
git clone https://github.com/whity-org/whity-core.git
cd whity-core
composer install     # on the HOST first — the dev image ships no vendor/, and db-init exits 255 without one
docker compose up
```

See [Installation](Installation.md) for the environment variables, the `db-init` bootstrap and
the first-run seed.

To deploy rather than develop, the release pipeline publishes versioned images —
`ghcr.io/whity-org/whity-core`, `…/web`, and the optional `…/render` — whose tags must match
each other. See [Deployment Guide](DEPLOYMENT_GUIDE.md) and [Core Update](Core-Update.md).

## License

AGPL for everyone, or a commercial licence: contact us. Whity Core is AGPL-3.0-only with the Whity Plugin Exception (free software; plugins MIT). A commercial licence is available for anyone the AGPL doesn't suit.

Commercial licensing, offers and meetings: amro@whity.dev

## Team

- **Amro Saleh** (amro@whity.dev): founder and maintainer; the product and the code, commercial licences, offers, business and meetings.
