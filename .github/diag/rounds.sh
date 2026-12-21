#!/usr/bin/env bash
# DIAGNOSTIC, NOT FOR MERGE. rounds.sh APP: a cold server four times (two
# in each mode), three streamed responses each, and for every one the time
# to its first byte beside the file syncs the server made before it.
set -uo pipefail
app=$1
here=$(cd "$(dirname "$0")" && pwd)
cd "$app"
for round in 1 2 3 4; do
  mode=isolated
  (( round % 2 == 0 )) && mode=fibers
  rm -f "$RUNNER_TEMP/strace.out" "$RUNNER_TEMP/requests"
  php artisan octane:cairo --workers=1 "--mode=$mode" "--binary=$CAIRO_BINARY" --port=18931 > "$RUNNER_TEMP/server.log" 2>&1 &
  for _ in $(seq 1 300); do
    curl -fs -o /dev/null http://127.0.0.1:18931/octane-test/hello && break
    sleep 0.1
  done
  for path in stream stream/generator events; do
    start=$(date +%s.%N)
    times=$(curl -s -o /dev/null -w '%{time_starttransfer} %{time_total}' "http://127.0.0.1:18931/octane-test/$path")
    echo "$mode $path $start $times" >> "$RUNNER_TEMP/requests"
  done
  sleep 1
  pkill -f 'octane:cairo' || true
  sleep 2
  pkill -f 'linux-amd64 serve' || true
  sleep 1
  python3 "$here/first-byte.py" "$RUNNER_TEMP/requests" "$RUNNER_TEMP/strace.out"
done
