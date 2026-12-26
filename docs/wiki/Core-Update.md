# Core Updates

How a Whity deployment learns about and applies a new core release
(WC-172). The CHECK is automated; the APPLY is a deliberate, manual,
operator-driven runbook — no deployment self-mutates.

## Versioning

- `Whity\Core\CoreVersion::VERSION` is the single source of truth
  (plain `MAJOR.MINOR.PATCH`).
- `GET /api/health` reports it as `version`, so any deployment's running
  version is readable remotely.
- A deployment has THREE versions, and they can disagree:

  | What | Where to read it | Note |
  | --- | --- | --- |
  | Core (backend) | `GET /api/health` → `version` | unauthenticated |
  | Plugin SDK contract | `GET /api/health` → `sdk_version` | unauthenticated |
  | | `GET /api/v1/platform/version` → `sdk_version` | system-tenant admin; same value |
  | Frontend bundle | `GET /web-build` → `core_version` | unauthenticated, served by the WEB tier |

  A version is not an identity, which is why there is a fourth thing to read.
  `version` is a **constant in the source**: it changes only on a release bump,
  so between releases it is the same string on every commit and it moves with
  the code whether or not the code was deployed. **`GET /api/build`**
  (unauthenticated, #1049) answers the question `version` cannot — which
  *commit* the backend is running, when its workers booted, whether the
  checkout on disk has moved underneath them, and how many migrations are
  still pending. It is the backend's counterpart to `/web-build`, named the
  same way where it means the same thing, so the two documents diff directly.

  The SDK contract version is on the PUBLIC probe deliberately: a plugin that
  stops loading after an upgrade is nearly always this number moving, and that
  is diagnosed from monitoring rather than from an admin session. See the
  disclosure note on `src/Api/HealthApiHandler.php` — it is one line to remove
  if an operator disagrees, and nothing in the product reads it from there.

  `/web-build` is answered by the Next.js service, not the backend, because
  only the process that loaded a bundle knows which bundle it loaded (an
  image deployment's backend has no `.next` at all). **`/web-build`'s
  `core_version` and `/api/health`'s `version` must match.** They are the
  two halves of one deployment; when they differ, the UI is stale even
  though the API upgraded — see the verification step in the runbook below.
- Releases are git tags `v<VERSION>` on `main`. The release workflow
  (`.github/workflows/release.yml`) **refuses** a tag that does not match
  `CoreVersion::VERSION`, re-runs the full backend suite on the tagged
  commit, pushes **all three** container images to GHCR under the same tags —
  the API `ghcr.io/<repo>`, the UI `ghcr.io/<repo>/web` and the document
  render tier `ghcr.io/<repo>/render`, each as `:vX.Y.Z` and `:latest` — and
  creates the GitHub Release with generated notes.
- The three images are one release: they are built by the same gated job and
  carry identical tags, so a deployment upgrades them as a set. Running a
  `v0.3.0` API against a `v0.2.0` UI is not a supported configuration.
- The API and UI are both required; **`/render` is optional to run** (it is
  behind a Compose profile — see
  [Document-Render-Service.md](./Document-Render-Service.md)) but is published
  unconditionally, because it is the one image an operator cannot build from
  the others: its build context spans the app repo *and* the web source.
  A deployment with its own renderer runs it at the tag matching the other two.
  A renderer several apps share may be another release, as long as it serves
  each app's render contract; move it in the order described in
  [Moving a shared renderer](./Document-Render-Service.md#moving-a-shared-renderer-to-another-release).

## Cutting a release (maintainers)

1. In a normal PR: bump `src/Core/CoreVersion.php`, merge to `main` (CI
   green as always).
2. Tag the merge commit and push the tag:

   ```bash
   git tag v<VERSION> && git push origin v<VERSION>
   ```

3. The Release workflow does the rest. If the verify job fails on the
   tag/version mismatch, the tag was cut against the wrong commit — delete
   the tag, fix, re-tag.

## Checking for updates (operators)

```bash
php public/index.php update:check
```

- Compares the running `CoreVersion` against the latest GitHub release of
  the canonical repo (override the release stream with
  `WHITY_UPDATE_REPO=owner/name` in the environment — forks/mirrors).
- Exit codes are script-friendly: `0` up to date (or running ahead of the
  latest release), `1` update available, `2` check failed (network/rate
  limit — the command degrades gracefully, never a stack trace). A cron
  wrapper alerting on exit 1 is the cheapest "update notifier".

The same check is available over HTTP, for operators who have no shell on
their own deployment (`settings:manage` in the SYSTEM tenant — version state
describes the whole deployment, so it is not a tenant admin's to read):

```bash
GET /api/v1/platform/version         # core_version, sdk_version, php_version — local, no network
GET /api/v1/platform/version/latest  # the same comparison update:check runs
```

`/latest` answers `200` for every verdict it can reach, including
`status: "check_failed"` — "could not tell" is information, and an HTTP error
would be read as "up to date" by anything naive. Statuses are
`up_to_date`, `update_available`, `ahead`, `no_releases`, `check_failed`;
`update_available` (boolean) is the yes/no if you do not want to hard-code
the vocabulary.

### Before you update: the pre-flight

```bash
GET /api/v1/platform/version/preflight                 # forecast the latest release
GET /api/v1/platform/version/preflight?target=0.3.0    # forecast a version you name
```

Same gate as the two above. It says, before anything is applied, what an
update to the target would do:

- **which installed plugins it would stop loading, and why.** The plugin
  loader's own core-version and dependency gates are replayed against the
  target, so a plugin declaring core `^0.2` shows up here before 0.3.0 is
  installed, not after (`cause` is `core_constraint`, `unparseable` or
  `dependency`, with `depends_on` naming the plugin). `quarantine_count`
  counts only plugins that load today.
- **what kind of deployment this is** (`deployment`: `image`, `source` or
  `unknown`, from the same build identity as `/api/build`), which decides what
  the update involves: pulling images, or checking out and rebuilding the
  frontend while the site is down.

It does **not** forecast the plugin SDK gate. The target's SDK version is in
the release's source and is not known until it is installed, so
`sdk_checked` is `false`; a clean plugin list is not a promise on that axis.

`status` is `ready` when there is a forecast, `no_target` when no target was
named and there is nothing newer (or the release stream could not be
reached; `release_status` says which), and `not_an_upgrade` for a target that
is not newer than the running version. The system dashboard shows the
forecast in the Latest release card whenever an update is available.

All three routes are READ-ONLY. There is deliberately no "apply" button: applying
means fetch + checkout + migrate + rebuild for a source deployment and
something entirely different for an image deployment (whose running container
cannot replace its own immutable image). The apply step stays the runbook
below.

## Applying an update (operators) — the manual runbook

An install made with `whity install` updates with `whity update`, which automates
these steps for the published images: see [Whity CLI](Whity-CLI.md). The runbook below
is for every other deployment.

For a compose-based deployment (the per-product deployment anatomy in
[Plugin-Distribution.md](./Plugin-Distribution.md)):

> ### One-time: the Postgres image changed, and an existing database needs a REINDEX
>
> The `postgres` service moved from `postgres:15-alpine` to
> `pgvector/pgvector:pg15`, so a plugin can declare a vector column for
> similarity search. Same Postgres 15, same data directory — it starts on your
> existing volume without a dump.
>
> **But it is a different libc, and that silently changes text ordering.**
> Alpine is musl; this image is Debian/glibc. On identical data in an
> `en_US.utf8` database:
>
> | | `ORDER BY` result |
> |---|---|
> | musl (old image) | `Banana, Cherry, apple, date` |
> | glibc (new image) | `apple, Banana, Cherry, date` |
>
> **Postgres does not warn**, because musl records no collation version for it
> to compare against. So every index on a text column is built to an ordering
> the server no longer uses, and queries that rely on one can return wrong rows
> while looking healthy.
>
> Run this once, after the first start on the new image:
>
> ```bash
> docker exec <app>_postgres psql -U <user> -d <db> -c 'REINDEX DATABASE <db>;'
> ```
>
> A **fresh** database is unaffected — there is nothing built under the old
> collation. Only an existing volume needs it.
>
> The extension is available, not enabled: nothing creates it for you, and a
> deployment that wants no vector columns carries none. A plugin that needs one
> runs `CREATE EXTENSION IF NOT EXISTS vector` in its own migration.

1. **Back up the database** first; migrations are non-destructive by
   policy, but policy is not a backup:

   ```bash
   docker exec <app>_postgres pg_dump -U whity whity_core > backup-$(date +%F).sql
   ```

2. **Fetch and check out the release** in the deployment checkout:

   ```bash
   git fetch --tags origin
   git checkout v<VERSION>
   composer install --no-dev   # if the release changed dependencies
   ```

   (Container-image deployments instead pull `ghcr.io/<repo>:v<VERSION>`
   **and** `ghcr.io/<repo>/web:v<VERSION>` and update both compose/image
   references — the UI ships as its own image. Deployments running the
   optional render profile pull `ghcr.io/<repo>/render:v<VERSION>` in the
   same step; leaving it behind is a silent export-drift bug, not an
   outage.)

3. **Run migrations, using the new version** (also applies any new migrations
   from installed plugins). This has to be the new code, so how you run it
   depends on the deployment:

   - **Source checkout**, after the checkout in step 2:
     `docker exec <app>_frankenphp php public/index.php migrate run`, or
     `php public/index.php migrate run` outside compose.
   - **Container image**, after changing the image references in step 2, in a
     one-off container of the new image:

     ```bash
     docker compose -p <app> run --rm frankenphp php public/index.php migrate run
     ```

     `docker exec` is the wrong command here. It runs inside the container that
     is already up, which is still the old image until step 6, so it applies the
     old release's migrations (none) and reports success.

     `run --rm` goes through the image's entrypoint, so it runs as `www-data`
     like the app does; nothing else is needed. Any `docker exec` into the app
     container, by contrast, needs `-u www-data` (see "Running commands in the
     app container" in the [deployment guide](DEPLOYMENT_GUIDE.md)).

   The one-off container also works when the app container will not start, which
   is the way out if an upgrade leaves it restarting.
   **v0.2.27 is such an upgrade:** its app container cannot start on a database
   that has not been migrated to it, so run this before starting it.

   Migrating also loads the release's new labels in every language, and leaves
   strings edited in `/admin/translations` alone. A running app reads labels
   when it starts, so restart it if it's already on the new version.

4. **Regenerate the deployment's OpenAPI spec** (core route changes AND
   installed plugins): `php public/index.php generate:openapi`.

5. **Rebuild the frontend bundle.** This step is not optional and is not
   implied by a restart. `next start` serves whatever is already in
   `web/.next`; a release that touched `web/` or `packages/` ships nothing
   to users until the bundle is rebuilt:

   ```bash
   npm ci                              # in the deployment checkout, only if
                                       # package-lock.json changed (root
                                       # install — this is an npm workspace)
   docker compose -p <app> restart web
   ```

   **Which of these you need depends on how your web tier runs, and this
   repository ships no compose service that rebuilds for you** (#1138). Earlier
   revisions of this page said the rebuild was automatic "provided the web
   service's command is `./scripts/start-web.sh`" — a protection conditional on
   configuration nothing here supplies, which reads as a guarantee. The two
   real shapes:

   - **Running a PUBLISHED IMAGE** (`ghcr.io/…/whity-core/web`, as
     `docker-compose.staging-remote.yml` does). The bundle is baked in at build
     time and its identity is checked in `web/Dockerfile` and again by the
     release smoke job. There is nothing to rebuild: pull the new tag. A
     `git pull` in a checkout changes nothing about what that container serves.

   - **Running from a SOURCE CHECKOUT.** Nothing rebuilds unless you arrange
     it. `scripts/start-web.sh` is the piece that does — it compares the built
     commit against the checked-out one and rebuilds on a mismatch — but you
     must actually make it the start command; no compose file here does. To
     force a build regardless: `WHITY_FORCE_BUILD=1`.

   A start command that builds only when `.next/BUILD_ID` is ABSENT is the bug
   this step exists for — it asks "does a build exist?", never "is it THIS
   build?", so a restart after a checkout silently re-serves the old bundle.

   **`npm ci` is not optional when the lockfile moved, and its absence does not
   announce itself.** A checkout whose dependencies were never installed cannot
   build at all, and `start-web.sh` will loop retrying — the failure is in the
   web log, not on the page, which keeps serving the previous bundle. Verify
   the result rather than assuming it (below).

   If you need to clear `.next` by hand and it is a NAMED VOLUME, remove its
   CONTENTS, never the directory:

   ```bash
   docker compose -p <app> run --rm web sh -c 'rm -rf .next/* .next/.[!.]*'
   ```

   `rm -rf .next` fails with "Device or resource busy" even in a fresh
   one-off container — the volume is mounted AT that path, so the directory
   itself cannot be unlinked.

6. **Rebuild/restart the workers** so the new code serves:

   ```bash
   docker compose -p <app> up -d --build --force-recreate frankenphp
   ```

   (`--build` matters when the Dockerfile or PHP dependencies changed.)

   Do the same for `queue-worker`. It finishes the job it has first, so this can
   take up to five minutes (its `stop_grace_period`); without a job it is at once.

7. **Verify BOTH tiers.** `/api/health` alone is not a success criterion —
   it reports the backend only, and has passed while the UI was hundreds of
   commits stale:

   ```bash
   curl -s http://<host>/api/health   | jq '{status, version}'
   curl -s http://<host>/api/build    | jq '{commit, source, checkout_commit, booted_at, pending_migration_count}'
   curl -s http://<host>/web-build    | jq '{core_version, commit, built_at}'
   ```

   - `status` is `ok` and `version` is the new version;
   - `/web-build`'s `core_version` **equals** `/api/health`'s `version`;
   - `commit` is the commit you checked out, and `built_at` is from this
     update, not the previous one;
   - `update:check` (or `GET /api/v1/platform/version/latest`) reports up
     to date.

   A `core_version` that lags `version` means the frontend was not rebuilt —
   go back to step 5. Worth wiring into monitoring: comparing those two
   fields is the cheapest alarm for a half-applied update.

   **`/api/build` is what makes steps 3 and 6 checkable at all** (#1049).
   `version` is a constant in the source: it is identical across every commit
   between releases, so it cannot tell a backend running today's checkout from
   one running a three-week-old one, and it says nothing about the schema.
   Read three things there:

   - `commit` is the checkout the WORKERS ARE RUNNING, frozen at boot. It
     equals `/web-build`'s `commit` on a deployment where both tiers were
     updated together.
   - `commit` **must equal `checkout_commit`** on a source deployment.
     `checkout_commit` is read from disk per request, so when the two differ
     the code was updated and the workers were never restarted — step 6 did
     not happen, or did not take. Workers never recycle (no `max_requests`),
     so the old build serves indefinitely and `/api/health` stays green. In an
     image deployment `checkout_commit` is `null` and there is nothing to
     compare — `booted_at` is the field to read instead.
   - `pending_migration_count` **must be 0.** Anything else means step 3 did
     not run or did not finish: the code is new and the schema is not, which
     500s the first query against a table the update added. Staging was found
     15 migrations behind its own checkout in exactly this state, by hand,
     weeks later.

   `source` says where `commit` came from — `build` (baked into the image at
   build time), `checkout` (read from `.git` at worker boot), or `unknown`. A
   deployment reporting `unknown` cannot answer any of the above; for an image
   that means it was built without `--build-arg WHITY_BUILD_COMMIT=<sha>`.

   **If this app prints documents, check that it still can**, in the app
   container:

   ```bash
   docker compose exec -u www-data frankenphp php bin/whity-cli render:check --print
   ```

   It exits 1 with the reason when the renderer is healthy but does not serve
   this release. `printing` on `/api/health` says the same from outside. See
   [Document-Render-Service.md](./Document-Render-Service.md).

## Upgrade paths

**Forward only, from any earlier release to any later one.** Migrations in
`database/migrations/` are numbered and recorded one by one as they run, and
`migrate run` runs every one not yet recorded, in order. An install that is
several releases behind therefore runs the migrations of every release it
skipped in a single step, and ends on the same schema as one that took each
release in turn. Skipping releases is supported; you do not need to step
through each one. Check what will run first with `migrate plan`.

When you skip releases:

- **Read the notes of every release you skip**, not just the target's: the
  release notes and the [notes for particular versions](#notes-for-particular-versions)
  below. A one-time step in a skipped release (for example the REINDEX above,
  or approving plugin roles after 0.2.26) still applies to you.
- **Stop the app while migrations run.** A release that removes a column or
  table does it a release after the code stopped using it, which protects an
  upgrade from the release just before. An install jumping further can have
  old code still running against a schema that no longer has what it reads.
  `whity update` already stops everything except the database before it
  migrates; on the manual runbook, stop the app before step 3.
- **Upgrade the plugins with core.** A skipped release can raise the plugin SDK
  contract (`sdk_version` on `/api/health`) more than once; check each
  installed plugin supports the target's.

**Not supported:**

- **Downgrades.** Migrations only go forward, so moving to an older release
  is a restore, not an update: see [Rolling back](#rolling-back). `whity update`
  refuses a target older than the installed version.
- **Mixed versions.** The API and UI images of one deployment run the same
  release (see [Versioning](#versioning)). A renderer may differ only within its
  [render contract](./Document-Render-Service.md#the-render-contract).
- **`whity update` before v0.2.21.** The CLI installs and updates to v0.2.21 or
  later; an install on an older release follows the manual runbook.

**Before 1.0 there are no compatibility layers.** Whity is pre-1.0: a minor
release can change route shapes, the schema and the plugin SDK contract, and
old behaviour is removed rather than kept beside the new one. The upgrade path
is the migrations and the notes for each release. Only the latest release is
supported: fixes, security fixes included, ship in the next release and are
not backported to older ones (see [SECURITY.md](../../SECURITY.md)). Pin an
exact version and upgrade deliberately.

## Notes for particular versions

### Upgrading across 0.2.26: plugin roles made before it

Since 0.2.26 (migration 221, GHSA-r4hx-wj99-jw8m) a plugin grants its own
permissions only to roles it created, or to roles the operator approved for it.
Roles a plugin created before 0.2.26 carry no record of that, so after the
upgrade the plugin may not grant to them. Nothing breaks at upgrade time: the
grants those roles already hold stay. It matters the first time a plugin
release adds a permission for such a role, which then does not reach it.

The log says so once per role (not on every boot), with the command to run:

```
PluginRoleSeeder: plugin "AcmeStock" did not create role "stock_keeper" and it is not approved for the plugin; not granting. If you trust this plugin with that role, approve it with: whity-cli plugin role-approve AcmeStock stock_keeper
```

If you trust the plugin with that role, approve it:

```bash
whity-cli plugin role-approve <plugin> <role>                 # a global role
whity-cli plugin role-approve <plugin> <role> --tenant <id>   # a workspace's role
```

It calls `POST /api/plugins/{name}/roles/{role}/approve` (body
`{"tenant_id": <id>}` for a workspace's role), which only the platform
operator may call. The approval is recorded in `plugin_role_approvals` with
who approved it, written to the audit log as `plugin.role_approve`, and the
plugin's grants apply at once, still only the permissions the plugin declares
itself (never core ones). The plugin must be loaded and must grant to that
role.

There is deliberately no automatic backfill: deciding which existing roles a
plugin may grant to is the security decision migration 221 made, so each role
is approved by a person.

### Core permissions a plugin asks for its roles (#2256)

A plugin never grants a core permission itself. When its roles need one (an HR
role that writes approved leave to the calendar needs `calendar:write` and
`calendar:manage`), it asks through `CorePermissionRequestsInterface`, and
nothing is granted until you approve it, per role and per workspace:

```bash
whity-cli plugin core-grants <plugin> [--tenant <id>]             # what it asks for, and what is approved
whity-cli plugin core-grant-approve <plugin> <role> --tenant <id> # in that workspace only
whity-cli plugin core-grant-revoke <plugin> <role> --tenant <id>  # take it back there
whity-cli plugin core-grant-approve <plugin> <role> --all-workspaces  # every workspace, only if you mean it
```

`--tenant` approves in that one workspace, also when the plugin's role is
global, as it is when the plugin seeds its roles at boot (WHIT-1592). Before,
`--tenant` refused a global role and the only approval that worked held in
every workspace that turned the plugin on. One of `--tenant` or
`--all-workspaces` is now required, and the API refuses an approval without
`tenant_id` (`workspace_required`). Approvals for every workspace made before
keep working; take one back with `--all-workspaces`.

The same list, with Approve and Take back, is in Plugins, in the plugin's
details. An approval names the permissions it approves (the API refuses one
without them, `permissions_required`), grants exactly those and only what you hold yourself. It is recorded in `plugin_core_grants` with who
approved it and written to the audit log as `plugin.core_grant_approve` (and
`plugin.core_grant_revoke`). Turning the plugin off in a workspace removes the
approvals and the grants there. Turning it off or uninstalling it for the
installation, or its withdrawal by a signed revocation list, removes them in
every workspace; limiting who may use it removes them where it is off now.
Turning it on again does not bring them back: approve again. If removing them
fails, the answer carries a `warning` and the next plugin load tries again.
Updating a plugin keeps its approvals. An approval can also be taken back while
the plugin isn't loaded.

Separately, every member of staff can now put time off on their own calendar
without any calendar permission; someone else's still needs `calendar:write`
and `calendar:manage`.

## Rolling back

Check out the previous tag and restart (steps 5–6). The previous release's
code runs against the newer schema because a migration never takes away
what the previous release still uses: anything destructive, such as dropping a
column, waits for a later release than the one that stopped using it (see
"Two releases for anything destructive" in
[docs/ops/migrations.md](../ops/migrations.md)). So rolling
the code back one release is safe, but going back further may meet a column
that is already gone. Rolling the schema itself back uses
`migrate rollback` (mind the global-LIFO caveat documented in
[Plugin-Distribution.md](./Plugin-Distribution.md)) or the step-1 backup.

Once people have used the new version, `migrate rollback` can stop with
"Cannot roll back migration ...": going on would lose or rewrite what they did.
Nothing they did is lost by the refusal, but the migrations after that one are
already undone. Run `migrate run` to bring them back, then keep the new version,
run the previous code on the new schema, or restore the step-1 backup. The
backup loses everything done since it was made.
