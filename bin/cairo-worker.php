<?php

// The server.php that `php artisan octane:cairo` gives to `cairo serve`.
// Isolated mode: each PHP thread boots one Octane worker and runs one request
// at a time, which gets a fresh sandbox of the booted app, as on FrankenPHP.
// Fiber mode: each thread runs several requests at once, each on its own
// booted app from the thread's WorkerPool, in that app's world.

declare(strict_types=1);

use Cairo\App;
use Cairo\Http\Request;
use Cairo\Http\Response;
use Cairo\Octane\AppStatics;
use Cairo\Octane\CairoClient;
use Cairo\Octane\CairoTaskDispatcher;
use Cairo\Octane\OpenTransactions;
use Cairo\Octane\WorkerPool;
use Laravel\Octane\ApplicationFactory;
use Laravel\Octane\Contracts\DispatchesTasks;
use Laravel\Octane\Worker;

$basePath = getenv('APP_BASE_PATH') ?: dirname(__DIR__, 4);
require_once (getenv('COMPOSER_VENDOR_DIR') ?: $basePath . '/vendor') . '/autoload.php';

$_ENV['APP_RUNNING_IN_CONSOLE'] = false;
$fibers = getenv('CAIRO_OCTANE_MODE') === 'fibers';
$client = new CairoClient();

$app = new App();
$app->threads((int) getenv('CAIRO_OCTANE_WORKERS') ?: 'auto');
$app->concurrency($fibers ? 'fibers' : 'isolated');
// Octane counts --max-requests for each worker, which is one booted app, and
// a thread in fiber mode has one for each request it runs at once.
$concurrency = $fibers ? (int) (getenv('CAIRO_OCTANE_CONCURRENCY') ?: 8) : 1;
$maxRequests = getenv('CAIRO_OCTANE_MAX_REQUESTS');
$app->maxRequests(($maxRequests === false || $maxRequests === '' ? 500 : (int) $maxRequests) * $concurrency);
// The detector is for isolated mode: it finds what an app keeps of a request
// in a static. In fiber mode every static is its app's own already. Octane's
// sandbox sets the app statics for each request, so they are not reported.
if (getenv('CAIRO_OCTANE_DETECT_LEAKS') && !$fibers) {
    if (!method_exists($app, 'detectLeaks')) {
        throw new RuntimeException('--detect-leaks needs Cairo 0.5 or later (App::detectLeaks())');
    }
    $app->detectLeaks(ignore: AppStatics::names());
}

$http = $app->http((getenv('CAIRO_OCTANE_HOST') ?: '127.0.0.1') . ':' . (getenv('CAIRO_OCTANE_PORT') ?: '8000'));
if (($public = getenv('CAIRO_OCTANE_PUBLIC_PATH')) && method_exists($http, 'publicDir')) {
    $http->publicDir($public);
}

$serve = static function (Worker $worker, Request $req) use ($client): Response {
    try {
        return $client->handle($worker, $req);
    } catch (Throwable $e) {
        report($e);
        return CairoClient::serverError('Internal Server Error');
    } finally {
        $worker->operationReleased();
        // Before another request gets this app, as its connections would
        // close with the request under PHP-FPM.
        OpenTransactions::rollBack($worker);
    }
};

if ($fibers) {
    if (!class_exists(\Cairo\World::class)) {
        throw new RuntimeException('fiber mode needs Cairo 0.12 or later (Cairo\\World)');
    }
    $app->maxInFlight($concurrency);
    $pool = new WorkerPool($basePath, $client);
    $http->fallback(static fn (Request $req): Response => $pool->with(
        static fn (Worker $worker): Response => $serve($worker, $req)
    ));
    return $app;
}

$worker = new Worker(new ApplicationFactory($basePath), $client);
$worker->boot([DispatchesTasks::class => new CairoTaskDispatcher()]);
$http->fallback(static fn (Request $req): Response => $serve($worker, $req));

return $app;
