# Deployment Guide

This guide covers running Whity Core outside a developer machine: the staging
stack, load testing, and how the server sees client IP addresses behind a proxy.

Whity Core ships as container images. To move an install to a new version, see
[Core Update](Core-Update.md). There is no API for applying or rolling back code.

## Staging & Load Testing (WC-32)

An isolated, prod-like staging stack and a k6 load-testing harness ship with the
repo. The staging stack runs on **non-default host ports** so it never collides
with the dev demo (`:8000` / `:5432`).

### Staging stack

`docker-compose.staging.yml` brings up FrankenPHP + PostgreSQL under a distinct
project name (`whity-staging`), distinct volume (`postgres_data_staging`), and
alt ports: **frankenphp `:8100`, postgres `:5433`**. It is prod-like —
`APP_ENV=staging` (not `development`), so the `JWT_SECRET` (>= 32 chars) and
`ENCRYPTION_KEY` fail-fast guards in `public/index.php` engage. Secrets, the
explicit `CORS_ALLOWED_ORIGINS`, and `INITIAL_*_PASSWORD` seed creds are supplied
via an env file.

```bash
# 1. Configure secrets (do NOT commit the populated .env.staging)
cp .env.staging.example .env.staging        # edit secrets; JWT/ENCRYPTION >= 32 chars

# 2. Bring it up (build + start). Note: in a git worktree without vendor/,
#    copy it first (cp -r <main-checkout>/vendor ./vendor) so the workers boot.
docker compose -p whity-staging -f docker-compose.staging.yml \
  --env-file .env.staging up -d --build
#    or:  make staging-up

# 3. Migrate + seed
./scripts/init-staging-db.sh                 # or: make staging-init

# 4. Verify
curl http://localhost:8100/api/health        # -> 200 {"status":"ok",...}
curl -i http://localhost:8100/api/admin/stats # -> 401 (auth required)

# Tear down (keep data):  docker compose -p whity-staging -f docker-compose.staging.yml down
# Tear down (wipe data):  make staging-down ARGS=-v
```

### Load testing

A k6 harness lives under `load-tests/` and runs from the `grafana/k6` Docker
image (no repo dependency). It exercises `GET /api/health`, the
`POST /api/login` -> authenticated `GET /api/admin/stats` flow, and the
RBAC-gated `GET /api/roles`.

Auth-flow notes (WC-160):

- `POST /api/login` (and the other auth POSTs) require the CSRF defense header
  `X-Requested-With: XMLHttpRequest`; the same header is required on any
  cookie-authenticated state-changing request. The k6 script already sends it —
  add it to any hand-rolled `curl` login flow.
- Outside `APP_ENV=development` auth cookies carry the `Secure` flag, so
  cookie-based auth flows only work over HTTPS. The staging stack serves plain
  HTTP on :8100, which means strict cookie jars (k6, `curl -c/-b`) will not
  replay the auth cookie against it — run cookie-auth flows against an
  HTTPS-terminated deployment, or a stack started with `APP_ENV=development`.

```bash
VUS=10 DURATION=30s ADMIN_PASSWORD='<staging-admin-pw>' ./load-tests/run.sh
#  or:  make load-test
```

See `load-tests/README.md` for full usage and `load-tests/BASELINE.md` for
committed baseline numbers (throughput, p95 latency, error rate).

## Client IP & trusted proxies (WC-b19ff21a)

The backend derives the client IP (for per-IP rate limiting and audit logs) from
a single **internal** header, `X-Whity-Client-Ip`, and **ignores** raw
client-supplied `X-Forwarded-For` / `X-Real-IP`. Those forwarding headers are
attacker-controllable (the Next.js API proxy forwards arbitrary client headers),
so trusting them let a caller spoof the rate-limit key and poison audit IPs.

**Trust model.** The Next.js API proxy is the platform's single trusted front
door. On every proxied request it:

1. derives the real client IP from the `X-Forwarded-For` it received (see
   `TRUSTED_PROXY_HOPS` below), and
2. strips any client-supplied `X-Forwarded-For`, `X-Real-IP`, `Forwarded`, and
   any inbound `X-Whity-Client-Ip`, then sets `X-Whity-Client-Ip` from the
   derived value.

