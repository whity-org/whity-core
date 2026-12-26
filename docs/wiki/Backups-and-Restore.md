# Database backups & restore (WC-d)

Automated, encrypted, retained PostgreSQL backups for a sovereign deployment,
plus a rehearsed restore procedure. The scripts are **activate-by-config**: they
do nothing until you set the environment below.

**Did you install with `whity install`?** The scripts below don't fit that install: they aren't in
the install folder, its database isn't reachable from the host, and the images have no backup job.
Use [Backups of a `whity install`](#backups-of-a-whity-install) instead.

## Backups of a `whity install`

`whity update` backs up the database before each update. Nothing makes a daily backup for you, and
no backup includes uploaded files. Run these in the install folder. They work the same in bash, zsh
and PowerShell, and Whity keeps running.

```bash
mkdir manual-backup
docker compose exec -T postgres pg_dump -U whity -Fc -f /tmp/whity.dump whity_core
docker compose cp postgres:/tmp/whity.dump manual-backup/whity_core.dump
docker compose exec -T postgres rm /tmp/whity.dump
docker compose exec -T frankenphp tar -czf /tmp/storage.tgz -C /app storage
docker compose cp frankenphp:/tmp/storage.tgz manual-backup/storage.tgz
docker compose exec -T frankenphp rm /tmp/storage.tgz
cp .env manual-backup/.env
cp docker-compose.yml manual-backup/docker-compose.yml
```

Also copy `docker-compose.override.yml` and `Caddyfile` if you have them. Then move the folder to
another machine: a backup on the same server is lost with the server. It isn't encrypted, and
`.env` holds every secret, so keep it somewhere private. Skip the three `storage` lines if your
uploads are in a bucket.

To do this every night, put the commands in a script that names the folder by date and run it from
the server's own scheduler.

### Put it back

This replaces the database with the backup. **Run the lines one at a time**: `docker compose exec`
reads its input, so it would swallow the lines after it.

On the same server, start in the install folder. On a new one, make a folder, put the backed-up `.env`, `docker-compose.yml` and, if you had them, `docker-compose.override.yml`
and `Caddyfile` in it, and the backup under `manual-backup`. Don't run `whity install` there first:
it would make a database with other secrets.

```bash
docker compose down
docker compose up -d --wait postgres
docker compose cp manual-backup/whity_core.dump postgres:/tmp/restore.dump
docker compose exec -T postgres dropdb -U whity --force whity_core
docker compose exec -T postgres createdb -U whity whity_core
docker compose exec -T postgres pg_restore -U whity -d whity_core --no-owner --exit-on-error /tmp/restore.dump
docker compose exec -T postgres rm /tmp/restore.dump
docker compose up -d --wait
```

If the uploaded files are gone too, put them back. On the same server skip this, so files added
since the backup stay:

```bash
docker compose cp manual-backup/storage.tgz frankenphp:/tmp/storage.tgz
docker compose exec -T frankenphp tar -xzf /tmp/storage.tgz -C /app
docker compose exec -T frankenphp rm /tmp/storage.tgz
```

Then sign in and open a document with an attachment. If a workspace had been deleted, or somebody's
access ended, since the backup, do that again as described [below](#restore--scriptsrestore-dbsh---check-backup-file).

## Backup — `scripts/backup-db.sh`

Runs **on the deployment host** (where the DB lives), scheduled by the host's
cron — *not* by the compose `cron` service, which only runs the daily clean-ups, and *not* in CI (GitHub can't reach a sovereign
DB). It runs `pg_dump | gzip`, encrypts the result at rest (AES-256), optionally
uploads to S3-compatible storage, prunes old local copies, and writes
`${BACKUP_DIR}/.last-success` for a freshness metric/alert.

| Env | Purpose | Default |
|---|---|---|
| `DB_HOST` `DB_PORT` `DB_NAME` `DB_USER` `DB_PASSWORD` | source database (same as the app) | host/5432/whity_core |
| `BACKUP_ENCRYPTION_KEY` | AES-256 passphrase — **set this** (≥32 chars) | *(unset ⇒ NOT encrypted, warns)* |
| `BACKUP_DIR` | local staging dir | `/var/backups/whity` |
| `BACKUP_RETENTION_DAYS` | local prune horizon | `14` |
| `BACKUP_S3_BUCKET` | upload target (needs the `aws` CLI) | *(unset ⇒ local only)* |
| `BACKUP_S3_ENDPOINT` | endpoint for S3-compatible stores (MinIO, R2, …) | *(AWS default)* |
| `BACKUP_WAIT_FOR_DB_SECONDS` | wait this long for `pg_isready` before dumping | `120` |
| `BACKUP_MIN_BYTES` | a dump smaller than this is invalid | `10240` |
| `BACKUP_MIN_TABLE_DATA` | a dump with fewer table-data entries is invalid | `5` |

**Every dump is checked before it counts** (`scripts/lib/backup-check.sh`,
#1908). The dump is written to a temporary `.partial_…` name, then it must be
at least `BACKUP_MIN_BYTES`, pass `gzip -t`, end with pg_dump's `dump complete`
trailer and hold at least `BACKUP_MIN_TABLE_DATA` `COPY` blocks. Only then is it
renamed, encrypted, uploaded and the marker written. A dump that fails is kept
as `whity_….sql.gz.invalid` for inspection and the script exits non-zero
without touching the marker. Lower the floors only for a database that really
is that small (a fresh install with no data).

**Schedule it** (host crontab example — nightly at 02:30):

```cron
30 2 * * *  cd /opt/whity && BACKUP_ENCRYPTION_KEY=… BACKUP_S3_BUCKET=… \
            DB_USER=… DB_PASSWORD=… bash scripts/backup-db.sh >> /var/log/whity-backup.log 2>&1
```

**Alert on staleness and on bad dumps**: `ops/alerting/backup-freshness-textfile.sh`
exports the marker as `whity_backup_last_success_timestamp_seconds`
(`WhityBackupStale`) and also checks the newest dump in `BACKUP_DIR`, exporting
`whity_backup_latest_valid` (`WhityBackupLatestInvalid` fires on 0), plus
`whity_backup_latest_verified`, `whity_backup_latest_size_bytes` and
`whity_backup_latest_table_data_entries`. Give the exporter the same
`BACKUP_ENCRYPTION_KEY` so encrypted dumps are checked whole; without it only
the size floor applies and `whity_backup_latest_verified` is 0. A fresh marker
alone is not proof: a 20-byte gzip of nothing is fresh too.

## What people deleted stays in backups for a while

Deleting something in Whity removes it from the database and from file storage,
not from the backups made before. The same goes for what Whity deletes by
itself, such as private chats some months after their list ended. The copies go
when the backups run out:

- **Local dumps** after `BACKUP_RETENTION_DAYS` (14 days unless you changed it).
- **Copies in a bucket** when the bucket's own lifecycle rule removes them. The
  script never deletes there, so set a rule.
- **Copies of the file storage** when your own schedule for them removes them.

Tell people this when they ask for something to be deleted. After you restore a
backup, whatever was deleted since it was made is back. Private chats that were
already gone are counted again the next night and deleted a week later.

## Restore — `scripts/restore-db.sh [--check] [<backup-file>]`

Restores a backup into the database named by `DB_NAME` — point that at a **clean
restore target / standby**, never blindly at production. Decrypts `.enc` backups
with `BACKUP_ENCRYPTION_KEY`. Plain SQL dumps go through `psql`; pg_dump custom
or tar archives (`*.dump`, `*.tar`) through `pg_restore`.

It refuses a file that fails the same check as the backup (empty, below the
size floor, damaged, cut short, or too little table data) and says why. With no
file named it walks `BACKUP_DIR` newest first, names each newer dump it skips
with the reason, and restores the newest **valid** one. `--check` does the check
(and the pick) and stops, without touching a database:

```sh
BACKUP_DIR=/var/backups/whity BACKUP_ENCRYPTION_KEY=… bash scripts/restore-db.sh --check
```

After it returns, run migrations and verify:

```sh
# pull from S3 first if that is where the backup lives, then:
DB_NAME=whity_restore BACKUP_ENCRYPTION_KEY=… bash scripts/restore-db.sh whity_….sql.gz.enc
DB_NAME=whity_restore php public/index.php migrate run     # must be a no-op
DB_NAME=whity_restore php public/index.php migrate status  # must be clean
```

**Then take away again the access that had been taken away.** People removed or
switched off, roles made smaller, API keys, connected AI apps and devices ended
since the backup was made are back as they were on that day, and so are old
passwords. Before the site opens to people, go through the activity log since the
backup, if it still exists, and repeat each of these. If you can't tell, change
`JWT_SECRET`, which signs everybody out, and make new API keys.

**Then delete again what had been deleted.** A backup from before a workspace was
deleted has that workspace in it, so restoring it brings the workspace back.
Before the site opens to people:

```sh
DB_NAME=whity_restore whity-cli workspace:purge --again        # lists them, changes nothing
DB_NAME=whity_restore whity-cli workspace:purge --again --yes  # deletes them again
```

Whity keeps the list outside the database, in the installation's file storage
under `deleted-workspaces/`, one small file per workspace with its number and
dates and nothing else. So use the storage as it is now, not an old copy of it.
A new workspace that was given the same number after the restore is not on the
list: the date the workspace was made has to match too.

The same command names the workspaces that an owner had **kept** since, and that
the backup has closed again. They are never deleted, but they stay closed until
an owner opens My workspaces and chooses "Keep the workspace". Those notes are
under `kept-workspaces/`. If the operator's activity log says that keeping one
could not be noted, open that workspace again before the hourly job runs. As a
last guard, a request whose date is more than two days past waits until you
delete that workspace again on the Tenants page.

**If the installation's files are in a bucket with versioning on,** deleting a
file there only hides it: the bucket keeps the old version. Whity doesn't delete
old versions. Give the bucket a lifecycle rule that removes them after as many
days as you keep backups, so that a deleted workspace's files are really gone by
then. A workspace's own bucket is never touched.

## Rehearsed drill (RTO/RPO)

`.github/workflows/backup-restore-drill.yml` runs the real backup→restore
round-trip (encryption on) against a throwaway PostgreSQL weekly, on demand, and
on any PR that touches the scripts — asserting the restored copy has the seeded
data and is migration-consistent, and printing the restore duration (RTO).
It also proves the guard: an empty (20-byte) dump and a damaged one must be
refused by `restore-db.sh`, the no-file restore must skip them for the real
dump, and the freshness exporter must report `whity_backup_latest_valid 0`.

- **RPO** is set by the backup *cadence* (nightly cron ⇒ ≤24h). Tighten by
  scheduling more frequently and/or enabling WAL archiving (future work).
- **RTO** is the restore duration the drill reports, plus your host's provision +
  DNS cutover time. Re-run the drill after any schema/scale change.

Practice a real restore-to-clean-stack (download from S3 → restore → migrate →
smoke `/api/health`) before relying on it in an incident.
