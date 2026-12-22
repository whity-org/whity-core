#!/bin/sh
# Written by `whity dev`. Copies the product's plugin into this container, then
# again within a second of every save, and runs the given command. A copy, not a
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

copy() {
    cd /product/plugin || return
    files > /tmp/product-files
    (cd "${target:?}" && files) > /tmp/copied-files
    comm -13 /tmp/product-files /tmp/copied-files | while IFS= read -r old; do
        rm -f "${target:?}/${old:?}"
    done
    while IFS= read -r file; do
        [ ! -e "$target/$file" ] || [ "$file" -nt "$target/$file" ] || [ "$file" -ot "$target/$file" ] || continue
        usable "$file" || continue
        mkdir -p "$(dirname "$target/$file")"
        # Whole files only: a server never sees one half written.
        cp --preserve=timestamps "$file" "$target/$file.copying" && chmod -R a+rX "$target" \
            && mv "$target/$file.copying" "$target/$file"
    done < /tmp/product-files
}

mkdir -p "$target"
copy
(while sleep 1; do copy; done) &
cd /app || exit 1
exec "$@"
