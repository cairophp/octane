#!/usr/bin/env bash
# setup.sh DIR: a fresh Laravel app in DIR with this package and the test
# routes, for tests/ServerTest.php (CAIRO_OCTANE_TEST_APP=DIR). On the newest
# Laravel, Octane and runtime (cairophp/laravel), or on the versions that
# LARAVEL, OCTANE and RUNTIME name.
set -euo pipefail
dir=$1
pkg=$(cd "$(dirname "$0")/../.." && pwd)
composer create-project "laravel/laravel${LARAVEL:+:$LARAVEL}" "$dir" --no-interaction --quiet
cd "$dir"
composer config repositories.cairo-octane "{\"type\":\"path\",\"url\":\"$pkg\",\"options\":{\"symlink\":true}}"
composer require "laravel/octane${OCTANE:+:$OCTANE}" ${RUNTIME:+"cairophp/laravel:$RUNTIME"} cairophp/laravel-octane:@dev --with-all-dependencies --no-interaction --quiet
# Sessions in files, not in SQLite as a fresh app has them: saving one there
# syncs the disk four times before a response's first byte, and the tests
# that bound a time would measure the machine's disk (a CI runner's syncs
# take 100 ms and more now and then).
sed -i 's/^SESSION_DRIVER=.*/SESSION_DRIVER=file/' .env
grep -qx 'SESSION_DRIVER=file' .env
# No session cleanup by lottery: the file driver's walks the whole folder of
# sessions inside whichever timed request draws it.
sed -i "s/'lottery' => \[2, 100\]/'lottery' => [0, 100]/" config/session.php
grep -q "'lottery' => \[0, 100\]" config/session.php
printf 'User-agent: *\n' > public/robots.txt
printf "\nrequire '%s/tests/fixture/routes.php';\n" "$pkg" >> routes/web.php
printf "require '%s/tests/fixture/task-routes.php';\n" "$pkg" >> routes/web.php
