#!/usr/bin/env bash
#
# An upgrade rehearsed as an operator lives it, on the published images and the
# production compose file: the last release with sample data, then the new code,
# then back again.
#
#   1. The last release, with sample data. Every page is opened in a browser. A
#      form is answered with a file, and an invoice issued; after every step
#      below somebody signs in and they must read the same.
#   2. The new images: stop, back up, migrate, start (the order of `whity
#      update`). Nobody has to sign in again, and no table lost a row.
#   3. Back to the last release's images on the new schema, as
#      docs/wiki/Core-Update.md, "Rolling back", says is safe.
#   4. `migrate rollback` of every new migration: the schema is the old one again.
#   5. The backup, restored.
#   6. Updated again, and used. Now going back with `migrate rollback` can be
#      refused, because it would lose what people did. The refusal has to lose
#      nothing, `migrate run` has to bring the new version back, and the backup
#      is the way to the old one: taken and restored with the operator's own
#      scripts, encrypted.
#
# How long each part took is in times.txt.
#
# scripts/ci-upgrade-boot-check.sh is the quick check on every pull request; it
# covers the new code on the old schema, which this doesn't repeat.
#
# Environment:
#   FROM_TAG   release to start from, e.g. v0.2.40
#   TO_TAG     published image tag to upgrade to, e.g. develop
#   PLAYWRIGHT folder whose node_modules has `playwright`
#   OUT        folder for the results
set -euo pipefail

: "${FROM_TAG:?}" "${TO_TAG:?}" "${PLAYWRIGHT:?}" "${OUT:?}"
repo="$(cd "$(dirname "$0")/.." && pwd)"
dir="$(mktemp -d)"
mkdir -p "$OUT"
cd "$dir"

hex() { openssl rand -hex "$1"; }
password="Rehearsal-$(hex 8)"
echo "::add-mask::$password"
cat > .env <<EOF
COMPOSE_PROJECT_NAME=whityrehearsal
COMPOSE_PROFILES=render
WHITY_VERSION=$FROM_TAG
APP_ENV=production
APP_URL=http://localhost:3100
CORS_ALLOWED_ORIGINS=http://localhost:3100
BIND_ADDRESS=127.0.0.1
WEB_PORT_HOST=3100
APP_PORT_HOST=8100
DB_USER=whity
DB_NAME=whity_core
DB_PASSWORD=$(hex 24)
JWT_SECRET=$(hex 32)
ENCRYPTION_KEY=$(hex 32)
RENDER_SHARED_SECRET=$(hex 32)
WHITY_CLIENT_IP_SECRET=$(hex 32)
RATE_LIMIT_ENABLED=0
INITIAL_SYSTEM_ADMIN_EMAIL=operator@example.com
INITIAL_SYSTEM_ADMIN_PASSWORD=$password
INITIAL_ADMIN_PASSWORD=$password
INITIAL_USER_PASSWORD=$password
INITIAL_SUPERUSER_PASSWORD=$password
EOF

git -C "$repo" show "$FROM_TAG:docker/production/docker-compose.yml" > compose.old.yml
cp "$repo/docker/production/docker-compose.yml" compose.new.yml

compose() { docker compose "$@"; }
cli() { compose run --rm -T frankenphp php bin/whity-cli "$@"; }
sql() { compose exec -T postgres psql -U whity -d whity_core -At -v ON_ERROR_STOP=1 -c "$1"; }

use() { # <tag> <compose file>
  sed -i "s/^WHITY_VERSION=.*/WHITY_VERSION=$1/" .env
  cp "$2" docker-compose.yml
}

start() {
  compose up -d --remove-orphans
  # The workers have no healthcheck, and `--wait` refuses such a service.
  compose up -d --wait --wait-timeout 180 postgres frankenphp web render
  sleep 15
  local bad
  bad="$(docker ps -a --filter label=com.docker.compose.project=whityrehearsal --format '{{.Names}} {{.Status}}' | grep -vE ' Up ' || true)"
  [ -z "$bad" ] || { echo "::error::Not running: $bad"; exit 1; }
}

stop_writers() { compose stop frankenphp web render queue-worker events-relay scheduler health-watch; }

counts() { # rows in every table, one per line
  sql "SELECT format('SELECT %L || '' '' || count(*) FROM %I', tablename, tablename) FROM pg_tables WHERE schemaname='public' ORDER BY 1" \
    | sed 's/$/;/' | compose exec -T postgres psql -U whity -d whity_core -At | sort > "$1"
}

# Tables whose rows come and go while the app runs.
PASSING='^(sessions|jobs|job_|queue|event_outbox|event_listener_runs|shared_store|kv_|cache|health_|service_health|rate_|scheduled_|refresh_tokens|revoked_)'

none_lost() { # <before> <after> <when>
  local lost
  lost="$(join "$1" "$2" | awk '$3 < $2 {print $1": "$2" -> "$3}' | grep -vE "$PASSING" || true)"
  if [ -n "$lost" ]; then echo "::error::Rows gone $3:"; echo "$lost"; exit 1; fi
  local tables
  tables="$(join -v1 "$1" "$2" || true)"
  [ -z "$tables" ] || { echo "::error::Tables gone $3: $tables"; exit 1; }
  echo "No table lost a row $3."
}

