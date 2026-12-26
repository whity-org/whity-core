<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset=".github/assets/banner-dark.png">
    <img alt="Whity — the substrate for running an organisation: identity, permissions, documents, forms and plugins, with every API route already an agent tool." src=".github/assets/banner-light.png" width="100%">
  </picture>
</p>

<p align="center">
  <a href="https://whity.dev">whity.dev</a> &nbsp;·&nbsp;
  <a href="https://docs.whity.dev">docs</a> &nbsp;·&nbsp;
  <a href="https://whity.dev/install">install</a> &nbsp;·&nbsp;
  <a href="https://health.whity.dev">status</a> &nbsp;·&nbsp;
  <a href="https://brand.whity.dev">brand</a>
</p>

# Whity

**Open-source business software for invoices, stock, bookings and approvals, in Arabic and English.**

Whity puts invoices, stock, bookings, documents and approvals in one system, for shops, clinics, salons and offices. It works fully in Arabic and English. AI assistants you set up in Whity prepare work, and ask before anything that can't be undone. It is open source: run it on your own server, or let us host it.

- **Invoices and money** — quotes customers accept online, numbered invoices and credit notes, supplier bills, expenses, double-entry books and reports.
- **Stock** — what you have in each place, batches and expiry dates, stock counts, purchase orders and sales orders.
- **Bookings** — online booking without an account, email reminders, a waitlist and a front desk screen.
- **Documents and forms** — ready templates in both languages, approval routes, and a QR code that shows a document is genuine.
- **Approvals and AI assistants** — one inbox for what is waiting for you. An assistant can never do more than the person it works for.

Not there yet: a till, payroll or manufacturing, and sending invoices to national e-invoicing systems. Whity is not yet version 1.0.

