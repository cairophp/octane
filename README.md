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
later; `--detect-leaks` and serving `public/` from Go need Cairo 0.5. Fiber
mode needs Cairo 0.12.0 or newer, and 0.21.0 or newer is the one to run: in
older versions, requests that wait at the same time could get each other's data
from a few of PHP's functions. The driver's tests run on Cairo 0.21.0.

[A Laravel app on Cairo, through Octane](https://cairophp.github.io/docs/docs.html#laravel)
is a guide that takes a new app through both modes step by step, and
[cairophp/laravel](https://github.com/cairophp/laravel) serves a Laravel app
on Cairo without Octane.

`octane:start --server=cairo` (or `OCTANE_SERVER=cairo`) takes Octane's usual
`--host`, `--port`, `--workers` and `--max-requests`; `octane:stop` and
`octane:status` work too. `php artisan octane:cairo` takes the same options plus:

| Option | Default | |
|---|---|---|
| `--mode` | `isolated` | `isolated` or `fibers` (also `octane.cairo.mode` in `config/octane.php`) |
| `--concurrency` | `8` | In fiber mode, the requests each PHP thread runs at once |
| `--detect-leaks` | off | Log what a request leaves for the requests after it: in isolated mode the static properties in which the app keeps something of a request (`App::detectLeaks()`), in fiber mode what the runtime's leak watch finds (also `octane.cairo.detect_leaks`). For development |
| `--max-queue-wait` | none | The seconds a request may wait for its turn before it gets a `503`, see [Overload](#overload) (also `octane.cairo.max_queue_wait`). Cairo 0.16 or newer |
| `--stop-when-client-leaves` | off | In fiber mode, a request ends at its next wait once its client is gone, see [Overload](#overload) (also `octane.cairo.stop_when_client_leaves`) |
| `--binary` | `cairo` on `PATH` | The Cairo binary |

`--max-requests` (500 unless you say otherwise, 0 for never) is how many
requests one booted app serves before its PHP thread is replaced by a fresh
one, as it is for a worker on Octane's other servers. In fiber mode a
thread's app serves `--concurrency` requests at once, so the thread is
replaced after `--max-requests` times `--concurrency` requests. A thread
that is replaced serves until the new one has booted your app, so no request
waits for the boot.

Files under `public/` are served by Cairo (Go) and every other path goes to
Laravel. PHP files and hidden files are never served.

## Isolated mode (the default)

Each PHP thread boots your app once and runs one request at a time, and each
request gets a fresh sandbox of the booted app, with Octane's listeners
flushing state between requests: the same model as Swoole and RoadRunner
under Octane. Requests wait in Cairo in one queue for the next free thread.

`Octane::concurrently()` runs its tasks at once, each in its own fiber of the
request, so their I/O waits overlap (on RoadRunner they run one after
another; on Swoole each goes to a task worker). Tasks see the request's app.
Inside a request you can also use `Cairo\async()` and `Cairo\await()`
directly.

Each of these tasks has a database connection of its own, with its own
transactions, from the connection pools of the runtime
([cairophp/laravel](https://github.com/cairophp/laravel#connection-pools)):
a request keeps its connection until it ends, a task until it ends, and
`pool` and `pool_max` of `config/cairo.php` set them up. This needs
cairophp/laravel 0.5.2 or later. With an older one the tasks share the app's
one connection, where a second query at once fails on MySQL and the
transactions of two tasks are one: use `Concurrency::run()` for database work
there. On SQLite the tasks always share the app's connection, so leave
transactions out of them.

## Fiber mode

Each PHP thread runs several requests at once (`--concurrency`), and while one
waits on I/O (the database, HTTP calls, `sleep()`), the others run.

Fiber mode is served by the runtime,
[cairophp/laravel](https://github.com/cairophp/laravel), which this package
installs. A thread boots **one** app, and each request runs in a new world on
it (`Cairo\World`): its own values for everything the app's objects and
static properties hold. A request starts with the app as boot left it, as
under PHP-FPM, and what it did to the app is gone when it ends. So there is
nothing to reset between two requests, no list of state that a package can be
missing from, and nothing to register.

What Octane gives an app is there as in isolated mode:

- `octane:start`, `octane:reload`, `octane:stop` and `octane:status`, with
  Octane's options: the runtime serves on `--host` and `--port`, with
  `--workers` threads, `--concurrency` requests at once in each and
  `--max-requests`.
- A request may take `max_execution_time` of `config/octane.php` (30
  seconds). Past them its client gets a `504` and that request is stopped;
  the requests beside it on the thread go on.
- Octane's `RequestReceived`, `RequestHandled` and `RequestTerminated` are
  fired around each request, so a package that follows requests by them
  (Laravel Telescope, for one) does, and the listeners your app added to
  `octane.listeners` are called. Octane's own listeners, which reset the app
  between two requests of a worker, are not: a new world has done that.
- `Octane::concurrently()` runs its tasks at once, each in its own fiber of
  the request. With cairophp/laravel 0.5.2 or later each has its own database
  transactions too. With an older one two tasks in a transaction at once can
  lose rows without an error: use `Concurrency::run()` for them there.

What the runtime has beyond Octane's options, it reads from `config/cairo.php`
when the app has one: the paths that each thread requests once before it
serves (`warm`), and the connection pools (`pool`, `pool_max`). A request
takes its database and Redis connections from its thread's pool, so
`--workers` times `--concurrency` connections are the most the server opens
to a database. The runtime's README has the details: the
[warm boot](https://github.com/cairophp/laravel#warm-boot), the
[connection pools](https://github.com/cairophp/laravel#connection-pools),
[deadlines](https://github.com/cairophp/laravel#deadlines) and
[what stays shared](https://github.com/cairophp/laravel#what-stays-shared)
between the requests of a thread.

Up to 0.3 of this package, fiber mode booted one app for each request in
flight, and checked first that an app could be booted twice on a thread
(`cairo:check`, `--require-fibers`). The app boots once for a thread now, as
in isolated mode, so the check and its options are gone, and no app is
served in isolated mode when fiber mode was asked for.

One habit still needs care. A new world starts with every static property as
boot left it, so code that does something to the PHP thread in a request and
remembers it in a static property does it again in the next request:

```php
if (!self::$loaded) {                 // each request's own
    self::$loaded = true;
    require __DIR__ . '/helpers.php'; // the thread's: "Cannot redeclare function"
}
```

Ask PHP what the thread has instead (`require_once`, `function_exists()`,
`defined()`), or name a path that runs this code in `warm`: it then runs
before the requests, and every world starts with it done. Code that does
this while the app boots is fine, because the app boots once.

### Choosing `--concurrency`

A thread runs up to `--concurrency` requests at once, so the server holds
`--workers` times `--concurrency` requests in flight and the rest wait in
Cairo for a free place. The default of 8 suits requests that mostly compute.
Raise it when your requests mostly wait (slow queries, calls to other
services): how many of them fit in the wait is what limits the server then.

A page with two Eloquent queries and two HTTP calls to another service, on 2
CPUs with 256 connections (Laravel 13, PHP 8.6, the released binary of Cairo
0.12.1; requests per second, the median of three runs of 10 s, and the most
memory the server had after a run):

| | Calls answer in 20 ms | Calls answer in 200 ms | Memory |
|---|---:|---:|---:|
| isolated, 40 workers | 527 | 95 | 267 MB |
| fibers, 4 workers x 8 | 544 | 75 | 153 MB |
| fibers, 4 x 16 | 582 | 151 | 168 MB |
| fibers, 4 x 32 | 588 | 300 | 193 MB |
| fibers, 4 x 64 | 564 | 534 | 233 MB |
| fibers, 8 x 8 | 602 | 149 | 182 MB |

With the 20 ms calls the CPUs are the limit, and more requests at once only
share them: the requests per second stay where they are, and at 64 the 99th
percentile is a third higher than at 8 (553 ms to 732 ms). With the 200 ms
calls the wait is the limit, and each doubling of `--concurrency` doubles
the requests per second. A thread has one booted app whatever
`--concurrency` is, and a request in flight costs about 0.4 MB here: 256 at
once on four threads take less memory than 40 isolated workers.

A function's `static` variable, a global variable and what PHP has once for
a thread (the time zone, an `ini_set()`) are shared by the requests of a
thread. Output that a request `echo`es (rather than returning a response)
goes to the server's output in this mode, not to its client.

## Overload

When more requests come than the threads can run, they wait: for a free
thread in isolated mode, for one of a thread's `--concurrency` places in
fiber mode. A waiting request costs no PHP memory, and one whose client left
while it waited is never run.

- From Cairo 0.16 on, once the request that has waited longest has waited
  0.1 s, the newest goes first. Under overload the oldest request is the one
  closest to its client's own timeout: served in order, every answer comes
  too late, and the server works for nobody.
- `--max-queue-wait=2` gives a request that has waited 2 seconds a `503` with
  `Retry-After`, right then, and does not run it. Off unless you ask for it.
- A request that already runs when its client leaves ends at its next wait
  (a query, an HTTP call, a `sleep()`) with `Cairo\Context\Canceled`: always
  in isolated mode, and in fiber mode with `--stop-when-client-leaves`. Its
  open transaction is rolled back, `terminate()` runs, and nothing is logged
  for it. Without the option, fiber mode runs such a request to its end, as
  the runtime's [deadlines](https://github.com/cairophp/laravel#deadlines)
  have it. Code that never waits runs to its end either way.

## Routes in Go or Rust: routes/cairo.php

The app's `routes/cairo.php` declares routes on Cairo's own HTTP server, beside
Laravel's, in both modes (cairophp/laravel 0.5 or newer): each thread runs it
with the server as `$http`. A route there can be answered by a handler in Go
or Rust that is compiled into the cairo binary (Cairo 0.18 or newer), with no
PHP, and the class names the language:

```php
$http->get('/api/v1/chirps', new Cairo\Http\GoRoute('chirps.feed'));
$http->get('/api/v1/chirps/{chirp}', new Cairo\Http\RustRoute('chirps.show'));
```

Such a request never reaches Laravel or Octane: no middleware, session or
authentication of the app runs for it, and a Laravel route with the same
method and path is never reached (the server logs that as it starts). See
the runtime's [routes/cairo.php](https://github.com/cairophp/laravel#routes-beside-laravels-routescairophp).

## With a cairo.yml

From Cairo 0.18 an app can keep its server settings in `cairo.yml` in its
root (the [cairo CLI](https://github.com/cairophp/cli) writes one with
`cairo init --laravel`), and `octane:cairo` serves from that directory, so
Cairo reads it. In both modes the app is then served on the HTTP server the
file declares: its `listen` is where the server is, and `--host` and
`--port` are not used. What the file sets wins over Octane's options:
`threads` over `--workers`, `limits.max_requests` over `--max-requests`,
`app.mode`, `limits.max_queue_wait`, `diagnostics.detect_leaks` and the
server's `public_dir`. The file's `app.mode` chooses the mode as `--mode`
does: with `fibers` the app is served on the runtime's fiber path, a new
world on the thread's app for each request, and with `isolated` or `classic`
by an Octane worker, one request at a time. In fiber mode the rest is the
runtime's (cairophp/laravel), which reads the file the same way.

## Database transactions

Under PHP-FPM a request that leaves a transaction open loses it when its
connection closes. Here a connection outlives its request. In isolated mode
the booted app keeps its connections, and Laravel counts the transactions
open on each: when a request ends, the driver rolls back, through Laravel,
every transaction that is still open on the app's connections. In fiber mode
a transaction that a request left open is rolled back when its connection
goes back to the pool, and the count that Laravel kept of it ends with the
request's world. Either way the next request finds no transaction, and
Laravel counts none.

## Streamed responses

`response()->stream()`, also with a generator for its callback,
`response()->eventStream()` and `response()->download()` reach the client
while they are made, in both modes. This needs Cairo 0.6 or later; an older one sends them whole at the
end. A stream holds its worker
until it ends in isolated mode, and one of the thread's `--concurrency`
places in fiber mode, where it stops at its next wait once its client has
left.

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

## Coding agents

From Cairo 0.15.2, `cairo skills publish --laravel`, run in the app's
directory, writes skills for coding agents (Claude Code, Codex, Copilot,
Cursor, Gemini CLI and others) into `.agents/skills` and `.claude/skills`:
Cairo's own, with its documentation, and one for Laravel on Cairo (this driver and `cairophp/laravel`), so an agent knows
how to write code that runs well on it. The skills name the binary's
release: run the command again after each upgrade of Cairo
([`cairo skills publish`](https://cairophp.github.io/docs/docs.html#command-line--cairo-skills-publish)).

## Tests

`tests/ServerTest.php` starts the server on a real Laravel app, in both modes:

```sh
tests/fixture/setup.sh /tmp/octane-app
CAIRO_OCTANE_TEST_APP=/tmp/octane-app CAIRO_BINARY=/path/to/cairo vendor/bin/phpunit
```

CI runs them with the binary of a Cairo release, on each PHP that Cairo is
released for. The suite of 47 of the most used Laravel packages, which asks
each package's route for 32 users at once, is the runtime's:
[its README](https://github.com/cairophp/laravel/tree/main/tests/packages)
has what passed.

## License

Apache-2.0
