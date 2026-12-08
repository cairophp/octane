<?php

// The server.php that `php artisan octane:cairo` gives to `cairo serve`.
// Isolated mode: each PHP thread boots one Octane worker and runs one request
// at a time, which gets a fresh sandbox of the booted app, as on FrankenPHP.
// Fiber mode is the runtime's (cairophp/laravel): each thread boots one app
// and runs several requests at once, each in a new world on that app.

declare(strict_types=1);

use Cairo\App;
use Cairo\Http\Request;
use Cairo\Http\Response;
use Cairo\Laravel\Runtime;
use Cairo\Octane\AppStatics;
use Cairo\Octane\CairoClient;
use Cairo\Octane\CairoTaskDispatcher;
use Cairo\Octane\OpenTransactions;
use Laravel\Octane\ApplicationFactory;
use Laravel\Octane\Contracts\DispatchesTasks;
use Laravel\Octane\Worker;

$basePath = getenv('APP_BASE_PATH') ?: dirname(__DIR__, 4);
require_once (getenv('COMPOSER_VENDOR_DIR') ?: $basePath . '/vendor') . '/autoload.php';

$app = new App();

if (getenv('CAIRO_OCTANE_MODE') === 'fibers') {
    // Octane's options are the runtime's settings, and win over the app's
    // config/cairo.php: octane:cairo sets them, or a container that starts
    // this file itself.
    putenv('CAIRO_LARAVEL_THREADS=' . ((int) getenv('CAIRO_OCTANE_WORKERS') ?: 'auto'));
    foreach (['HOST' => 'HOST', 'PORT' => 'PORT', 'CONCURRENCY' => 'IN_FLIGHT', 'MAX_REQUESTS' => 'MAX_REQUESTS', 'DETECT_LEAKS' => 'LEAKS'] as $octane => $runtime) {
        $value = getenv("CAIRO_OCTANE_{$octane}");
        if ($value !== false && $value !== '') {
            putenv("CAIRO_LARAVEL_{$runtime}={$value}");
        }
    }
    $runtime = Runtime::boot($basePath);
    // Octane::concurrently() asks the app for it: every world starts with it.
    $runtime->laravel()->instance(DispatchesTasks::class, new CairoTaskDispatcher());
    $runtime->serve($app, $app->http($runtime->address()));
    return $app;
}

$_ENV['APP_RUNNING_IN_CONSOLE'] = false;
// Laravel and packages ask $_SERVER whether Octane serves them. Cairo makes $_SERVER anew for
// each request, of the request and of what the thread put there itself: the environment, where
// octane:cairo sets the flag, is getenv()'s alone.
$_SERVER['LARAVEL_OCTANE'] = $_ENV['LARAVEL_OCTANE'] = 1;
$app->threads((int) getenv('CAIRO_OCTANE_WORKERS') ?: 'auto');
$app->concurrency('isolated');
$maxRequests = getenv('CAIRO_OCTANE_MAX_REQUESTS');
$app->maxRequests($maxRequests === false || $maxRequests === '' ? 500 : (int) $maxRequests);
// Finds what an app keeps of a request in a static. Octane's sandbox sets
// the app statics for each request, so they are not reported.
if (getenv('CAIRO_OCTANE_DETECT_LEAKS')) {
    if (!method_exists($app, 'detectLeaks')) {
        throw new RuntimeException('--detect-leaks needs Cairo 0.5 or later (App::detectLeaks())');
    }
    $app->detectLeaks(ignore: AppStatics::names());
}

$http = $app->http((getenv('CAIRO_OCTANE_HOST') ?: '127.0.0.1') . ':' . (getenv('CAIRO_OCTANE_PORT') ?: '8000'));
if (($public = getenv('CAIRO_OCTANE_PUBLIC_PATH')) && method_exists($http, 'publicDir')) {
    $http->publicDir($public);
}

$client = new CairoClient();
$worker = new Worker(new ApplicationFactory($basePath), $client);
$worker->boot([DispatchesTasks::class => new CairoTaskDispatcher()]);
$http->fallback(static function (Request $req) use ($client, $worker): Response {
    try {
        return $client->handle($worker, $req);
    } catch (Throwable $e) {
        report($e);
        return CairoClient::serverError('Internal Server Error');
    } finally {
        $worker->operationReleased();
        // Before the next request gets this app, as its connections would
        // close with the request under PHP-FPM.
        OpenTransactions::rollBack($worker);
    }
});

return $app;
