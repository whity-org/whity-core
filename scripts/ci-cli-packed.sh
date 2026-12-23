#!/usr/bin/env bash
#
# @whity/cli as npm would serve it: packed, installed in an empty folder outside
# this repository, and every command of the "build your product" guides run from
# there. A file missing from `files`, or an import that only resolves inside the
# workspace, fails here and not on somebody's computer.
#
# Needs Docker (`whity dev` and `whity check`) and Node 22.18 or newer (skin.ts).
set -euo pipefail

repo="$(cd "$(dirname "$0")/.." && pwd)"
work="$(mktemp -d)"
node -v
(cd "$repo/packages/cli" && npm pack --silent --pack-destination "$work")
mkdir "$work/tool" "$work/empty"
npm install --silent --no-audit --no-fund --prefix "$work/tool" "$work"/whity-cli-*.tgz
whity() { "$work/tool/node_modules/.bin/whity" "$@"; }

preview() { # <folder>: the preview answers, then stops
  (cd "$1" && exec "$work/tool/node_modules/.bin/whity" skin preview --port 4417) & local pid=$!
  curl -fsS --retry 20 --retry-delay 1 --retry-connrefused -o "$work/preview.html" http://127.0.0.1:4417/
  kill "$pid"; wait "$pid" || true
  grep -qi '<!doctype html' "$work/preview.html"
}

echo "== A skin from one colour"
cd "$work/empty"
whity skin make --colour "#2f6f62" --feel calm
whity skin check
whity skin build
preview "$work/empty"

echo "== A skin in TypeScript, with nothing installed beside it"
mkdir -p "$work/typed/plugin/skin"
cat > "$work/typed/plugin/skin/skin.ts" <<'TS'
import { defineSkin, skinFromColour } from '@whity/plugin-sdk/skin';

const start = skinFromColour('#2f6f62', {
  id: 'sample.fernlight',
  name: { en: 'Fernlight Clinic', ar: 'عيادة فيرنلايت' },
  personality: 'calm',
});

export default defineSkin({
  ...start,
  words: {
    strings: {
      'admin:contacts.title': { en: 'Patients', ar: 'المرضى' },
    },
  },
});
TS
cd "$work/typed"
whity skin build
whity skin check
grep -q 'المرضى' plugin/skin/skin.json
preview "$work/typed"

echo "== A product on the newest release"
cd "$work"
whity new Learnco --record Course
cd learnco
trap 'whity dev --stop || true' EXIT
whity dev
curl -fsS -o /dev/null "http://127.0.0.1:$(docker ps --format '{{.Ports}}' | grep -oE '127\.0\.0\.1:32[0-9]+' | head -n 1 | cut -d: -f2)/login"
whity dev --stop
whity check
echo "The packed @whity/cli works."
