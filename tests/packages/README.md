# The package suite

Fiber mode boots several Laravel apps on one PHP thread, each in its own
world (`Cairo\World`). This suite is the proof that the packages people
install run that way: one app with the 46 packages of `packages.txt`, a
route for each package that can be asked something
(`app/routes.php`), and a runner that asks each route for 32 users at once
and requires every answer to be the asked user's.

```sh
DB_DATABASE=pk DB_USERNAME=... DB_PASSWORD=... tests/packages/setup.sh /tmp/pk-app
tests/packages/run.sh /tmp/pk-app /path/to/cairo
```

`setup.sh` makes the app (it needs a MySQL or MariaDB database it may
fill). `run.sh` runs `php artisan cairo:check` on it, then the runner
against isolated mode with 8 threads, which says that the app and its routes
are right, and then against fiber mode with ONE thread and 8 apps.

## Results

Laravel 13.45, Octane 2.26, PHP 8.6.0, Cairo with worlds (0.12), 2026-12-03.

| | Requests right |
|---|---|
| `cairo:check` | passes (two apps booted, all routes loaded, 4 URLs answered) |
| Isolated mode, 8 threads | 1,664 of 1,664 |
| Fiber mode, 1 thread with 8 apps | 1,664 of 1,664, three runs in a row |
| Fiber mode before worlds (the driver with its list of Laravel's statics, Cairo without `Cairo\World`) | 1,547 of 1,600 on the package routes: Sanctum, Permission, Livewire, Pennant, Scout, Activitylog and JWT each answered some users with an error, and Telescope wrote entries twice |

Every package is booted in every app. How far the suite goes with each:

| Used by a route, for 32 users at once | Its pages answered | Booted with the app |
|---|---|---|
| laravel/sanctum, spatie/laravel-permission, livewire/livewire, inertiajs/inertia-laravel, laravel/socialite, barryvdh/laravel-debugbar, laravel/pennant, laravel/passport, laravel/cashier, laravel/scout, spatie/laravel-activitylog, spatie/laravel-query-builder, spatie/laravel-data, spatie/laravel-translatable, maatwebsite/excel, intervention/image-laravel, barryvdh/laravel-dompdf, php-open-source-saver/jwt-auth, sentry/sentry-laravel, yajra/laravel-datatables-oracle, nwidart/laravel-modules, league/flysystem-aws-s3-v3, predis/predis, mcamara/laravel-localization | laravel/telescope, laravel/horizon, laravel/pulse, laravel/fortify, laravel/folio, filament/filament, opcodesio/log-viewer | laravel/reverb, spatie/laravel-medialibrary, spatie/laravel-backup, spatie/laravel-settings, spatie/laravel-multitenancy, stancl/tenancy, darkaonline/l5-swagger, owen-it/laravel-auditing, laravel/ui, livewire/volt, itsgoingd/clockwork, laravel/jetstream, santigarcor/laratrust, lab404/laravel-impersonate, spatie/laravel-responsecache |

Telescope and Debugbar record every request of the suite, in every app.

Left out: `tymon/jwt-auth` cannot be installed beside
`php-open-source-saver/jwt-auth`, its maintained fork (both bind the same
services).

What the suite does not say: a package that is only booted here may do
something on a request that the suite never sends. That is what
`php artisan cairo:check --url=...` is for in an app that uses it, and what
`octane:cairo` checks before it starts fiber mode.
