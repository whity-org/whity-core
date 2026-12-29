#!/bin/sh
# Written by `whity dev`. Copies the product's plugin into this container, then
# again soon after every save, and runs the given command. A copy, not a
# mount: the servers inside watch for changes, and changes on a mounted Windows
# or macOS folder don't reach them.
target="${1:?the plugin folder to fill}"
shift
said=''

files() { find . -name node_modules -prune -o -type f -print | sort; }

# A PHP file with a syntax error stops the whole app, so the last good one stays.
usable() {
    case "$1" in *.php) ;; *) return 0 ;; esac
    command -v php > /dev/null || return 0
    problem="$(php -l "$1" 2>&1)" && return 0
    problem="$(echo "$problem" | grep -m 1 'error')"
    [ "$problem" = "$said" ] || echo "[whity dev] Not loaded until it is fixed: $problem" >&2
    said="$problem"
    return 1
}

# Every file with its time and size, one per line. The time and size are read
# together with the name, so a look at a slow mounted folder is one walk.
listing() { find . -name node_modules -prune -o -type f -printf '%T@ %s %p\n' | sort; }

# The web app serves a plugin's web/public files from its own public folder.
assets() {
    [ -d /app/web/public ] || return 0
    out="/app/web/public/plugin-assets/${target##*/}"
    rm -rf "${out:?}"
    [ -d "$target/web/public" ] || return 0
    mkdir -p "$out" && cp -r "$target/web/public/." "$out/"
}

copy() {
    cd /product/plugin || return
    listing > /tmp/product-now
    cmp -s /tmp/product-now /tmp/product-last && return
    touch /tmp/product-last
    comm -13 /tmp/product-last /tmp/product-now | cut -d ' ' -f 3- > /tmp/changed-files
    comm -3 /tmp/product-last /tmp/product-now | grep -q ' \./web/public/' && public=1 || public=''
    cut -d ' ' -f 3- /tmp/product-now | sort > /tmp/product-files
    (cd "${target:?}" && files) > /tmp/copied-files
    comm -13 /tmp/product-files /tmp/copied-files | while IFS= read -r old; do
        rm -f "${target:?}/${old:?}"
    done
    failed=''
    while IFS= read -r file; do
        [ ! -e "$target/$file" ] || [ "$file" -nt "$target/$file" ] || [ "$file" -ot "$target/$file" ] || continue
        usable "$file" || continue
        mkdir -p "$(dirname "$target/$file")"
        # Whole files only: a server never sees one half written.
        cp --preserve=timestamps "$file" "$target/$file.copying" && chmod a+r "$target/$file.copying" \
            && mv "$target/$file.copying" "$target/$file" || failed=1
    done < /tmp/changed-files
    [ -z "$public" ] || assets
    # A file that couldn't be read, while an editor held it, is tried again.
    [ -n "$failed" ] || mv /tmp/product-now /tmp/product-last
}

umask 022
mkdir -p "$target"
rm -f /tmp/product-last
copy
# It rests at least as long as it worked: on a slow folder one walk can take
# many seconds, and without a rest the pages would wait for the disk.
(while :; do
    began="$(date +%s)"
    copy
    sleep "$(($(date +%s) - began + 1))"
done) &
cd /app || exit 1
exec "$@"
