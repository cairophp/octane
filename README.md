# cairophp/laravel-octane

Run [Laravel Octane](https://laravel.com/docs/octane) on the
[Cairo](https://github.com/cairophp/cairo) application server:

```sh
composer require laravel/octane cairophp/laravel-octane
php artisan octane:start --server=cairo
```

Put the `cairo` binary on your `PATH` or in the project root, or pass
`--binary=/path/to/cairo` to `octane:cairo`. Octane's commands need the `pcntl`
extension, as with every Octane server. Isolated mode runs on Cairo 0.4 or
later; `--detect-leaks` and serving `public/` from Go need Cairo 0.5, and
fiber mode needs Cairo 0.12 (`Cairo\World`).

`octane:start --server=cairo` (or `OCTANE_SERVER=cairo`) takes Octane's usual
`--host`, `--port`, `--workers` and `--max-requests`; `octane:stop` and
`octane:status` work too. `php artisan octane:cairo` takes the same options plus:

| Option | Default | |
|---|---|---|
| `--mode` | `isolated` | `isolated` or `fibers` (also `octane.cairo.mode` in `config/octane.php`) |
| `--concurrency` | `8` | In fiber mode, the requests each PHP thread runs at once |
| `--require-fibers` | off | With `--mode=fibers`, do not start when the app fails the check of fiber mode, instead of serving it in isolated mode (also `octane.cairo.require_fibers`) |
| `--detect-leaks` | off | In isolated mode, log static properties in which the app keeps something of a request (`App::detectLeaks()`; also `octane.cairo.detect_leaks`). For development |
| `--binary` | `cairo` on `PATH` | The Cairo binary |

`--max-requests` (500 unless you say otherwise, 0 for never) is how many
requests one booted app serves before its PHP thread is replaced by a fresh
one, as it is for a worker on Octane's other servers. In fiber mode a thread
holds `--concurrency` apps, so it is replaced after `--max-requests` times
`--concurrency` requests (under a light load its first apps serve most of
them). A thread that is replaced serves until the new one has booted your
app, so no request waits for the boot.

Files under `public/` are served by Cairo (Go) and every other path goes to
Laravel, as with FrankenPHP's Caddy. PHP files and hidden files are never
served.

## Isolated mode (the default)

Each PHP thread boots your app once and runs one request at a time, and each
request gets a fresh sandbox of the booted app, with Octane's listeners
flushing state between requests: the same model as FrankenPHP, Swoole and
RoadRunner under Octane. Requests wait in Cairo in one queue for the next
free thread.

`Octane::concurrently()` runs its tasks at once, each in its own fiber of the
request, so their I/O waits overlap (on FrankenPHP and RoadRunner they run
one after another; on Swoole each goes to a task worker). Tasks see the
request's app. Inside a request you can also use `Cairo\async()` and
`Cairo\await()` directly.

## Fiber mode

Each PHP thread runs several requests at once (`--concurrency`), and while one
waits on I/O (the database, HTTP calls, `sleep()`), the others run. Octane's
per-request sandbox is a shallow clone, so requests cannot share one booted
app: each request in flight on a thread takes its own booted app from that
thread's pool (booted on first need, up to `--concurrency`), with its own
database connections.

Laravel and its packages keep an app's state in static properties: the
container instance, the facades, Eloquent's booted models, what service
providers set while the app boots. Each app runs in a world of its own
(`Cairo\World`): inside it every static property of Laravel, of your app
and of every package holds that app's value. There is no list of them and
nothing to register, and an app finds what its last request left, as a
worker process does under Octane's other servers.

### The check before fiber mode starts

A world has its own static properties, but what code does to the PHP thread
is done once for every app on it: a file that was included, a function or a
constant that was declared. Code that does such a thing once and remembers
it in a static property does it again in the second app, whose world starts
with that property as declared:

```php
if (!self::$loaded) {                 // each app's own
    self::$loaded = true;
    require __DIR__ . '/helpers.php'; // the thread's: "Cannot redeclare function"
}
```

So fiber mode is tried before it serves. `octane:cairo --mode=fibers` first
boots two apps on one thread in a process of its own and has each load what
its routes name (about 0.2 s on a new Laravel app, 0.4 s on one with 46 packages). An app that cannot do
that is served in isolated mode, with as many threads as it would have had
requests at once (`--workers` times `--concurrency`, 256 at most), and the
start says why:

```
WARN  Fiber mode is not safe for this app: Cannot redeclare function helper() (vendor/acme/pkg/src/helpers.php:3), when booting two apps on one thread.
WARN  Serving it in isolated mode. Run `php artisan cairo:check` for the details.
```

With `--require-fibers` (or `'require_fibers' => true` under `cairo` in
`config/octane.php`) such an app is not served at all: the command prints the
same file and line as an error and exits 1, so a deploy stops there and no
app runs in isolated mode without its owner having chosen so:

```
ERROR  Fiber mode is not safe for this app: Cannot redeclare function helper() (vendor/acme/pkg/src/helpers.php:3), when booting two apps on one thread.
ERROR  Not started, because fiber mode is required (--require-fibers). Run `php artisan cairo:check` for the details.
```

`php artisan cairo:check` is the same check by hand, for CI or before a
deploy. Give it paths to request on both apps and it covers what only runs
in a request:

```sh
php artisan cairo:check --url=/ --url=/api/health
```

It exits 0 when the app can run in fiber mode, and names the file and line
of each problem otherwise. The fix is to ask PHP what the thread has, not a
static property: `require_once`, `function_exists()`, `defined()`. Cairo
itself makes three such repeats harmless: a stream wrapper, a stream filter
and a class alias that an app registers again for the same class. The check
runs when the server starts, not at `octane:reload`.

`tests/packages` runs 46 of the most used Laravel packages this way, 8 apps
on one thread: its README has what passed.

### Choosing `--concurrency`

A thread runs up to `--concurrency` requests at once, so the server holds
`--workers` times `--concurrency` requests in flight and the rest wait in
Cairo for a free app. The default of 8 suits requests that mostly compute.
Raise it when your requests mostly wait (slow queries, calls to other
services): how many of them fit in the wait is what limits the server then.

A page with two Eloquent queries and two HTTP calls to another service, on 2
CPUs with 256 connections (Laravel 13, PHP 8.5; requests per second, and
the memory of the server once every app has booted):

| | Calls answer in 20 ms | Calls answer in 200 ms | Memory |
|---|---:|---:|---:|
| isolated, 40 workers | 534 | 95 | 207 MB |
| fibers, 4 workers x 8 | 540 | 76 | 136 MB |
| fibers, 4 x 16 | 565 | 150 | 165 MB |
| fibers, 4 x 32 | 505 | 296 | 264 MB |
| fibers, 4 x 64 | 442 | 527 | 364 MB |
| fibers, 8 x 8 | 548 | 153 | 177 MB |

With the 20 ms calls the CPUs are the limit, and more requests at once only
share them: at 64 the page is 18% slower than at 8 and its 99th percentile
doubles (528 ms to 1030 ms). With the 200 ms calls the wait is the limit, and
each doubling of `--concurrency` doubles the requests per second. Each app
costs 1 to 1.5 MB here and holds its own database connections, so
`--workers` times `--concurrency` must stay under your database's connection
limit. An app is booted when a request first needs it, so a thread that is
never that busy never pays for the apps it does not use.

Fiber mode needs Cairo 0.12 or later. Memory grows with `--concurrency`: one
booted app per request in flight per thread. An app that is not safe under
Octane (it keeps something of a request in a static property or a
singleton) is not safe here either: `--detect-leaks` in isolated mode finds
such statics. A function's `static` variable and a global variable are
shared by the apps of a thread. Output that a request `echo`es (rather than
returning a response) is not supported in this mode.

## Database transactions

Under PHP-FPM a request that leaves a transaction open loses it when its
connection closes. Here the booted app keeps its connections, and Laravel
counts the transactions open on each. So when a request ends, the driver
rolls back, through Laravel, every transaction that is still open on the
app's connections: the next request finds none, and Laravel counts none.

## Streamed responses

`response()->stream()`, `response()->eventStream()` and
`response()->download()` reach the client while they are made, in both
modes. This needs Cairo 0.6 or later; an older one sends them whole at the
end. A stream holds its worker
until it ends in isolated mode, and one of the thread's `--concurrency`
places in fiber mode.

## Reloading the code

A worker keeps the code it has loaded, so new code needs new workers:

```sh
php artisan octane:reload --server=cairo        # after a deploy
php artisan octane:start --server=cairo --watch # in development
```

`octane:reload` has Cairo replace each PHP thread with one that has booted
the app anew. No request is refused or fails: a thread serves until its
replacement is ready, and finishes the requests it holds with the code they
began with. The first new thread is tried alone, so code that does not boot
(a syntax error, an exception in a service provider) replaces nothing: the
server runs on with the code it has, and the error is in its output.

`--watch` does that whenever a file of the app changes. Cairo does the
watching itself, so it needs no Node and no chokidar: it looks at the files'
times every 250 ms, which also works in a directory shared with a container
(Octane's `--poll` is not needed). What is watched comes from the `watch`
list of `config/octane.php`; of an entry with a pattern, such as
`config/**/*.php`, Cairo takes the directory, and watches the `*.php`,
`*.twig`, `*.yaml`, `*.yml`, `.env*` and `composer.lock` files under it.

A changed `.env` needs a new process, because the values that Laravel has
put in the process's environment stay there: `--watch` restarts the server
in place for it, and after a deploy that changes `.env`, stop and start the
server instead of `octane:reload`.

This needs Cairo 0.6 or later, which has `cairo serve --watch` and the
reload signal. An older one stops at `octane:reload` (the signal
ends it) and does not start with `--watch`.

## Not supported yet

- HTTPS in the server itself (put Cairo behind a proxy that ends TLS, or use
  Cairo's own `server.php` with TLS).

## Tests

`tests/ServerTest.php` starts the server on a real Laravel app, in both modes:

```sh
tests/fixture/setup.sh /tmp/octane-app
CAIRO_OCTANE_TEST_APP=/tmp/octane-app CAIRO_BINARY=/path/to/cairo vendor/bin/phpunit
```

## License

Apache-2.0
