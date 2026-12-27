#!/usr/bin/env bash
#
# ParaTest with a time limit that explains itself (WHIT-2001).
#
#   scripts/ci-paratest.sh <minutes> [paratest arguments...]
#
# ParaTest prints dots, so a run that hangs says nothing about where. When the
# minutes are up this prints the test each worker is on (Tests\Support\RunningTestNote
# writes them) and the processes still alive, then stops the run as failed. A worker
# whose last line is "finished" was past its tests: writing coverage or its report.
# The job's own timeout-minutes is higher, so this always gets to speak first.
set -uo pipefail

minutes="${1:?minutes}"
shift

RUNNING_TESTS_DIR="$(mktemp -d)"
export RUNNING_TESTS_DIR

# Its own process group, so the workers and what they started stop with it.
set -m
"${PARATEST_BIN:-vendor/bin/paratest}" "$@" &
run=$!
set +m
trap 'kill -TERM -- "-${run}" 2>/dev/null; exit 143' TERM INT

limit=$(awk -v m="$minutes" 'BEGIN { print int(m * 60) }')
deadline=$((SECONDS + limit))
while kill -0 "$run" 2>/dev/null; do
  if [ "$SECONDS" -ge "$deadline" ]; then
    echo
    echo "::error title=PHPUnit hung::The tests were still running after ${minutes} minutes. The lines below say which test each worker was on."
    echo "Time now: $(date -u +%H:%M:%S) UTC. Each worker's last test, and when that was written:"
    for note in "$RUNNING_TESTS_DIR"/*; do
      [ -f "$note" ] && printf 'worker %s: %s\n' "$(basename "$note")" "$(cat "$note")"
    done
    echo "Processes still alive:"
    ps -eo pid,ppid,etime,stat,wchan:24,args --forest 2>/dev/null | grep -v ' \[' | cut -c1-220 || true
    # Not TERM: ParaTest would answer with a page of its own about the crash.
    kill -KILL -- "-${run}" 2>/dev/null
    exit 1
  fi
  sleep 2
done
wait "$run"
