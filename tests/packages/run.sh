#!/usr/bin/env bash
# run.sh DIR [CAIRO]: the package suite on the app that setup.sh made in DIR.
# `cairo:check` must pass the app, and every package's route must give each
# of many users at once their own answer: in isolated mode, which says that
# the app and its routes are right, and then in fiber mode on ONE PHP thread
# with 8 apps: an app boots when a request finds none idle, beside the apps
# that serve, and the thread is replaced with all its apps every 1,600
# requests.
set -euo pipefail
dir=$1
cairo=${2:-$(command -v cairo)}
here=$(cd "$(dirname "$0")" && pwd)
port=${PORT:-8089}
cd "$dir"

php artisan cairo:check --binary="$cairo" --url=/ --url=/pk/mixed/1 --url=/pk/livewire/1 --url=/admin/login

serve() {   # MODE WORKERS
  php artisan octane:cairo --binary="$cairo" --port="$port" --mode="$1" --workers="$2" --concurrency=8 --max-requests=200 > "storage/logs/pk-$1.log" 2>&1 &
  server=$!
  for _ in $(seq 1 120); do curl -sf -o /dev/null "http://127.0.0.1:$port/pk" && break; sleep 0.5; done
  status=0
  php "$here/run.php" "http://127.0.0.1:$port" 32 || status=$?
  kill "$server"; wait "$server" 2> /dev/null || true
  grep -q "($1 mode)" "storage/logs/pk-$1.log" || { echo "the server did not run in $1 mode:"; cat "storage/logs/pk-$1.log"; status=1; }
  return "$status"
}
echo "== isolated mode, 8 threads"
serve isolated 8
echo "== fiber mode, 1 thread with 8 apps"
serve fibers 1