timed() { # <what> <command...>
  local what="$1" from=$SECONDS; shift
  "$@"
  echo "$((SECONDS - from)) s  $what" | tee -a "$OUT/times.txt"
}

backup() { compose exec -T postgres pg_dump -U whity -Fc whity_core > before.dump; }

schema() { # the schema without what a dump says about itself; a column put back is last, so lines are sorted
  compose exec -T postgres pg_dump -U whity -s --no-owner --no-privileges whity_core \
    | grep -vE '^(--|\\|SET |SELECT pg_catalog|$)' | sed -E 's/[[:space:]]+/ /g; s/,$//' | sort > "$1"
}

walk() { # <name> <sign-in|keep> <all|main>
  echo "::group::Pages: $1"
  PASSWORD="$password" OUT="$OUT" PLAYWRIGHT="$PLAYWRIGHT" node "$repo/scripts/ci-upgrade-rehearsal-pages.mjs" "$@" | tee "$OUT/pages-$1.txt"
  echo "::endgroup::"
}

things() { # <make|check> [when]: a form, its answer, a file and an invoice
  PASSWORD="$password" OUT="$OUT" PLAYWRIGHT="$PLAYWRIGHT" node "$repo/scripts/ci-upgrade-rehearsal-things.mjs" "$@" | tee -a "$OUT/things.txt"
}

logs() {
  local code=$?
  if [ "$code" -ne 0 ]; then compose ps -a || true; compose logs --tail 80 --no-color || true; fi
  compose logs --no-color > "$OUT/containers.log" 2>&1 || true
  compose down -v --remove-orphans >/dev/null 2>&1 || true
  exit "$code"
}
trap logs EXIT

echo "== 1. $FROM_TAG with sample data"
use "$FROM_TAG" compose.old.yml
compose pull -q
compose up -d --wait postgres
cli migrate run | tail -n 2
cli seed --with-fixtures > /dev/null
cli seed --with-fixtures --with-document-demo > /dev/null
cli seed --with-fixtures --with-billing-demo > /dev/null
cli scale:seed --tenants=20 --users-per-tenant=200 | tail -n 8
cli i18n:sync --all | tail -n 1
start
walk before sign-in all
things make
stop_writers
counts "$OUT/rows-before.txt"
schema "$OUT/schema-before.txt"
last="$(sql 'SELECT max(id) FROM core_schema_migrations')"

echo "== 2. Upgrade to $TO_TAG"
updating=$SECONDS
timed 'backup' backup
use "$TO_TAG" compose.new.yml
compose pull -q
migrate() { cli migrate run | tee "$OUT/migrate.txt" | tail -n 40; }
timed 'migrations, on the sample data' migrate
counts "$OUT/rows-after.txt"
none_lost "$OUT/rows-before.txt" "$OUT/rows-after.txt" "in the upgrade"
cli i18n:sync --all | tail -n 1
start
echo "$((SECONDS - updating)) s  the whole update, stopped to started (images and this script's checks included)" | tee -a "$OUT/times.txt"
curl -fsS http://localhost:8100/api/build | tee "$OUT/build.json"; echo
grep -Eq '"pending_migration_count": *0[,}]' "$OUT/build.json" || { echo "::error::Migrations are still pending."; exit 1; }
cli render:check
walk after keep all
walk after-sign-in sign-in main
things check after-sign-in

echo "== 3. $FROM_TAG on the new schema"
stop_writers
use "$FROM_TAG" compose.old.yml
start
walk back-old-code sign-in all
things check back-old-code

echo "== 4. Every new migration rolled back"
stop_writers
use "$TO_TAG" compose.new.yml
new="$(sql "SELECT count(*) FROM core_schema_migrations WHERE id > $last")"
echo "$new new migrations"
for _ in $(seq 1 "$new"); do cli migrate rollback | grep -E 'Rolling|rolled|✗' | tail -n 1; done
[ "$(sql 'SELECT max(id) FROM core_schema_migrations')" = "$last" ] || { echo "::error::Not every new migration was rolled back."; exit 1; }
schema "$OUT/schema-rolled-back.txt"
counts "$OUT/rows-rolled-back.txt"
none_lost "$OUT/rows-before.txt" "$OUT/rows-rolled-back.txt" "in the rollback"
if ! diff "$OUT/schema-before.txt" "$OUT/schema-rolled-back.txt" > "$OUT/schema.diff"; then
  echo "::warning::The rolled back schema is not the same, line for line:"
  head -n 60 "$OUT/schema.diff"
fi
use "$FROM_TAG" compose.old.yml
start
walk rolled-back sign-in all
things check rolled-back

echo "== 5. The backup, restored"
stop_writers
empty_database() {
  compose exec -T postgres dropdb -U whity --force whity_core
  compose exec -T postgres createdb -U whity whity_core
}
restore() {
  empty_database
  compose exec -T postgres pg_restore -U whity -d whity_core --no-owner --exit-on-error /tmp/before.dump
}
compose cp before.dump postgres:/tmp/before.dump
timed 'restore' restore
counts "$OUT/rows-restored.txt"
diff "$OUT/rows-before.txt" "$OUT/rows-restored.txt" || { echo "::error::The restored backup has other rows."; exit 1; }
start
walk restored sign-in main
things check restored

