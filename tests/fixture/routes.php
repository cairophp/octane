<?php

// Routes the driver's tests call; tests/fixture/setup.sh makes the test
// app's routes/web.php require this file.

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laravel\Octane\Facades\Octane;

Route::get('/octane-test/hello', fn () => 'hello');

// With CAIRO_OCTANE_TEST_UNSAFE the app declares functions once, behind a static.
if (getenv('CAIRO_OCTANE_TEST_UNSAFE')) {
    require_once __DIR__ . '/Unsafe.php';
    OctaneTestUnsafe::load();
}

// A user set in one request must not be seen by the next one.
Route::get('/octane-test/login/{id}', function (int $id) {
    auth()->setUser(new GenericUser(['id' => $id]));
    return ['user' => auth()->id()];
});
Route::get('/octane-test/whoami', fn () => ['user' => auth()->id()]);

// Three 200 ms waits through Octane::concurrently().
Route::get('/octane-test/concurrently', function () {
    $t = microtime(true);
    $r = Octane::concurrently([
        'a' => function () { usleep(200_000); return 1; },
        'b' => function () { usleep(200_000); return 2; },
        'c' => function () { usleep(200_000); return 3; },
    ]);
    return ['results' => $r, 'ms' => (int) ((microtime(true) - $t) * 1000)];
});
Route::get('/octane-test/timeout', fn () => Octane::concurrently([function () { usleep(500_000); }], 100));

// Requests running at once on one thread each keep their own state; each
// says when its wait began and ended (hrtime, ns).
Route::get('/octane-test/mixed/{id}', function (int $id) {
    auth()->setUser(new GenericUser(['id' => $id]));
    $from = hrtime(true);
    usleep(100_000);
    $to = hrtime(true);
    return [
        'auth' => auth()->id(),
        'route' => (int) Route::current()->parameter('id'),
        'url' => url()->current(),
        'db' => (int) DB::selectOne('select ? as id', [$id])->id,
        'waited' => [$from, $to],
    ];
});

// A request that begins a transaction and fails before its commit, and the
// app's connection as the next request finds it.
Route::get('/octane-test/transaction/forgets', function () {
    DB::beginTransaction();
    throw new RuntimeException('failed before the commit');
});
Route::get('/octane-test/transaction/state', function () {
    $found = ['level' => DB::transactionLevel(), 'pdo' => DB::connection()->getPdo()->inTransaction()];
    DB::transaction(static fn () => DB::selectOne('select 1'));
    return $found;
});

// The thread that answers: a function's static is the thread's, whichever
// request runs, and a new thread starts without it.
if (!function_exists('octane_test_thread')) {
    function octane_test_thread(): int
    {
        static $id;
        return $id ??= hrtime(true);
    }
}
Route::get('/octane-test/thread/{ms}', function (int $ms) {
    usleep($ms * 1000);
    return ['thread' => octane_test_thread()];
});

// Responses that are sent while they are made: the client has the first
// part while the callback still works on the second.
Route::get('/octane-test/stream', fn () => response()->stream(function () {
    echo "part 1\n";
    flush();
    usleep(300_000);
    echo 'part 2 for ' . (auth()->id() ?? 'nobody') . "\n";
}, 200, ['Content-Type' => 'text/plain']));
// Whether Laravel and packages see that Octane serves them.
Route::get('/octane-test/flag', fn () => ['octane' => isset($_SERVER['LARAVEL_OCTANE'])]);
// A stream whose callback is a generator: under Octane, Laravel leaves it to the server to run.
Route::get('/octane-test/stream/generator', fn () => response()->stream(function () {
    yield "part 1\n";
    usleep(300_000);
    yield 'part 2 for ' . (auth()->id() ?? 'nobody') . "\n";
}, 200, ['Content-Type' => 'text/plain']));
Route::get('/octane-test/events', fn () => response()->eventStream(function () {
    yield 'one';
    usleep(300_000);
    yield 'two';
}));
Route::get('/octane-test/download', fn () => response()->download(base_path('composer.json')));

// What app/ReloadProbe.php says, a file the reload tests write and change:
// a worker keeps the class it loaded until it is replaced.
Route::get('/octane-test/probe', fn () => class_exists(\App\ReloadProbe::class) ? \App\ReloadProbe::VALUE : 'none');

// tests/OverloadTest.php: how far a request came, in a file the test reads.
if (!function_exists('octane_test_note')) {
    function octane_test_note(string $what): void
    {
        file_put_contents(storage_path('octane-test-notes'), $what . "\n", FILE_APPEND);
    }
}
Route::get('/octane-test/notes', fn () => ['notes' => @file(storage_path('octane-test-notes'), FILE_IGNORE_NEW_LINES) ?: []]);
Route::get('/octane-test/forget-notes', fn () => ['gone' => @unlink(storage_path('octane-test-notes'))]);
// Waits (the next wait of a request whose client left), then goes on.
Route::get('/octane-test/waits/{ms}', function (int $ms) {
    octane_test_note('waits: start');
    try {
        usleep($ms * 1000);
        octane_test_note('waits: after the wait');
    } catch (Throwable $e) {
        octane_test_note('waits: caught ' . $e::class);
        throw $e;
    }
    return ['done' => true];
});
// Never waits: it holds its thread, or its place among the requests in flight.
Route::get('/octane-test/spins/{ms}', function (int $ms) {
    octane_test_note('spins: start');
    for ($end = hrtime(true) + $ms * 1_000_000; hrtime(true) < $end;) {
    }
    octane_test_note('spins: end');
    return ['done' => true];
});

// A route that the test's routes/cairo.php has too: Cairo answers it there,
// and Laravel's is never reached.
Route::get('/octane-test/beside/{id}', fn () => 'laravel');
