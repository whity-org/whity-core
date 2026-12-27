# Contributing to Whity Core

Thank you for contributing! This guide covers everything you need to set up a
development environment, follow the project's conventions, and get a change
merged. Read it in full before your first contribution.

For the high-level design, see [README.md](README.md) and the
[Architecture wiki](docs/wiki/Architecture.md). For plugin authoring
specifically, see [Plugin Development](docs/wiki/Plugin-Development.md). For how
work is planned and tracked — the Instruction Set and the Tasker flow (`WC-XX`
numbering, task lifecycle, parallel execution) — see
[Development Workflow](docs/wiki/Development-Workflow.md).

## Table of Contents

- [License](#license)
- [Development Environment Setup](#development-environment-setup)
- [Git Workflow](#git-workflow)
- [Code Standards](#code-standards)
- [Testing Requirements](#testing-requirements)
- [Pull Request Process](#pull-request-process)
- [Architecture Decision Records (ADRs)](#architecture-decision-records-adrs)
- [Architecture Principles (Quick Reference)](#architecture-principles-quick-reference)
- [Further Reading](#further-reading)

## License

Whity Core is **AGPL-3.0-only with the [Whity Plugin Exception](LICENSE)**.

Before your first contribution is merged, sign the **[CLA](CLA.md)** by adding
a line to [CONTRIBUTORS.md](CONTRIBUTORS.md) in your pull request. You keep your
copyright; you grant permission to relicense, which is what keeps commercial
licensing possible. It takes a minute and it never expires. The reasoning is
spelled out in full in [CLA.md](CLA.md) — including why declining is a
legitimate choice.

Writing a **plugin** rather than changing the core? You need none of this. The
plugin boundary is MIT and your plugin is yours, including commercially.

Security issues must **not** be filed as public issues — follow
[SECURITY.md](SECURITY.md) instead.

## Development Environment Setup

Whity Core runs on **Docker** (FrankenPHP + PostgreSQL). There is **no assumed
native PHP install** — all backend commands run inside the `whity_frankenphp`
container, and CI installs PHP 8.4 only to run the test suite. You do not need
PHP on your host machine to develop the backend.

### Prerequisites

- Docker + Docker Compose
- Node.js 22 and npm (CI uses Node 22 — for the `web/` Next.js frontend)
- `make` (optional but convenient — see the [Makefile](Makefile))

### 1. Configure environment variables

Copy the example env file and adjust as needed:

```bash
cp .env.example .env
```

The variables consumed by [`docker-compose.yml`](docker-compose.yml) and
[`bin/whity-cli`](bin/whity-cli) are:

| Variable           | Purpose                                                              | Dev default                            |
| ------------------ | -------------------------------------------------------------------- | -------------------------------------- |
| `APP_ENV`          | Application environment (`development`, `production`, ...).          | `development`                          |
| `DB_USER`          | PostgreSQL user.                                                     | `whity`                                |
| `DB_PASSWORD`      | PostgreSQL password.                                                 | `whity_dev`                            |
| `DB_NAME`          | Database name.                                                       | `whity_core`                           |
| `DB_HOST`          | DB host (`postgres` inside Docker; `localhost` from the host).       | `postgres`                             |
| `DB_PORT`          | PostgreSQL port.                                                     | `5432`                                 |
| `JWT_SECRET`       | Secret used to sign/verify JWTs. **Required outside development.**   | `dev_secret_key_change_in_production`  |
| `ENCRYPTION_KEY`   | AES-256-CBC key for stored TOTP 2FA secrets. **Must be identical** across setup/confirm/login. **Required outside development.** | `dev_encryption_key_change_in_production` |
| `CORS_ALLOWED_ORIGINS` | Comma-separated browser-origin allowlist. The request `Origin` is reflected (with credentials) only on an exact match — never `*`. | `http://localhost:3000` |
| `WORKER_MEMORY_LIMIT_MB` | Per-worker memory ceiling; crossing ~90% triggers graceful worker recycling. | `128` |
| `INITIAL_ADMIN_PASSWORD` / `INITIAL_USER_PASSWORD` / `INITIAL_SYSTEM_ADMIN_PASSWORD` | Seed/system-admin passwords. If unset, a random password is generated and printed **once** to the log — there is no hardcoded fallback. | _(random)_ |
| `INITIAL_SUPERUSER_PASSWORD` | Seeds the system-tenant (id 0) superuser `superuser@example.com` — a system-tenant admin that can manage global base roles and every tenant. Same random-if-unset / no-hardcoded-fallback behaviour. | _(random)_ |

Outside `APP_ENV=development`, the app **fails fast** if `JWT_SECRET` or
`ENCRYPTION_KEY` is unset/empty, or if `JWT_SECRET` is shorter than 32
characters. Never commit real secrets — `.env` is git-ignored.

Connection-pooling knobs for the persistent FrankenPHP workers
(`DB_CONNECT_TIMEOUT`, `DB_MAX_LIFETIME`, `DB_PING_INTERVAL`) and worker tuning
(`FRANKENPHP_WORKERS`, `FRANKENPHP_TIMEOUT`, `MAX_REQUESTS`) are documented
inline in `docker-compose.yml`; the defaults are fine for local development.

### 2. Start the stack

Using `make` (preferred):

```bash
make backend   # docker-compose up (FrankenPHP on :8000 + PostgreSQL on :5432)
make setup     # docker-compose up -d, then initialize the DB (scripts/init-db.sh)
make dev       # start backend AND the Next.js frontend together (dev-server.sh)
make help      # list all targets
```

Or directly:

```bash
docker-compose up        # foreground
docker-compose up -d     # detached
```

The backend is served at <http://localhost:8000> and exposes a health check at
`http://localhost:8000/api/health`.

### 3. Initialize the database (migrations + seed)

`make setup` and `make db-init` run [`scripts/init-db.sh`](scripts/init-db.sh),
which creates the database, runs migrations, and seeds default data inside the
running container. The underlying commands are:

```bash
# Run pending migrations (inside the FrankenPHP container)
docker exec whity_frankenphp php bin/whity-cli migrate run

# Seed default data
docker exec whity_frankenphp php public/index.php seed
```

> `php bin/whity-cli <cmd>` and `php public/index.php <cmd>` are equivalent
> entry points for `migrate` and `seed` (both dispatch to
> `Whity\Cli\CliRunner`). See the [CLI Reference](docs/wiki/CLI_REFERENCE.md)
> for `migrate status`, `migrate rollback`, and the `plugin` / `tenant`
> commands.

> The `admin@example.com` / `user@example.com` / `superuser@example.com` logins
> are **development-only**: the seeder creates them under `APP_ENV=development`
> (the compose default) or with an explicit `seed --with-fixtures`. Every
> environment gets the bootstrap administrator instead — `system@whity.local`,
> or whatever `INITIAL_SYSTEM_ADMIN_EMAIL` names.

Core migrations are tracked in the `core_schema_migrations` table; plugin
migrations must use the standard `schema_migrations` table (see
[Architecture Principles](#architecture-principles-quick-reference)).

### 4. Frontend (Next.js) setup

The web client lives in [`web/`](web). It is **Next.js 16 + React 19** — newer
than most training data — so always read the relevant guide in
`web/node_modules/next/dist/docs/` before writing frontend code, as noted in
[`web/AGENTS.md`](web/AGENTS.md).

The JS side is an **npm workspace** (`web` + the shared UI library
`packages/ui`, published as `@whity/ui`). There is a **single lockfile at
the repo root** — always `npm ci` at the **root**, never inside `web/`. A
`web/`-level install leaves `web/node_modules/next` absent and Turbopack fails
with `couldn't find next/package.json`. If you have a stale `web/node_modules`
from before the workspace migration, delete it and reinstall at the root.

`web` carries a `valibot` devDependency that **no source file imports**. Do not
"clean it up" (WC-609). From 5.4.1 onward `@hookform/resolvers` declares every
validation library it can bridge as an optional peer, including
`@typeschema/main`, whose own optional-peer chain (`@typeschema/valibot@0.14.0`
→ `valibot@^0.39.0`) contradicts the resolvers' `valibot@^1` peer. npm walks
optional peers when it builds the tree, so a fresh resolve — Dependabot's
updater, or any `npm install` without an intact lockfile — dies with
`ERESOLVE ... Found: valibot@0.39.0`. Pinning a real `valibot@^1` in the
workspace settles the edge before the `@typeschema` chain is ever considered.
`overrides` do **not** work here: npm does not apply them to `peerOptional`
edges. Drop the pin once `@hookform/resolvers` stops advertising the abandoned
`@typeschema` packages.

```bash
npm ci                    # clean install of ALL workspaces, from the repo root
npm run dev -w web        # dev server on http://localhost:3000
# Component galleries (Storybook), decoupled from the app:
npm run storybook -w @whity/ui   # UI primitives  → :6006
npm run storybook -w web              # app components → :7007
```

The frontend proxies its relative `/api/*` calls to the backend at
`http://localhost:8000` via the catch-all route handler
(`web/app/api/[...path]/route.ts`), so the backend stack must be running for the
UI to work. See [`web/README.md`](web/README.md) for seeded test accounts and
known-bug notes.

## Git Workflow

### The two long-lived branches

`develop` is where work lands. `main` is the release line.

```
feature/… ──▶ develop ──▶ main ──▶ tag v0.x.y
                 │           │
             staging     releases + patches
```

- **Open PRs against `develop`.** It is the default branch, so a PR opened with
  no explicit base already targets it.
- **`main` receives a release branch cut from `develop`** when a release is
  being cut, plus direct bug-fix PRs for anything that must ship without
  waiting for the rest of `develop`.
- **Releases are cut by the pipeline, not by hand.** One workflow dispatch, on
  the owner's word; the merges, the tag, the images, the GitHub Release and the
  back-merge are automatic. See [Cutting a release](#cutting-a-release) below.

Both branches are protected identically: a PR is required, and `CI gate`,
`CodeQL` and `Semgrep SAST (PHP + JS/TS)` must pass. Neither accepts a direct
push, force-push or deletion — including from admins. `CI gate` is one job that
depends on every other job in `automated-tests.yml` and reports a single
verdict, because the individual jobs are path-filtered and a required check that
never reports would block a PR forever.

### Cutting a release

Only a release into `main` needs the owner. On their word, run **Actions →
Release — prepare** with a version (`0.2.2`, no leading `v`). Nothing else is
manual (WHIT-1340).

```
  owner's word → run "Release — prepare" with a version
        │
        ▼
  release/X.Y.Z (cut from develop)
        │  folds changelog.d/ into CHANGELOG.md, bumps CoreVersion,
        │  regenerates openapi.json + the typed client, versions npm packages
        ▼
  release/X.Y.Z ──PR──▶ main     auto-merge, merge commit, once main's
        │                        required checks pass
        ▼
  release.yml sees main move and:
    · skips the suites the release PR's CI already passed on this tree
    · runs migrate + seed + idempotency on real PostgreSQL
    · builds + pushes the app, web and render images (registry layer cache)
    · smoke-tests the PUBLISHED images (/login 200, /api/health ok)
    · tags main as vX.Y.Z            ← only now, after everything passed
    · creates the GitHub Release
    · moves `product-v1` to it (see below)
    · opens the back-merge PR into develop, auto-merge armed
```

Why it is shaped this way:

- **The release PR goes straight to `main`.** That freezes the release at the
  develop commit it was cut from: what lands on develop afterwards waits for the
  next one. Until v0.2.31 the bump went through develop's merge queue first and
  a second PR promoted develop to main (`release-promote.yml`, retired), two
  hand merges and 56 minutes in all; now the release is tagged in about 25.
- **Auto-merge, not a relaxed branch.** `main` and `develop` still refuse direct
  pushes from everyone, admins included. Auto-merge merges only once the
  required checks pass, so the dispatch is the only approval the release needs.
  It is armed with the release token: a merge made with `github.token` would
  not start `release.yml`.
- **No suite runs twice on the same code.** A PR into `main` runs every suite,
  with coverage. When `scripts/release-equivalence.sh` finds that green run on
  the release commit's exact tree, `release.yml` skips PHPUnit, PHPStan, the
  plugin guards and the frontend suites; when it cannot prove it, they run. Its
  header spells out what counts.
- **The tag is created last**, after the suite, the image builds and the smoke
  test. Releases are immutable, so a tag orphaned by a failed build cannot be
  moved — the next attempt would need a new version number for a failure that
  had nothing to do with the code. Creating it at the end makes a failed run
  simply re-runnable.
- **Pushing to `main` does not always release.** `release.yml` only proceeds
  when `v` + `CoreVersion::VERSION` has no tag yet, so ordinary fixes can land
  on `main` without publishing anything.
- **`product-v1` moves only here.** Products built on Whity run
  `product-images.yml` and `product-update.yml` in their own repositories, with
  their own token, at that tag. Never move it by hand: to undo a bad change,
  release a fix. A change that would break them needs a `product-v2`.
- **Merge commits, never squashes**, for the release PR and the back-merge. A
  squash creates a commit that exists nowhere on the other branch, leaving the
  branches permanently divergent and turning every later release into a
  conflict. The workflows set the method themselves.
- **Regeneration happens in CI, not on a laptop.** `generate:openapi` runs the
  live router, so a locally-installed plugin publishes its routes into core's
  public contract. A clean CI checkout has only the in-tree plugins.

Pushing a `vX.Y.Z` tag by hand still works, as an escape hatch for re-running a
release whose publish step failed.

**The back-merge PR comes from a branch off `develop`.** `release.yml` builds
`chore/back-merge-vX.Y.Z` as a merge of `develop` and `main`, opens the PR from
it and arms auto-merge, so develop's merge queue merges it (with a merge
commit) once its checks pass. It carries the release commit, the version bump
and dated CHANGELOG, to develop; any other file means `main` carries something
that never went through `develop` (a hotfix), and the PR says so. Until v0.2.17
the PR's head was `main` itself, which strict protection (enforced for admins)
let merge only while `develop` had not moved, so most back-merges had to be
rebuilt by hand. If the two branches conflict, the job stops and asks for a
person; the release is already published by then, and the next **Release —
prepare** refuses to run until the back-merge has landed, because the release
PR could not otherwise be up to date with `main`.

#### The release token

Every PR the pipeline opens (the release PR and the back-merge) needs its CI
to run before it can merge, and the release PR's merge must be made by the
release token: a merge made with `github.token` starts no workflow, so
`release.yml` would never run. Without a release token, auto-merge is not armed
and someone merges the release PR by hand. GitHub holds the workflow
runs of a PR opened with the built-in `github.token` until someone with write
access approves them, so with no release token configured each release PR sits
at **Approve workflows to run**. The jobs still work, and each one's summary
names the PR waiting for approval.

To make release PRs start their CI on their own, give the workflows a release
token. Use **one** of these:

- **A GitHub App (preferred).** It is not tied to a person and its tokens last
  one hour. Create an App owned by the account that owns the repository, with
  repository permissions **Contents: Read and write**, **Pull requests: Read
  and write** and **Workflows: Read and write**, and no webhook. Install it on
  this repository only. Then add its **Client ID** as the Actions *variable*
  `RELEASE_APP_CLIENT_ID` and a generated private key as the Actions *secret*
  `RELEASE_APP_PRIVATE_KEY`.
- **A fine-grained personal access token.** Scoped to this repository only,
  with the same three permissions, stored as the Actions secret
  `RELEASE_TOKEN`. Release PRs are then authored by that person, and the token
  stops working when it expires or they leave.

Workflows is needed because a back-merge can carry a workflow-file change made
on `main`. The App wins when both are configured.

### Branch naming

Branches follow `type/WC-XX-short-description`, where `WC-XX` is the tracking
issue/task ID:

```
feature/WC-7-memory-management
docs/WC-31-contributing-guide
fix/WC-42-tenant-leak
```

Common `type` prefixes: `feature`, `fix`, `docs`, `refactor`, `test`, `chore`.
Branch off the latest `origin/develop` (or `origin/main` for a release fix).

### Commit messages

Use the format **`WC-XX: verb + what changed`** — imperative mood, present
tense, scoped to the task:

```
WC-31: expand CONTRIBUTING.md into a full contributor guide
WC-7: implement reflection-based class loader with interface validation
WC-6: fix PHPStan static analysis errors and class loading bug
```

AI / tool attribution (a `Co-authored-by` trailer, a "Generated with ..." line)
is fine in commits and PR descriptions; CI does not check for it.

### Keeping your branch current

Keep your branch up to date with its base before opening or updating a PR —
`develop` for feature work, `main` for a release fix. Prefer rebasing so history
stays linear:

```bash
git fetch origin
git rebase origin/main
```

If a long-lived branch is hard to rebase, a merge from `main` is acceptable, but
do not merge `main` into the branch repeatedly to avoid resolving conflicts.
Never force-push to `main`; force-push your own feature branch only after a
rebase (`git push --force-with-lease`).

PRs into `develop` merge through GitHub's merge queue, so a PR does not have to be
up to date with `develop` to merge: once it is green, `gh pr merge <n> --merge`
queues it, and the queue tests it against `develop` and the PRs ahead of it before
merging. Rebase only to resolve conflicts.

## Code Standards

### PHP (backend)

- **`declare(strict_types=1);`** at the top of every PHP file.
- **PSR-12** coding style.
- **PHPStan at level 8** must pass over the full CI scope —
  `composer phpstan`, which holds the paths and memory limit CI uses (config
  in `phpstan.neon`).
  Fix the root cause — do not suppress errors with broad ignores.
- **PHPDoc on public APIs**, especially to document array shapes, generics, and
  `@throws` that the native type system cannot express.
- **Typed exceptions** — throw specific exception classes, not bare
  `\Exception`/`\RuntimeException`, so callers can catch precisely.
- **FrankenPHP worker safety** — workers stay alive in memory across requests.
  **Never** hold request state in `static` properties or other process-global
  state; it will leak between requests (and across tenants). Build a fresh
  instance per request.
- **Never bypass `TenantContext`** — every SQL statement touching a
  tenant-owned table must carry an explicit `tenant_id` predicate derived from
  `TenantContext` (there is no query-rewriting layer; the predicate IS the
  boundary, and `CrossTenantRejectionRealEngineTest` proves it per table).
  `TenantContext` is read-only in handler code and is reset by the framework
  after each response; do not call `reset()` yourself.
- **No direct database access in API handlers** beyond the sanctioned
  query/repository layer, and every query must be tenant-scoped (see
  [Tenant Isolation](docs/wiki/TENANT_ISOLATION.md)).
- **The tenant predicate is CI-enforced.** A static guard
  (`scripts/ci-tenant-predicate-guard.php`) fails the build if a
  `SELECT`/`UPDATE`/`DELETE` touches a tenant-owned table without a `tenant_id`
  predicate. A genuinely platform-wide table must be registered in
  `src/Core/Tenant/SanctionedGlobalTables.php`; a deliberate one-off unscoped
  query needs a reasoned `// @tenant-guard-ignore: <reason>` annotation.
- **A route may only gate on a permission somebody holds, and that is
  CI-enforced too.** `scripts/ci-permission-holder-guard.php` runs against the
  migrated database and fails the build when a route's `requiredPermission` is
  held by no role. Such a gate is not a permission check — it refuses *every*
  caller, the administrator included, from the moment it ships. So when you move
  a route onto a slug, the migration that **grants** that slug ships in the same
  change, and it grants to whoever already holds the related capability rather
  than to a role *named* `admin` (see
  `database/migrations/111_grant_roles_read_to_role_writers.php`). A slug that
  exists in the catalogue and is held by nobody is fine for as long as nothing
  consults it.

### TypeScript (frontend)

- **User-facing text goes through `t()`**, with the English string passed as the
  fallback at the call site: `t('login.submit', 'Sign in')`. That second
  argument IS the English catalogue — `php bin/whity-cli i18n:extract` derives
  `database/i18n/<domain>.json` from it and a CI guard fails on drift, so a
  hardcoded string is a string no translator can ever see. See
  [Internationalization](docs/wiki/Internationalization.md).
- **Strict types** — `strict: true` is on in `web/tsconfig.json`. Do **not** use
  `any`; prefer precise types, `unknown` + narrowing, or generics.
- **ESLint** must pass: `cd web && npm run lint` (config in
  `web/eslint.config.mjs`, extending `eslint-config-next`).
- **React 19 / Next.js 16** — this is **not** the Next.js most references
  assume. Per [`web/AGENTS.md`](web/AGENTS.md), read
  `web/node_modules/next/dist/docs/` before writing frontend code and heed
  deprecation notices.

### Clean code over backward-compatibility (no legacy)

Prefer making the codebase *correct and clean* over preserving old behavior
inside it. Live installs exist, though, so this is about code, not their data:
a database that has already run a migration is only ever moved forward by later
ones.

- Delete dead code and finish half-built features instead of working around
  them.
- Drop compatibility shims — no alias methods or dual-accept code paths; pick
  one canonical API and update every caller.
- **Never edit a migration that has been applied anywhere.** Once it is merged
  to `develop`, assume it has run on staging and on installs: they record it by
  name and will not run it again, so an edit never reaches them. Change the
  schema with a **new, forward, idempotent migration** instead, and never rename
  or renumber one. Keep `up()` idempotent and `down()` correct. The full rules
  are in [`docs/ops/migrations.md`](docs/ops/migrations.md).

The quality bar still holds: clean means tested and verified (real-engine tests,
green CI), not unverified.

### Generated artifacts — keep them in sync

Several committed files are generated and **drift-gated in CI** — regenerate and
commit them in the same PR as the change that affects them, or the build fails:

- **OpenAPI spec** — `public/openapi.json` is generated from the live PHP router.
  After any route/schema change run `php public/index.php generate:openapi`; CI
  fails if the committed spec differs from a fresh generation (and the PHPUnit
  `OpenApiSpecDriftTest` asserts the same).
- **Typed API client** — `packages/api-client/src/schema.d.ts` (the
  `@whity/api-client` package, which the web app imports) is generated from
  `public/openapi.json`. After the spec changes run
  `cd packages/api-client && npm run generate`; CI fails on drift. So a single
  API change touches three files: the handler/route, `public/openapi.json`, and
  `packages/api-client/src/schema.d.ts`.
- **Design tokens** — styling variables come from `base.json` via the token
  pipeline; run `cd web && npm run tokens:check` (CI runs it). Never hand-edit a
  generated token output or use raw hex/RGB in components.

## Testing Requirements

Both **unit and integration tests are mandatory** for changes that touch
behavior. The full suite must be **100% green before merge** — CI runs PHPUnit
with `failOnRisky`/`failOnWarning` enabled (see `phpunit.xml`), so warnings and
risky tests fail the build.

### Security-critical coverage

Integration tests **must** verify:

- **RBAC route protection** — protected routes require the correct permission
  and return a structured `403` to users without it. See
  `tests/Integration/RbacRouteEnforcementTest.php` for the canonical pattern.
- **Tenant isolation** — one tenant can never read or mutate another tenant's
  data. See `tests/Integration/TenantDataIsolationTest.php` and
  `tests/Security/` (`CrossTenantAccessTest`, `TenantWorkerLeakageTest`,
  `RequestIsolationTest`).

### Prefer real-engine tests for data-layer logic

For anything that exercises SQL semantics, **prefer real-engine tests
(in-memory SQLite, or PostgreSQL) over a fully mocked `PDO`.** Mocked PDO does
not enforce real SQL behavior and has hidden production bugs in this codebase:
`tests/Api/RolesApiHandlerRealEngineTest.php` documents two defects that mocked
PDO masked (numeric permission ids resolving to zero permissions, and
API-created roles being undeletable). When a test asserts how a query behaves,
run it against a genuine engine.

**Verify data-layer / migration / auth changes on real PostgreSQL.** The SQLite
suite masks Postgres-only bugs, and it masks them *silently* — a removed
`CAST(id AS TEXT)` leaves every test green while production answers
`operator does not exist: character varying = integer`. No linter or query
builder catches that class; only the real engine does.

Set `PHPUNIT_PG_DSN` and any test using `SchemaFromMigrations` runs against real
PostgreSQL instead of SQLite — no code change:

```bash
# A throwaway test database: never for real data. fsync is off, as in CI, so
# each test's database copy takes about 1 s instead of about 8 s.
docker run -d --name whity_test_pg -p 55432:5432 \
  -e POSTGRES_USER=whity -e POSTGRES_PASSWORD=whity_dev -e POSTGRES_DB=whity_core \
  postgres:15-alpine -c fsync=off -c synchronous_commit=off -c full_page_writes=off

docker exec whity_frankenphp env \
  PHPUNIT_PG_DSN="pgsql:host=host.docker.internal;port=55432;dbname=whity_core" \
  PHPUNIT_PG_USER=whity PHPUNIT_PG_PASSWORD=whity_dev \
  vendor/bin/phpunit --no-coverage tests/Api/RolesApiHandlerRealEngineTest.php
```

CI runs three real-Postgres jobs: `postgres-migrations` (`migrate run` + `seed` +
an idempotent re-`migrate`, plus `tests/Security`), `postgres-integration`
(`tests/Integration`), and `postgres-dialect` (every other real-engine test —
selected by content, so a new one is covered automatically). For every new
tenant-owned table, extend `CrossTenantRejectionRealEngineTest`.

See **[Testing Against PostgreSQL](docs/wiki/Testing-Against-PostgreSQL.md)** for
the catalogue of dialect traps that pass silently on SQLite (type comparison,
`GROUP BY` strictness, `LIKE` case sensitivity, NULL ordering, unenforced foreign
keys, aborted transactions) and for the plugin-side harness.

### Running backend tests

Run inside the FrankenPHP container (there is no native PHP requirement on your
host). CI uses PHP 8.4, so match that locally:

```bash
# Full PHPUnit suite
docker exec whity_frankenphp vendor/bin/phpunit

# PHPStan static analysis (level 8, same scope as CI)
docker exec whity_frankenphp vendor/bin/phpstan analyse src tests plugins sdk ops --memory-limit=1G
```

`make test` is a convenience target that runs `php vendor/bin/phpunit
--no-coverage`. If you prefer a throwaway container instead of the running
stack, the same commands work under `php:8.4-cli` with the repo mounted, e.g.:

```bash
docker run --rm -v "$PWD":/app -w /app php:8.4-cli vendor/bin/phpunit
```

(`composer install` must have been run first so `vendor/` exists.)

### Skipped and flaky tests

There is no quarantine group. A test that cannot run, or that fails only
sometimes, is dealt with in the pull request that finds it:

- **A skip names a condition some CI job meets.** `PHPUNIT_PG_DSN` unset, a
  missing extension, no configured database: fine, as long as a job runs the
  test with that condition true (the PostgreSQL jobs set `PHPUNIT_PG_DSN`;
  `postgres-migrations` runs `tests/Database/MigrationCycleTest.php` with
  `--fail-on-skipped`). A test that every job skips is dead: wire it into a job
  or delete it. WHIT-1224 removed several that had been skipped on every run
  for months.
- **Playwright retries once** (`retries: 1`) and reports a pass-on-retry as
  flaky. Fix the cause (usually an ambiguous locator or a missing wait) or open a
  WHIT ticket naming the spec; do not add retries or `test.fixme`.
- **Every Playwright spec belongs to a project.** `scripts/ci-playwright-orphan-specs.php`
  fails CI when a spec matches no project's `testMatch`.

A new worktree has no `vendor/`: run `composer install` in it (or in the
container). Copying another checkout's `vendor/` can bring an older PHPUnit
than the lockfile pins.

### Running frontend tests

```bash
cd web
npm test            # Jest unit/component tests (web/__tests__)
npm run test:e2e    # Playwright E2E suite (web/e2e)
npm run test:e2e:ui # Playwright interactive UI mode
```

The Playwright E2E suite (`web/e2e/`) drives the real admin UI against the live
backend (Chromium). The backend stack **must already be running** at
`http://localhost:8000`; Playwright starts the frontend dev server itself on
port `3010`. Install the browser binary once with
`npx playwright install chromium`. See [`web/README.md`](web/README.md) for
seeded accounts and shared-database discipline.

## Pull Request Process

1. **Push your branch** and open a PR against `main`:

   ```bash
   git push -u origin type/WC-XX-short-description
   gh pr create --base main --title "WC-XX: Description"
   ```

2. **PR title** uses the same format as commits: **`WC-XX: Description`**.

3. **PR body** should explain *what* changed and *why*, call out anything
   reviewers should focus on, note testing performed, and reference the tracking
   issue (e.g. `Relates to #1` / `Closes #9`).

   **Changelog:** don't edit `CHANGELOG.md`. Add a fragment,
   `changelog.d/<id>.<section>.md` (for example `WHIT-789.added.md`), holding
   the entry as a list item. Parallel PRs then never conflict on the shared
   `[Unreleased]` section. `release-prepare.yml` folds the fragments in at
   release. See [`changelog.d/README.md`](changelog.d/README.md).

4. **CI must be green — all jobs.** Two workflows run on every PR to `main`;
   merge only after every job passes (never merge on a red or still-running
   check):

   - [`automated-tests.yml`](.github/workflows/automated-tests.yml):
     - **Unit, static analysis & plugin smoke (SQLite)** — `phpunit`, the
       OpenAPI-spec drift check, `composer phpstan`, the
       plugin-load smoke, the tenant-predicate guard, the plugin
       and tenant-isolation conformance check. (The Tauri desktop template
       copies `sdk/src` at every build, so there is no second SDK tree to
       keep in step; WHIT-1054.)
     - **i18n catalogue drift** — regenerates the English catalogue from the
       `t()` calls in the source and fails if it differs from
       `database/i18n/`. Runs on frontend changes too, because that is where
       the drift comes from.
     - **Date-display guard** — fails when a date is formatted, or rendered
       raw, anywhere but `useDateDisplay()`
       (`scripts/ci-date-display-guard.php`). A tenant may set
       `ui.hide_dates` and be told no date appears anywhere in the interface;
       that promise is falsifiable by a single screen, and the screen that
       leaks is the one nobody checked. A value that genuinely is not a record
       timestamp — a time zone name, a duration, a date the server already
       reduced for the public verification page — carries a reasoned
       `// @date-display-ignore:` annotation. Runs on frontend changes, like
       the i18n guard above and for the same reason.
     - **Migrations + seed on real PostgreSQL** — migrate / seed / idempotent
       re-migrate against a real Postgres service, plus the Security suite.
     - **Integration + dialect suites on real PostgreSQL** — `tests/Integration`
       and every other real-engine test file, on the engine production speaks.
     - **Frontend types, tests & generated-artifact drift** (Node 22) — the
       typed-client (`schema.d.ts`) drift check, the design-token drift check,
       the shadcn registry build, `tsc --noEmit`, ESLint (zero errors), the
       production `next build`, and Jest.
   - [`e2e.yml`](.github/workflows/e2e.yml): the **Playwright multi-role suite
     across 3 shards**, run against the full Docker stack. Treat e2e as required
     for any change to request handling, middleware, auth, SQL, the worker
     pipeline, `docker-compose`, or plugins — unit tests built from a `Request`
     object can mask worker/integration behavior.

5. **Code review** — address review feedback by pushing follow-up commits (or a
   clean rebase). Verify suggestions technically rather than applying them
   blindly; push back with reasoning when something is wrong.

6. **PR checklist:**

   - [ ] `declare(strict_types=1)` in new PHP files; PSR-12 followed.
   - [ ] No `static`/process-global request state (FrankenPHP worker safety).
   - [ ] RBAC permission checks included for any data operation.
   - [ ] Tenant isolation preserved (every query on a tenant-owned table has
         an explicit `TenantContext`-derived `tenant_id` predicate; no
         cross-tenant leakage — extend `CrossTenantRejectionRealEngineTest`
         for new tables).
   - [ ] Unit + integration tests added/updated and passing locally.
   - [ ] Integration tests cover RBAC route protection and tenant isolation
         where relevant; data-layer logic uses real-engine tests.
   - [ ] PHPStan (level 8, `composer phpstan`) clean; frontend `tsc` +
         `npm run lint` clean if `web/` changed.
   - [ ] Generated artifacts regenerated and committed if affected:
         `public/openapi.json` (`generate:openapi`) and
         `packages/api-client/src/schema.d.ts` (`npm run generate` there) on API changes; design tokens
         (`npm run tokens:check`) on styling changes.
   - [ ] Data-layer / migration / auth changes verified on real PostgreSQL; new
         tenant-owned tables added to `CrossTenantRejectionRealEngineTest`.
   - [ ] No hardcoded secrets/values; config via env vars.

7. **Merge policy** — a task is only **Done** once its PR is **merged** to
   `main`. Opening the PR is not completion.

## Architecture Decision Records (ADRs)

Significant, hard-to-reverse decisions are recorded as ADRs in
[`docs/adr/`](docs/adr). Copy the template at
[`docs/adr/0000-template.md`](docs/adr/0000-template.md) to a new file named
`NNNN-short-title.md` (incrementing the number) and submit it in the PR that
implements the decision.

**Write an ADR when** a change:

- introduces or removes a framework, dependency, datastore, or external service;
- establishes a cross-cutting convention (e.g. how tenant scoping is enforced,
  how plugins register permissions, error/exception strategy);
- changes a public contract, API shape, or the plugin interface;
- chooses between competing approaches where the trade-offs matter and future
  contributors will ask "why was it done this way?".

Routine bug fixes, refactors, and small features do **not** need an ADR.

## Architecture Principles (Quick Reference)

These are non-negotiable. See [SECURITY.md](SECURITY.md),
[Architecture](docs/wiki/Architecture.md), and
[Tenant Isolation](docs/wiki/TENANT_ISOLATION.md) for the full rationale.

### 1. Stateless controllers (CRITICAL)

FrankenPHP keeps workers alive in memory. **Never use static request state:**

```php
// GOOD — fresh per request
class TaskController extends BaseController {
    public function store(Request $request): Response {
        return Task::create($request->validated());
    }
}

// WRONG — leaks between requests (and across tenants)!
class TaskController extends BaseController {
    private static array $cache = [];  // FORBIDDEN
}
```

### 2. RBAC enforcement

Every protected operation verifies permissions at the handler boundary. The
checker takes the user id, the `resource:action` permission, and the tenant id,
and resolves the user's **effective** permissions — their direct role plus the
role hierarchy plus roles inherited through their organizational unit (and its
ancestor OUs):

```php
if (!$roleChecker->hasPermission($userId, 'tasks:update', $tenantId)) {
    // structured 403
}
```

### 3. Tenant isolation

All queries filter by tenant with an explicit predicate bound from
`TenantContext` — this hand-written predicate is the query-level isolation
mechanism (WC-161 removed the never-wired `ScopesToTenant` rewriter):

```php
// CORRECT — explicit tenant scope
$sql = 'SELECT * FROM tasks WHERE id = ? AND tenant_id = ?';
$db->query($sql, [$id, TenantContext::getTenantId()]);

// WRONG — no tenant filter; leaks data across tenants!
$db->query('SELECT * FROM tasks WHERE id = ?', [$id]);
```

`INSERT`s set `tenant_id` explicitly from `TenantContext`; `UPDATE`/`DELETE`
include `WHERE tenant_id = ?`. The system tenant (id 0) follows the
platform-wide `if ($tenantId === 0) { unscoped } else { scoped }` convention.
Cross-tenant rejection is proven per table on a real engine by
`tests/Integration/CrossTenantRejectionRealEngineTest.php` — extend it when
adding a tenant-owned table. Never query or write `core_schema_migrations`
from a plugin — plugins use the standard `schema_migrations` table.

### 4. Plugins, not forks

Extend the framework via plugins implementing `Whity\Sdk\PluginInterface` (from
the standalone `whity/plugin-sdk` package — there is no `Whity\Core` plugin
alias). A plugin may declare optional SDK/host **version constraints**
(`PluginRequirementsInterface::getSdkConstraint()` / `getCoreConstraint()`); the
loader **quarantines** an incompatible or malformed plugin instead of letting it
run. Plugin authors should follow
[Plugin Development](docs/wiki/Plugin-Development.md), the
[Hook System](docs/wiki/HOOK_SYSTEM.md), and the
[Permission System](docs/wiki/PERMISSION_SYSTEM.md). Hook payloads must contain
only scalar data — never model instances or DB connections.

**Plugin-repo hygiene:** product/customer plugins live in their own repositories
and are dropped into `plugins/` at deploy time — they are **never** committed to
whity-core. The only plugins in this repo are the reference/example plugins that
document the SDK and exercise it in CI (`plugins/HelloWorld/`,
`plugins/ExamplePlugin.php`); `plugins/.gitignore` enforces this. Extend the
existing examples rather than adding new ones.

## Further Reading

- [Development Workflow](docs/wiki/Development-Workflow.md) — the Instruction Set + Tasker flow (how work moves from "ready" to "merged")
- [Architecture](docs/wiki/Architecture.md) — design principles and runtime model
- [Plugin Development](docs/wiki/Plugin-Development.md) — building plugins
- [Hook System](docs/wiki/HOOK_SYSTEM.md) — registering and using hooks
- [Permission System](docs/wiki/PERMISSION_SYSTEM.md) — how permissions work
- [Tenant Isolation](docs/wiki/TENANT_ISOLATION.md) — tenant scoping and isolation
- [CLI Reference](docs/wiki/CLI_REFERENCE.md) — `whity-cli` commands
- [SECURITY.md](SECURITY.md) — security requirements and vulnerability reporting
