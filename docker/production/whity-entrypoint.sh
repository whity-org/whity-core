#!/bin/sh
# Entrypoint of the release image (READINESS CO-26): the app and every worker
# run as www-data, not root.
#
# The container starts as root only to do two things, then drops to www-data
# for good before anything else runs:
#
#  1. Make the writable directories www-data's. An install that ran as root
#     has a storage volume full of root-owned files; this hands them over the
#     first time this image starts on it. A marker file records that it was
#     done, so later starts cost one `stat` per directory, not a walk of the
#     whole volume. The directories: /app/storage (uploads, documents,
#     backups), /app/plugins (installs and the manifest cache), and /data and
#     /config (Caddy's state). A directory that can't be changed (a host bind
#     mount on some platforms) is reported and left as it is.
#
#  2. Start the given command as www-data. Every container that runs this
#     image goes through here: the web server and the queue, scheduler, events
#     relay and health-watch workers, whatever command a compose file gives.
#
# Binding :80 needs no capability: Docker (20.10 and later) lets an
# unprivileged process bind low ports inside a container's own network
# namespace (net.ipv4.ip_unprivileged_port_start=0).
#
# Roll-back switch: WHITY_RUN_AS_ROOT=1 skips both steps and runs the command
# as root, exactly as before this change. Files www-data created stay readable
# by root, so nothing else needs undoing; and the next start without the switch
# hands over whatever root created meanwhile.
#
# An image built from this one, with a plugin inside, can do step 1 for
# /app/plugins while it is built, so a new container starts without walking it:
#
#   RUN whity-entrypoint own-plugins
#
# It must come after the last file copied into /app/plugins.
set -eu

if [ "${1:-}" = "own-plugins" ]; then
    chown -hR www-data:www-data /app/plugins
    rm -f /app/plugins/.whity-owner-www-data
    (umask 077 && : > /app/plugins/.whity-owner-www-data)
    chown -h www-data:www-data /app/plugins/.whity-owner-www-data
    exit 0
fi

# Live updates (WHIT-1495) sign with JWT_SECRET, and Caddy refuses to start
# without it. An install that gives it in /app/.env only, where Caddy can't see
# it, starts without live updates instead; chat then polls.
if [ -z "${JWT_SECRET:-}" ] && [ "${CADDY_SERVER_EXTRA_DIRECTIVES:-}" = "import /app/docker/realtime.caddyfile" ]; then
    unset CADDY_SERVER_EXTRA_DIRECTIVES
    case "${1:-}" in
        -*) echo "[entrypoint] JWT_SECRET is not in the container's environment: live updates are off, and chat asks for news every few seconds." >&2 ;;
    esac
fi

if [ "$(id -u)" = "0" ] && [ "${WHITY_RUN_AS_ROOT:-}" != "1" ]; then
    owner_uid="$(id -u www-data)"
    for dir in /app/storage /app/plugins /data /config; do
        if [ -L "$dir" ]; then
            echo "[entrypoint] WARNING: refusing symlinked directory $dir" >&2
            continue
        fi
        [ -d "$dir" ] || mkdir -p "$dir"
        marker="$dir/.whity-owner-www-data"
        if [ -L "$marker" ]; then
            rm -f "$marker"
        fi
        if [ ! -f "$marker" ] || [ "$(stat -c %u "$dir")" != "$owner_uid" ]; then
            started="$(date +%s)"
            if chown -hR www-data:www-data "$dir" 2>/dev/null; then
                rm -f "$marker"
                (umask 077 && : > "$marker") && chown -h www-data:www-data "$marker"
                echo "[entrypoint] $dir now belongs to www-data ($(( $(date +%s) - started ))s)" >&2
            else
                echo "[entrypoint] WARNING: could not give $dir to www-data; writes there may fail. Set WHITY_RUN_AS_ROOT=1 to run as root." >&2
            fi
        fi
    done

    exec setpriv --reuid=www-data --regid=www-data --init-groups -- docker-php-entrypoint "$@"
fi

# Running as root on purpose (the roll-back switch): anything created now is
# root's, so forget that the directories were handed over. The next start
# without the switch walks them again.
if [ "$(id -u)" = "0" ]; then
    for dir in /app/storage /app/plugins /data /config; do
        rm -f "$dir/.whity-owner-www-data" 2>/dev/null || true
    done
fi

exec docker-php-entrypoint "$@"