**Try it:** [whity.dev](https://whity.dev) · [Install it on your own server](https://whity.dev/install) · [Create a workspace](https://app.whity.dev/register)

The rest of this page is for developers.

---

# Whity Core

**The open-source, white-labelable multi-tenant platform Whity is built on**

Whity Core is this repository: the business software above, and a foundation for building your own data-driven, multi-tenant applications. It pairs a [FrankenPHP](https://frankenphp.dev/) worker runtime with a logical multi-tenant data model, a hot-loadable plugin system, and a permission-mesh RBAC layer — plus a token-driven design system and a Next.js web app.

> **License:** AGPL for everyone, or a commercial licence: contact us. Whity Core is AGPL-3.0-only with the [Whity Plugin Exception](LICENSE): free software, commercial use permitted, and plugins are yours to license as you wish. If the AGPL doesn't fit your business, a commercial licence is available from **amro@whity.dev**. See [License](#license).

---

## What it is

A single Whity Core deployment serves many tenants from **one shared PostgreSQL database with logical isolation**: every tenant-scoped row carries a `tenant_id`, and isolation is enforced at three layers — the `EnforceTenantIsolation` HTTP middleware (rejects cross-tenant requests before they reach a handler), explicit `tenant_id` predicates bound from `TenantContext` in every handler/repository query (proven per table by a real-engine cross-tenant rejection suite), and the `TenantContext` request lifecycle (resolved from the JWT, locked for the request, reset between requests on persistent workers). A reserved **system tenant** (`tenant_id = 0`) holds platform-level authority.

Domain logic ships as **plugins** dropped into `/plugins/` — discovered, loaded, and (de)registered on the next request with no restart, each wrapped in an error boundary and lifecycle state machine so a faulty plugin can't take down the host.

## Features

Words used below: a **tenant** is one customer's or team's own workspace. **RBAC** means that what a person may do
follows from their role. An **organizational unit (OU)** is a department or branch. A **plugin** adds features without
changing Whity's code. **MCP** is how AI assistants use Whity's API.


- **Logical multi-tenancy** — `tenant_id` isolation enforced at middleware, query-trait, and context layers; system tenant for platform operations.
- **Plugin hot-loading & lifecycle** — drop-in `/plugins/`, discovered via reflection, hot-reloaded on file change, per-plugin error isolation, and `discovered → loaded → active → failed → disabled` lifecycle with a runtime management API (`/api/plugins`).
- **RBAC permission mesh** — `resource:action` permission registry (core + plugin), role hierarchy with permission inheritance, **organizational-unit role inheritance** (roles flow down the OU parent chain), and route-level enforcement.
- **Authentication & 2FA** — JWT in httpOnly cookies, TOTP two-factor with encrypted secrets and recovery codes.
- **Resilient data layer** — worker-scoped PostgreSQL connection manager with health-check, transparent reconnect, and bounded connection lifetime.
- **Operational safety** — graceful worker recycling on a configurable memory ceiling, `/api/health` endpoint reporting worker/memory/DB status (200 healthy, 503 degraded).
- **Design system** — OKLCH design tokens (light + dark, white-label-overridable per tenant) generated from a single source to CSS, JSON, and Dart; shadcn/Radix component library on Tailwind v4.
- **OpenAPI** — schema generated from the routing layer for client/type generation.
- **Tested** — 15,900+ PHPUnit tests (run against both SQLite and real PostgreSQL in CI), 2,300+ Jest component tests, 187 Playwright E2E tests, PHPStan at max level, and a set of standalone CI guards for tenant isolation, driver-dependent boolean reads, undeclared foreign keys, generated-artifact drift and i18n catalogue drift.

## Architecture

```
            Web / Mobile / Desktop clients
                       │  HTTP/REST (JSON, httpOnly-cookie JWT)
                       ▼
        FrankenPHP worker pool  (public/index.php, :8000)
          │  HttpKernel pipeline
          ├─ EnforceTenantIsolation   (TenantContext::resolve from JWT)
          ├─ RbacMiddleware           (route role/permission enforcement)
          ├─ Router                   (core + plugin routes)
          └─ PluginLoader             (reflection discovery + hot-reload + lifecycle)
                       │
                       ▼
        PostgreSQL 15  — single shared DB, logical tenant_id isolation
          (worker-scoped connection pool · explicit tenant_id query predicates)
```

See **[docs/wiki/Architecture.md](docs/wiki/Architecture.md)** for the full request lifecycle, ER diagram, and deployment topology.

## Technology stack

| Layer | Technology |
|-------|-----------|
| Backend runtime | PHP 8.4, FrankenPHP persistent workers |
| Database | PostgreSQL 15 |
| Web client | Next.js 16 (App Router), React 19, TypeScript, Tailwind CSS v4, shadcn/Radix UI |
| Design tokens | OKLCH → CSS / JSON / Dart (generated) |
| 2FA | `spomky-labs/otphp` (TOTP) |
| Mobile / Desktop | Flutter (Dart) — design tokens only (`flutter/whity_tokens`) · Tauri (Rust) — reference desktop template with offline-first sync AND a bundled FrankenPHP host running real, unmodified whity plugins offline, delivered (`templates/tauri-desktop`) |

## Quick start

Pick what you want to do:

| You want to | Start here |
|---|---|
| Try Whity, or run it for your team | [Install Whity](docs/wiki/Whity-CLI.md) ([العربية](docs/wiki/Whity-CLI-ar.md)): two commands and two questions, without this repository |
| Make your own product on it | [Build your product on Whity](docs/wiki/Build-Your-Product.md) ([العربية](docs/wiki/Build-Your-Product-ar.md)), also without this repository |
| Work on Whity's own code | The steps below |

You need [Git](https://git-scm.com/downloads), [Docker](https://docs.docker.com/get-docker/) (open and running)
and [Node.js](https://nodejs.org/en/download) 22 or newer. **You don't need PHP:** the backend, the tests and the
CLI run in containers. On Windows, type these commands in Git Bash, which comes with Git. Ports 1025, 3000,
5432, 8000 and 8025 must be free.

The first time takes 5 to 15 minutes, most of it downloads. The repository alone takes about 660 MB on your disk.

```bash
git clone https://github.com/whity-org/whity-core.git
cd whity-core

# PHP libraries first: the containers use the vendor/ folder this makes and don't start without it
# (on Windows, put MSYS_NO_PATHCONV=1 in front)
docker run --rm -e COMPOSER_MIRROR_PATH_REPOS=1 -e COMPOSER_PROCESS_TIMEOUT=0 -v "$PWD:/app" composer:2 install --ignore-platform-reqs

# The backend and its database. This also makes the tables and the demo accounts.
docker compose up -d --build

# The web app
cd web && npm install && npm run dev
```

When it says `Ready`, open <http://localhost:3000> and sign in as `admin@example.com` with the password `admin123`.
The first page takes a few seconds to build. The web app keeps this terminal: open a second one, in the `whity-core`
folder, for other commands.

To stop, press Ctrl+C there and run `docker compose stop`. To start again, run `docker compose up -d` and
`cd web && npm run dev`; your data is kept. `docker compose down -v` deletes the data.

npm may change `package-lock.json` and a file or two in `web/`. Leave those out of your commits.

- Backend API: <http://localhost:8000> · Health: <http://localhost:8000/api/health>
- Web UI: <http://localhost:3000>
- Seeded accounts (dev): `admin@example.com` / `admin123`, `user@example.com` / `user123`
  (the development stack sets these; change them with the `INITIAL_*_PASSWORD` variables — see Configuration).
  These demo accounts exist **only under `APP_ENV=development`**. Every environment gets the
  bootstrap administrator instead — `system@whity.local` by default, or whatever
  `INITIAL_SYSTEM_ADMIN_EMAIL` names.

## Configuration

Environment variables (defaults shown are for development; **production fails fast** on a missing/weak `JWT_SECRET` or `ENCRYPTION_KEY`):

| Variable | Purpose | Default (dev) |
|----------|---------|---------------|
| `DB_HOST` / `DB_PORT` / `DB_NAME` / `DB_USER` / `DB_PASSWORD` | PostgreSQL connection | `postgres` / `5432` / `whity_core` / `whity` / `whity_dev` |
| `JWT_SECRET` | JWT signing secret (≥ 32 chars required outside development) | dev fallback |
| `ENCRYPTION_KEY` | AES key for stored TOTP 2FA secrets (required outside development) | dev fallback |
| `CORS_ALLOWED_ORIGINS` | Comma-separated allowlist (credentials reflected only on match) | `http://localhost:3000` |
| `APP_ENV` | `development` relaxes the prod guards above | `development` |
| `FRANKENPHP_WORKERS` / `MAX_REQUESTS` | Worker pool size / requests before recycle | `8` / `500` |
| `WORKER_MEMORY_LIMIT_MB` | Memory ceiling that triggers graceful worker recycling | `128` |
| `DB_CONNECT_TIMEOUT` / `DB_MAX_LIFETIME` / `DB_PING_INTERVAL` | Connection-pool tuning (seconds) | `5` / `1800` / `5` |
| `WEB_QUERY_TIMEOUT` / `WEB_LOCK_TIMEOUT` | How long one query of a web request may run / wait for a lock (`0` = no limit). Jobs, commands and migrations are never limited by these | `25s` / `5s` |
| `INITIAL_ADMIN_PASSWORD` / `INITIAL_USER_PASSWORD` / `INITIAL_SYSTEM_ADMIN_PASSWORD` | Seed passwords (random if unset). Applied only when the account is created — an existing password is never rewritten | — |
| `INITIAL_SUPERUSER_PASSWORD` | Seeds the system-tenant (id 0) superuser `superuser@example.com`, which can manage global base roles and every tenant (random if unset) | — |
| `INITIAL_SYSTEM_ADMIN_EMAIL` | Address of the bootstrap (system-tenant) administrator. Set it to a mailbox you control — the default is unroutable, so it can never receive a password reset | `system@whity.local` |

See [.env.example](.env.example).

## CLI

Run inside the FrankenPHP container (`docker exec whity_frankenphp php …`):

```bash
php public/index.php migrate run        # run pending migrations
php public/index.php migrate rollback   # roll back the last migration
php public/index.php seed               # seed default tenant/roles/bootstrap admin
php public/index.php seed --with-fixtures  # …plus the *@example.com demo logins
php public/index.php seed --with-document-demo # a faculty + routed documents to
                                        #   click through; off by default in every
                                        #   environment (docs/wiki/CLI_REFERENCE.md)
php public/index.php generate:openapi   # regenerate public/openapi.json

php bin/whity-cli migrate|seed|plugin|tenant # status/manage migrations, seeding, plugins, tenants
```

## Project structure

```
whity-core/
├── public/index.php          Entry point + FrankenPHP worker loop + route wiring
├── src/
│   ├── Core/                 PluginLoader, lifecycle, Router, Hooks, RBAC registry, TenantContext
│   ├── Auth/                 JWT, RoleChecker, TOTP/2FA, cookies
│   ├── Http/                 HttpKernel, RbacMiddleware, EnforceTenantIsolation
│   ├── Api/                  REST handlers (users, roles, permissions, tenants, OUs, plugins, health, 2FA)
│   ├── Database/             Connection manager, Seeder
│   ├── Cli/ · Console/       CLI + OpenAPI generator
│   └── design/tokens/        base.json → generated CSS/JSON/Dart
├── plugins/                  Hot-loadable plugins (+ HelloWorld example)
├── database/migrations/      Schema migrations
├── tests/                    PHPUnit (Unit, Integration, Security, real-engine)
├── web/                      Next.js admin UI (+ Playwright E2E in web/e2e/)
└── docs/wiki/                Architecture, RBAC, tenancy, plugins, design system
```

## Testing

The PHP toolchain lives only in Docker (there is no `php` on a typical Windows
dev box), so `scripts/ci-local.sh` runs the GitHub-Actions PHP jobs locally,
step for step, in a Linux container that carries the same PHP 8.4 + extension
set + `pcov` the workflow uses.

```bash
scripts/ci-local.sh phpstan        # just PHPStan (~2 min warm) — the usual culprit
scripts/ci-local.sh unit           # the "Unit, static analysis & plugin smoke (SQLite)" job:
                                   #   phpunit+coverage, coverage floor, OpenAPI drift,
                                   #   phpstan, plugin smoke, tenant guards
scripts/ci-local.sh pg             # the "Migrations + Integration + Security on real
                                   #   PostgreSQL" job, against a throwaway Postgres
scripts/ci-local.sh all --clean    # both, against a pristine export of HEAD

# Web (runs natively, no container needed)
cd web && npx tsc --noEmit && npx jest
cd web && npm run test:e2e         # E2E, against a running stack
```

Pass `--clean` before pushing: it runs against a `git archive` of HEAD, so
untracked-but-gitignored files (e.g. a local `plugins/PluginStore/`) cannot
add errors CI will never see. `--fresh` rebuilds the image and drops the
cached `vendor/` + PHPStan volumes.

`scripts/ci-local.sh` mirrors `.github/workflows/automated-tests.yml` — when
that workflow changes, update the script in the same PR. A local runner that
has drifted from CI is worse than none, because it reports confident false
greens.

CI runs these same jobs plus Playwright E2E on every PR.

## Documentation

- [Architecture](docs/wiki/Architecture.md) — runtime, request lifecycle, ER diagram, deployment
- [Permission System](docs/wiki/PERMISSION_SYSTEM.md) · [Tenant Isolation](docs/wiki/TENANT_ISOLATION.md) · [Hook System](docs/wiki/HOOK_SYSTEM.md)
- [Build your product on Whity](docs/wiki/Build-Your-Product.md) ([العربية](docs/wiki/Build-Your-Product-ar.md)) — your first plugin, with a screen, on a running Whity · [Plugin Development](docs/wiki/Plugin-Development.md) ([العربية](docs/wiki/Plugin-Development-ar.md)) — how a plugin works inside (with the `HelloWorld` example)
- [Design System](docs/wiki/Design-System-Overview.md) · [Component Library](docs/wiki/Component-Library.md) · [UI Patterns](docs/wiki/UI-Patterns.md)
- [Install Whity](docs/wiki/Whity-CLI.md) · [Installation from source](docs/wiki/Installation.md) · [CLI Reference](docs/wiki/CLI_REFERENCE.md) · [Deployment Guide](docs/wiki/DEPLOYMENT_GUIDE.md) · [Go-Live Checklist](docs/wiki/Go-Live-Checklist.md) — the project's own pass/fail gate for what's still outstanding before a production launch
- [CONTRIBUTING.md](CONTRIBUTING.md) · [SECURITY.md](SECURITY.md)

## Roadmap

Core platform — **delivered**: FrankenPHP runtime, plugin hot-loading + lifecycle, RBAC (registry, hierarchy, OU inheritance), multi-tenant isolation, feature flagging system, 2FA, design system, developer docs, an E2E test suite, the organizational-unit hierarchy visualizer (tree + graph views in the OU Management Hub), self-service user profile management, and the family-relations module (Persons/Relations graph — [ADR 0002](docs/adr/0002-family-relations-management.md)).

Under consideration: a maintained first-party mobile client — Flutter currently ships only the design-tokens package (`flutter/whity_tokens`) for downstream apps to consume, not a Whity-authored mobile UI. Desktop is no longer planned as Electron: `templates/tauri-desktop` already delivers a working Tauri (Rust) reference app with offline-first sync, plus a bundled FrankenPHP host that runs real whity plugins offline (see the template's own README). See [open issues](https://github.com/whity-org/whity-core/issues).

Embedding an n8n workflow engine was **deferred, not adopted** — [ADR 0008](docs/adr/0008-defer-n8n-external-automation-surface.md) reframes automation around MCP (any orchestrator that speaks MCP, including n8n, can already call every permission-gated API route).

## License

**AGPL for everyone, or a commercial licence: contact us.** You choose which applies to you:

- **The AGPL**, free of charge, for everyone (below).
- **A commercial licence** for Whity Core, if you can't or don't want to meet the AGPL. For example, you may want to keep changes to the core private while offering it over a network, or ship it inside a product on other terms. Contact **amro@whity.dev**. The [CLA](CLA.md) is what lets us offer this.

**[AGPL-3.0-only with the Whity Plugin Exception](LICENSE)** — genuine free software. Run it, modify it, deploy it, sell services around it. If you modify Whity Core and offer it to users over a network, you owe those users your source; that is the whole of the bargain.

**Plugins are exempt.** The plugin boundary — `whity/plugin-sdk` on the PHP side, `@whity/ui` and friends on the client side — is MIT. A plugin that depends only on those is not a derivative work of the core, and you may license and sell it on any terms you choose. See the [Whity Plugin Exception](LICENSE) and [NOTICE](NOTICE).

The **Whity name** is protected even though the code is free — fork freely, rename when you do. See [TRADEMARK.md](TRADEMARK.md).

Contributing? Sign the [CLA](CLA.md) in your first pull request.

The Commons Clause that previously accompanied this licence has been withdrawn in full. It forbade commercial use, which made Whity neither open source nor safely adoptable, and contradicted the AGPL text it was attached to.

For a commercial licence, or any licence other than the AGPL: **amro@whity.dev**

## Team

| Who | Looks after | Write to |
| --- | --- | --- |
| **Amro Saleh** | Founder, maintainer and copyright holder: the product and the code, commercial licences, offers, business and trademark permissions | amro@whity.dev |

## Getting help

- 🐛 [Issues](https://github.com/whity-org/whity-core/issues) · 💬 [Discussions](https://github.com/whity-org/whity-core/discussions) · 🔒 [SECURITY.md](SECURITY.md)
