# Installation from source

**To run Whity on your own server, use the `whity` command:** see [Install Whity](Whity-CLI.md).
It needs only Node and Docker. The rest of this page is for working on Whity's own code.
The [README](../../README.md#quick-start) has the same steps in short; this page explains them.

**Something not behaving?** [Setup pitfalls](Setup-Pitfalls.md) lists the config problems
people have hit and the fix for each.

## Requirements

**With Docker (below) you need Docker, Git, and Node.js 22 or newer for the web app.** The containers
bring the rest. Without Docker you need:

- PHP 8.4 (the platform target — see `Dockerfile`, built on `dunglas/frankenphp`)
- Composer
- FrankenPHP (persistent worker mode)
- PostgreSQL 15 (the only supported database; `Whity\Database\Database` builds a `pgsql:` DSN)

## Quick Start (Docker)

The recommended way to run Whity Core locally is via Docker Compose, which starts PostgreSQL and the FrankenPHP app together.

### 1. Configure environment

**For a first try, skip this step:** the development defaults work. To change them, copy
`.env.example` to `.env` and edit it. The FrankenPHP service reads these (see `docker-compose.yml`):

- `DB_USER`, `DB_PASSWORD`, `DB_NAME`, `DB_HOST`, `DB_PORT`
- `JWT_SECRET` — required outside `APP_ENV=development`
- `ENCRYPTION_KEY` — required outside `APP_ENV=development` (AES-256-CBC key for stored TOTP 2FA secrets)
- Optional pooling: `DB_CONNECT_TIMEOUT`, `DB_MAX_LIFETIME`, `DB_PING_INTERVAL`
- Optional limits for web requests: `WEB_QUERY_TIMEOUT` (`25s`, one query) and `WEB_LOCK_TIMEOUT` (`5s`, waiting for a lock); `0` turns one off
- Worker tuning: `FRANKENPHP_WORKERS`, `FRANKENPHP_TIMEOUT`, `MAX_REQUESTS`

### 2. Install PHP dependencies on the host — before starting the stack

```bash
docker run --rm -e COMPOSER_MIRROR_PATH_REPOS=1 -e COMPOSER_PROCESS_TIMEOUT=0 -v "$PWD:/app" composer:2 install --ignore-platform-reqs
```

In Git Bash on Windows, put `MSYS_NO_PATHCONV=1` in front. With PHP 8.4 and Composer on your own
computer, `composer install` does the same.

**Do this first.** The dev image (the `base` target in `Dockerfile`) deliberately
ships **no `vendor/`**, and `docker-compose.yml` bind-mounts your checkout over
`/app`. So the container runs against whatever `vendor/` your working copy has —
and if that is nothing, `db-init` exits `255` with `vendor/autoload.php not
found` and the stack never comes up. The error names the missing file rather
than the missing step, which is why this is easy to lose time on.

Only the `release` image target runs `composer install` for you; local
development does not.

#### Composer on Windows itself: mirror the `sdk` path repository instead of symlinking it

```bash
COMPOSER_MIRROR_PATH_REPOS=1 composer install
```

The SDK is consumed through a Composer **path repository** (`{"type": "path",
"url": "sdk"}` in `composer.json`), which Composer satisfies by symlinking
`vendor/whity/plugin-sdk` to `../../sdk/`. A symlink created on a Windows host
does not survive the bind mount into a Linux container, so every
`Whity\Sdk\*` class fails to autoload inside the stack.

Setting `COMPOSER_MIRROR_PATH_REPOS=1` makes Composer **copy** the SDK into
`vendor/` instead. The trade-off is that SDK edits no longer appear in `vendor/`
automatically — re-run `composer install` after changing anything under `sdk/`.

You can confirm which you have:

```bash
ls -la vendor/whity/          # symlink → plugin-sdk -> ../../sdk/
                              # mirrored → plugin-sdk/ as a real directory
```

### 3. Start the stack

```bash
docker compose up -d --build
```

The first time takes a few minutes. The API answers on `http://localhost:8000`; opening that address
in a browser says `Authentication required`, which is right. The screens come in step 5.

### 4. Run database migrations

With `APP_ENV=development` (the default) there is nothing to do: the `db-init` service
migrates and seeds before the app starts. With any other `APP_ENV` it skips both, so run
the migrations yourself, also after you pull new code:

```bash
docker compose exec frankenphp php public/index.php migrate run
```

This development stack runs as root. The release image runs as `www-data`, and there you
add `-u www-data` (see "Running commands in the app container" in the
[deployment guide](DEPLOYMENT_GUIDE.md)).

Migrating alone creates the **bootstrap administrator** — the system-tenant (id 0)
account you first sign in with. Its address comes from `INITIAL_SYSTEM_ADMIN_EMAIL`
and its password from `INITIAL_SYSTEM_ADMIN_PASSWORD`. Set both *before* this step:
the default address, `system@whity.local`, is unroutable, so it can never receive a
password reset. Once a named administrator exists, retire the bootstrap account —
see the [Go-Live Checklist](Go-Live-Checklist.md).

Other CLI commands: `seed`, `generate:openapi`, `revoked-tokens:cleanup`.

### 5. Start the web app

```bash
cd web && npm install && npm run dev
```

Then open `http://localhost:3000`. The Next.js UI lives in `web/` and proxies `/api/*` to the
backend. See `web/README.md`.

### 6. Add plugins

Create a plugin directory under `plugins/` containing a class that implements
`Whity\Sdk\PluginInterface`. See [Plugin Development](Plugin-Development.md).

## Learn the system

- [Architecture](Architecture.md) — request lifecycle, plugins, RBAC, multi-tenancy, schema, deployment.

See [CONTRIBUTING.md](../../CONTRIBUTING.md) for contribution guidelines.

## Updating

See [Core-Update.md](./Core-Update.md): check with
`php public/index.php update:check`, apply with the manual runbook
(backup → checkout the release tag → migrate → regenerate spec → restart).
