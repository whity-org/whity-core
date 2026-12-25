#!/usr/bin/env bash
#
# A pull request into develop must not delete a changelog.d fragment that it
# did not add itself.
#
# A branch built on files copied from an older develop silently brings back old
# versions of files and deletes whatever landed since: fixes, their tests and
# their changelog.d fragments. The test suite stays green, because the tests
# that guarded those fixes are deleted too. A deleted fragment is the one
# reliable trace such a branch leaves, so this check refuses it.
#
# A fragment the PR added and later deleted never appears in the diff against
# the merge base, so it passes. A renamed fragment passes too (-M).
#
# Releases consume fragments, so these branches are exempt:
#   release/X.Y.Z             release-prepare.yml, release PR into main
#   chore/back-merge-vX.Y.Z   release.yml, back-merge of main into develop
#
# Usage: scripts/ci-deleted-change-notes.sh [base] [head] [branch]
#   base    target branch to compare with. Default: origin/develop.
#   head    the PR's commit. Default: HEAD.
#   branch  the PR's branch name. Default: $GITHUB_HEAD_REF.

set -euo pipefail

base="${1:-origin/develop}"
head="${2:-HEAD}"
branch="${3:-${GITHUB_HEAD_REF:-}}"

case "$branch" in
  release/* | chore/back-merge-*)
    echo "Branch '$branch' is a release or back-merge branch; releases consume change notes. Skipped."
    exit 0
    ;;
esac

# In a shallow checkout the merge base is missing and the answer would be
# wrong, not merely absent. Refuse instead of guessing.
if [ "$(git rev-parse --is-shallow-repository)" = "true" ]; then
  echo "::error::This check needs the full history (actions/checkout with fetch-depth: 0)."
  exit 1
fi

if ! merge_base="$(git merge-base "$base" "$head")"; then
  echo "::error::No merge base between $base and $head."
  exit 1
fi

deleted="$(git diff -M --diff-filter=D --name-only "$merge_base" "$head" -- changelog.d/)"

if [ -n "$deleted" ]; then
  list="$(printf '%s' "$deleted" | paste -sd ' ' -)"
  echo "::error::This pull request deletes change notes that it did not add: ${list}. That usually means some files came from an older copy of develop and would undo recent fixes. Rebuild the branch from the current develop and copy in only your own files, then check \`git diff origin/develop --stat\`."
  printf '%s\n' "$deleted" | sed 's/^/  deleted: /'
  exit 1
fi

echo "No change notes deleted (compared with $base at ${merge_base:0:9})."
