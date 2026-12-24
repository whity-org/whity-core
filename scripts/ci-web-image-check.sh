#!/usr/bin/env bash
#
# The web image ships without the compiler's cache (about 1.9 GB, WHIT-1848),
# and `next start` can still make .next/cache as the node user: it answers a
# page, and keeps the picture it optimised there.
#
#   scripts/ci-web-image-check.sh <image>
set -euo pipefail

image="${1:?usage: ci-web-image-check.sh <image>}"
repo="$(cd "$(dirname "$0")/.." && pwd)"
name="web-image-check-$$"
cache=/app/web/.next/cache

left="$(docker run --rm --entrypoint sh "$image" -c "find $cache -type f 2>/dev/null | head -n 5")"
if [ -n "$left" ]; then
  echo "::error::$image carries the build's cache in $cache. web/Dockerfile must delete it in the step that builds."
  echo "$left"
  exit 1
fi

trap 'docker logs "$name" 2>&1 | tail -n 20; docker rm -f "$name" >/dev/null 2>&1 || true' EXIT
docker run -d --name "$name" -p 127.0.0.1::3000 \
  -v "$repo/web/e2e/fixtures/plugin-upload/SplashFixture/pictures/hills.png:/app/web/public/image-check.png:ro" "$image" >/dev/null
url="http://$(docker port "$name" 3000/tcp | head -n 1)"
curl -fsS --retry 30 --retry-delay 2 --retry-all-errors -o /dev/null "$url/login"
type="$(curl -fsS -H 'Accept: image/webp' -o /dev/null -w '%{content_type}' "$url/_next/image?url=%2Fimage-check.png&w=640&q=75")"
[ "$type" = image/webp ] || { echo "::error::The optimised picture came back as '$type'."; exit 1; }
# Written after the answer.
for _ in $(seq 1 10); do
  kept="$(docker exec "$name" find "$cache/images" -type f 2>/dev/null | head -n 1 || true)"
  [ -n "$kept" ] && break
  sleep 1
done
[ -n "$kept" ] || { echo "::error::next start could not write $cache."; exit 1; }
echo "No build cache in the image ($(docker image inspect -f '{{.Size}}' "$image" | numfmt --to=si)), a page and an optimised picture answered, and $kept was written by $(docker exec "$name" id -un)."