echo "== 6. Updated again and used, then back"
stop_writers
# The operator's own scripts, where PostgreSQL's own tools are.
compose exec -T postgres mkdir -p /tmp/whity
compose cp "$repo/scripts" postgres:/tmp/whity/scripts
backup_key="$(hex 32)"
echo "::add-mask::$backup_key"
ops() { # <script> [arguments]
  compose exec -T -e DB_HOST=127.0.0.1 -e DB_USER=whity -e DB_NAME=whity_core -e "DB_PASSWORD=$(sed -n 's/^DB_PASSWORD=//p' .env)" \
    -e BACKUP_DIR=/tmp/whity/backups -e "BACKUP_ENCRYPTION_KEY=$backup_key" postgres bash "/tmp/whity/scripts/$1" "${@:2}"
}
counts "$OUT/rows-at-backup.txt"
timed 'backup with backup-db.sh, encrypted' ops backup-db.sh
use "$TO_TAG" compose.new.yml
cli migrate run | tail -n 2
cli i18n:sync --all | tail -n 1
start
# The try-out is refused on a live installation, so this one command says it is not.
compose run --rm -T -e APP_ENV=test -e "REVIEW_DEMO_PASSWORD=$password" frankenphp php bin/whity-cli seed --with-review-demo | tail -n 6
mapfile -t routes < <(sql "SELECT r.id FROM document_routes r JOIN tenants t ON t.id = r.tenant_id WHERE t.slug = 'review-demo' ORDER BY r.id")
[ "${#routes[@]}" -eq 2 ] || { echo "::error::The try-out has ${#routes[@]} applications, not 2."; exit 1; }
PASSWORD="$password" PLAYWRIGHT="$PLAYWRIGHT" node "$repo/scripts/ci-upgrade-rehearsal-use.mjs" "${routes[@]}" \
  "$(sql "SELECT profile_id FROM profile_emails WHERE email = 'head@review.example.com'")"
stop_writers
counts "$OUT/rows-used.txt"
schema "$OUT/schema-used.txt"
# By name: one that is undone and run again gets a new id.
ran="$(sql 'SELECT migration_name FROM core_schema_migrations ORDER BY migration_name')"

refused=''
while [ "$(sql 'SELECT max(id) FROM core_schema_migrations')" != "$last" ]; do
  at="$(sql 'SELECT max(id) FROM core_schema_migrations')"
  if answer="$(cli migrate rollback 2>&1)" && [ "$(sql 'SELECT max(id) FROM core_schema_migrations')" != "$at" ]; then continue; fi
  refused="$answer"
  break
done
if [ -z "$refused" ]; then
  echo "::warning::No migration refused to be rolled back after use."
else
  echo "$refused" | tee "$OUT/refused.txt" | tail -n 8
  # Written for the operator, not a database error.
  grep -q 'Cannot roll back' "$OUT/refused.txt" || { echo "::error::It stopped without saying why."; exit 1; }
fi
undone="$(sql 'SELECT count(*) FROM core_schema_migrations')"
cli migrate run | tail -n 5
[ "$(sql 'SELECT migration_name FROM core_schema_migrations ORDER BY migration_name')" = "$ran" ] || { echo "::error::The migrations did not come back."; exit 1; }
echo "$(( $(sql 'SELECT count(*) FROM core_schema_migrations') - undone )) migrations were undone before the refusal and came back"
counts "$OUT/rows-after-refusal.txt"
schema "$OUT/schema-after-refusal.txt"
diff "$OUT/schema-used.txt" "$OUT/schema-after-refusal.txt" || { echo "::error::The schema changed after a refused rollback."; exit 1; }
# A migration that was undone and came back starts empty; only its own tables may.
join "$OUT/rows-used.txt" "$OUT/rows-after-refusal.txt" | awk '$3 < $2 {print $1": "$2" -> "$3}' | grep -vE "$PASSING" \
  | tee "$OUT/lost-by-trying.txt" || true
if grep -qE '^(document_|form_|route_opinions)' "$OUT/lost-by-trying.txt"; then echo "::error::Trying to go back lost people's work."; exit 1; fi
start
walk after-refusal sign-in all
things check after-refusal

echo "The old images on a used new schema"
stop_writers
use "$FROM_TAG" compose.old.yml
start
walk used-old-code sign-in all
things check used-old-code

echo "And the backup, the way back"
stop_writers
empty_database
timed 'restore with restore-db.sh' ops restore-db.sh
counts "$OUT/rows-restored-again.txt"
diff "$OUT/rows-at-backup.txt" "$OUT/rows-restored-again.txt" || { echo "::error::The restored backup has other rows."; exit 1; }
start
walk restored-again sign-in main
things check restored-again

echo "== Times"
cat "$OUT/times.txt"
echo "Upgrade rehearsal passed: $FROM_TAG -> $TO_TAG and back."