The backend (`\Whity\Core\RateLimit\ClientIp`) reads only that internal header,
and since 0.2.33 only from a caller it trusts: set `WHITY_TRUSTED_PROXIES` on the
backend to the web app's service name (`web`; the production compose file does),
or `WHITY_CLIENT_IP_SECRET` on both. Without either, every visitor is recorded
under the web app's own address. `php bin/whity-cli doctor` reports it.
This holds **only if the backend is reachable exclusively through the proxy** —
an attacker with direct network access to the FrankenPHP port could set the
header themselves. Enforce that isolation at the network layer (do not publish
the backend port to the internet), the same way the database port is private.
The same holds for `X-Forwarded-Host`, which the proxy also sets itself and the
backend reads through `\Whity\Core\Http\RequestHost` to choose a workspace by
host (#2195), and for every per-address limit (sign-in, email and two-step
recovery confirmations, #2190).

### `TRUSTED_PROXY_HOPS` (Next.js app env var)

Set this on the **web (Next.js)** service to the number of trusted proxies
between the public internet and the Next.js app, so it reads the correct hop from
`X-Forwarded-For` (the client is the `hops`-th entry counting from the right —
the rightmost entries are appended by trusted infrastructure and cannot be
forged by the client):

| Value | Topology |
| ----- | -------- |
| `0` (default) | Fail-safe: trust nothing from `X-Forwarded-For`. No client IP is propagated, so **per-IP rate limiting, audit-log IPs, AND the per-IP login brute-force backstop are all inactive** (see note below). Use until you have confirmed the topology below. |
| `1` | One reverse proxy / ingress / cloud LB in front of Next.js (the common case). |
| `2` | Two trusted hops, e.g. CDN → LB → Next.js. |

Set it too low and a client-claimed entry could be trusted (spoofable); too high
and it resolves to null (no IP). Match it to your actual ingress. If Next.js is
internet-facing with nothing in front, leave it at `0` — there is no upstream
`X-Forwarded-For` to trust.

> **Important — Next.js does not sanitize `X-Forwarded-For`.** Verified on the
> real path: the Next.js server forwards a client-supplied `X-Forwarded-For`
> through to the route handler *unchanged* (it only fills it in with the socket
> peer when the client sent none). So `TRUSTED_PROXY_HOPS` counts **appending
> proxies in front of Next.js**, NOT Next.js itself. A value `≥ 1` is safe only
> when a real proxy/LB in front of Next.js appends the connecting peer to
> `X-Forwarded-For` (nginx `proxy_add_x_forwarded_for`, AWS ALB, etc.) — that
> appended rightmost hop is the one an attacker cannot forge. With no such proxy,
> keep `0`; setting `1` there would trust the attacker's own header.

**Login brute-force note.** With `TRUSTED_PROXY_HOPS=0` no client IP is known, so
the **per-IP** login backstop (20 failed logins / 15 min / IP) is inactive — a
distributed attempt spreading a few tries across many accounts from one source is
not IP-throttled. The **per-account** cap (10 failed logins / 15 min / user)
still applies regardless and protects individual accounts. This per-IP control is
deliberately NOT failed-closed onto a shared bucket when the IP is unknown:
collapsing all IP-less failures into one counter would let modest failed-login
volume trip a single global limit and lock out *every* user (an availability
DoS). Set `TRUSTED_PROXY_HOPS` correctly to activate the per-IP backstop.

## Live chat updates (WHIT-1495)

Chat hears about changes over one open line per visible browser tab,
`GET /api/live-updates` on the web app. Behind it is the Mercure hub that ships
inside FrankenPHP, so there is no extra service, port or secret.

- **The release image has it on.** It sets
  `CADDY_SERVER_EXTRA_DIRECTIVES="import /app/docker/realtime.caddyfile"`. If you
  set that variable yourself, keep this line in it. If you mount your own
  Caddyfile, add the import inside the site block and don't compress
  `/.well-known/mercure`, as the repository's `Caddyfile` does.
- **It needs `JWT_SECRET` in the app container's environment.** With the secret only
  in `/app/.env` the app starts without live updates and says so in its log.
- **A proxy in front** must not buffer `/api/live-updates` (the response asks for
  this with `X-Accel-Buffering: no`) and must allow a response that stays open for
  5 minutes. A quiet line sends a heartbeat every 25 seconds.
- **If the line can't open**, chat asks every 5 seconds instead. Nothing else changes.
- **More than one app container:** each has its own hub, so a person hears only
  about changes made through the container they are connected to. The rest arrive by
  the slower poll, within 30 seconds.

## Application logs (WHIT-180)

The app writes its own records (audit events, plugin errors, tenant isolation
warnings) to stderr, where `docker compose logs` and a log collector pick them
up. Two environment variables shape them; set them for the app and the
workers alike.

| Variable | Values | Default |
|---|---|---|
| `LOG_LEVEL` | `debug`, `info`, `notice`, `warning`, `error`, `critical`, `alert`, `emergency` | unset: every record is written |
| `LOG_FORMAT` | `line` or `json` | `line` |

- `LOG_LEVEL` drops records below the level you name, so `LOG_LEVEL=warning`
  keeps warnings and everything more serious. A value it does not recognise
  is treated as unset, so nothing is lost by a typo.
- `LOG_FORMAT=line` keeps the familiar `[level] message {context}` line.
- `LOG_FORMAT=json` writes one JSON object per line, ready for a collector:

  ```json
  {"ts":"2026-12-17T09:30:12.415Z","level":"error","message":"Plugin hook failed","context":{"plugin":"example","exception":{"class":"RuntimeException","message":"…","file":"/app/plugins/example/src/Hook.php","line":42}}}
  ```

  `ts` is ISO 8601 in UTC. An exception in the context is reduced to its
  class, message, file and line (and up to three earlier exceptions it
  wraps); no stack trace is written. Other objects appear as `"[object]"`.

Both formats are scrubbed first: a context key that names a secret loses its
value, and email addresses, tokens and connection strings are redacted from
the message and the context. PHP itself (PHP's own warnings and fatal errors)
and the web server keep their own formats.

## Changing the database password

Do it in this order. Open connections go on with the old password, so nothing
seems wrong at first, but every new connection needs the new one: about half an
hour after step 1 every page fails until steps 2 and 3 are done.

1. Change it in the database. `\password` asks for it, so it isn't kept in a log
   or in your shell's history:

   ```bash
   docker compose exec postgres sh -c 'psql -U "$POSTGRES_USER" "$POSTGRES_DB"'
   \password
   ```

   `DB_PASSWORD` in `.env` sets the password only when the database is first
   created. Changing it there alone doesn't change the database.
2. Write the same password as `DB_PASSWORD` in `.env`, and wherever your backups
   read it ([Backups and Restore](Backups-and-Restore.md)).
3. Recreate the containers: `docker compose up -d`. `docker compose restart` is not
   enough, because a container keeps the settings it was created with.
4. Sign in and open a page with your data. Then look at `docker compose ps`: the
   queue worker, the events relay and the scheduler must stay up, not start again
   and again.

## The app runs as www-data (READINESS CO-26)

From this release the app image runs the web server and every worker as
`www-data`, not root. Its entrypoint (`docker/production/whity-entrypoint.sh`)
starts as root only to hand the writable directories to `www-data`, then drops
to `www-data` before running anything:

- `/app/storage` (the storage volume), `/app/plugins`, `/data` and `/config`.
- The first start on an existing install walks the volume once (about a
  second for 20,000 files) and leaves a `.whity-owner-www-data` marker; later
  starts check only the marker and the directory's owner.
- Every container that runs the image goes through it, whatever command the
  compose file gives, so the queue, scheduler, events relay and health-watch
  workers need no change.
- It still listens on :80 inside the container. Docker lets an unprivileged
  process bind low ports in its own network namespace, so no proxy, published
  port or `WHITY_BACKEND_URL` changes.
- The compose files drop every capability except the five the start needs
  (`CHOWN`, `DAC_OVERRIDE`, `FOWNER`, `SETUID`, `SETGID`) and set
  `no-new-privileges`. Once running, the process has no capabilities at all.

### Running commands in the app container

**Use `docker exec -u www-data` (or `docker compose exec -u www-data`) for any
command you run inside the app or a worker container.** `docker exec` skips the
image's entrypoint, so without `-u` it runs as root. A command that writes files
(uploads, generated documents, a plugin install, a backup, a cache) would then
leave root-owned files that the app, running as `www-data`, can't change later.

```bash
docker exec -u www-data <app>_frankenphp php bin/whity-cli render:check
docker compose exec -u www-data frankenphp php public/index.php migrate run
```

- A one-off container (`docker compose run --rm frankenphp …`) goes through the
  entrypoint and is already `www-data`; it needs no `-u`.
- Reading only (logs, `ls`, `cat`) works either way.
- If a root command did leave files behind, nothing is lost: restart the
  container with `WHITY_RUN_AS_ROOT=1` once and then without it, and the
  entrypoint hands everything back to `www-data` (or `chown -R 33:33` the
  directory on the host).
- The development stack (`docker-compose.yml`, the `base` stage with the
  checkout bind-mounted) still runs as root; this applies to the release image.

### If writes fail after an upgrade

The entrypoint logs `[entrypoint] WARNING: could not give <dir> to www-data`
when it can't take a directory over (an unusual bind mount, a read-only
volume). Writes there then fail with "permission denied".

1. **Quick switch, same image:** set `WHITY_RUN_AS_ROOT=1` for the app (and,
   if they write the same directory, the workers) and recreate the
   containers. They run as root exactly as before. Files `www-data` created
   stay readable by root, and the next start without the switch hands over
   whatever root created meanwhile.
2. **Or go back to the previous image:** set the image tag (`WHITY_VERSION`,
   or `WHITY_IMAGE` on a staging-style deploy) to the release before and
   recreate. The old image runs as root and reads everything the new one
   wrote. Nothing needs to be chowned back.
3. Then fix the directory's ownership on the host (`chown -R 33:33`) or
   remove the bind mount that can't be changed, and start again without the
   switch.
