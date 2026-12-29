<?php

// The server.php that `php artisan octane:cairo` gives to `cairo serve`.
// Isolated mode: each PHP thread boots one Octane worker and runs one request
// at a time, which gets a fresh sandbox of the booted app.
// Fiber mode is the runtime's (cairophp/laravel): each thread boots one app
// and runs several requests at once, each in a new world on that app.

declare(strict_types=1);

use Cairo\App;
use Cairo\Context;
use Cairo\Context\Canceled;
use Cairo\Http\Request;
use Cairo\Http\Response;
use Cairo\Laravel\CairoRoutes;
use Cairo\Laravel\Runtime;
use Cairo\Laravel\Settings;
use Cairo\Octane\AppStatics;
use Cairo\Octane\CairoClient;
use Cairo\Octane\CairoTaskDispatcher;
use Cairo\Octane\OpenTransactions;
use Cairo\Octane\TaskConnections;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Laravel\Octane\ApplicationFactory;
use Laravel\Octane\Contracts\DispatchesTasks;
use Laravel\Octane\Worker;

$basePath = getenv('APP_BASE_PATH') ?: dirname(__DIR__, 4);
require_once (getenv('COMPOSER_VENDOR_DIR') ?: $basePath . '/vendor') . '/autoload.php';

// The App starts from the app's cairo.yml, when Cairo reads one (0.18): what
// the file sets is the file's, and Octane's options set the rest.
$app = new App();
$inFile = static fn (object $what, string $setter): bool => method_exists($what, 'configured') && $what->configured($setter);

// The app's routes/cairo.php is the runtime's to load, in both modes. A
// runtime that does not know the file would serve without its routes, and
// say nothing.
if (is_file($basePath . '/routes/cairo.php') && !class_exists(CairoRoutes::class)) {
    throw new RuntimeException('routes/cairo.php needs cairophp/laravel 0.5.0 or newer');
}

// The mode is the file's when cairo.yml sets app.mode, as everything else it
// sets is, and Octane's --mode otherwise: a thread that runs several requests
// at once is the runtime's, whose worlds keep them apart, never one Octane
// worker's, which holds one request at a time.
$fibers = $inFile($app, 'concurrency') ? !$app->isolated() : getenv('CAIRO_OCTANE_MODE') === 'fibers';

if ($fibers) {
    // Octane's options are the runtime's settings, and win over the app's
    // config/cairo.php: octane:cairo sets them, or a container that starts
    // this file itself.
    putenv('CAIRO_LARAVEL_THREADS=' . ((int) getenv('CAIRO_OCTANE_WORKERS') ?: 'auto'));
    $settings = ['HOST' => 'HOST', 'PORT' => 'PORT', 'CONCURRENCY' => 'IN_FLIGHT', 'MAX_REQUESTS' => 'MAX_REQUESTS', 'DETECT_LEAKS' => 'LEAKS',
        'MAX_QUEUE_WAIT' => 'MAX_QUEUE_WAIT', 'STOP_WHEN_CLIENT_LEAVES' => 'STOP_WHEN_CLIENT_LEAVES'];
    foreach ($settings as $octane => $runtime) {
        $value = getenv("CAIRO_OCTANE_{$octane}");
        if ($value === false || $value === '') {
            continue;
        }
        // A runtime that does not know a setting would serve without it, and say nothing.
        if (!in_array("CAIRO_LARAVEL_{$runtime}", Settings::OPTIONS, true)) {
            throw new RuntimeException('--' . strtolower(strtr($octane, '_', '-')) . ' needs cairophp/laravel 0.3.0 or newer');
        }
        putenv("CAIRO_LARAVEL_{$runtime}={$value}");
    }
    $runtime = Runtime::boot($basePath);
    // Octane::concurrently() asks the app for it: every world starts with it.
    $runtime->laravel()->instance(DispatchesTasks::class, new CairoTaskDispatcher());
    $runtime->serve($app, method_exists($runtime, 'http') ? $runtime->http($app) : $app->http($runtime->address()));
    return $app;
}

$_ENV['APP_RUNNING_IN_CONSOLE'] = false;
// Laravel and packages ask $_SERVER whether Octane serves them. Cairo makes $_SERVER anew for
// each request, of the request and of what the thread put there itself: the environment, where
// octane:cairo sets the flag, is getenv()'s alone.
$_SERVER['LARAVEL_OCTANE'] = $_ENV['LARAVEL_OCTANE'] = 1;
if (!$inFile($app, 'threads')) {
    $app->threads((int) getenv('CAIRO_OCTANE_WORKERS') ?: 'auto');
}
if (!$inFile($app, 'concurrency')) {
    $app->concurrency('isolated');
}
if (!$app->isolated()) {
    throw new LogicException('an Octane worker runs one request at a time: the App must be in isolated or classic mode');
}
if (!$inFile($app, 'maxRequests')) {
    $maxRequests = getenv('CAIRO_OCTANE_MAX_REQUESTS');
    $app->maxRequests($maxRequests === false || $maxRequests === '' ? 500 : (int) $maxRequests);
}
// Overload: a request that has waited this long for a free thread gets a 503, and is not run.
if (($wait = (float) getenv('CAIRO_OCTANE_MAX_QUEUE_WAIT')) > 0 && !$inFile($app, 'maxQueueWait')) {
    if (!method_exists($app, 'maxQueueWait')) {
        throw new RuntimeException('--max-queue-wait needs Cairo 0.16.0 or later (App::maxQueueWait())');
    }
    $app->maxQueueWait($wait);
}
// Finds what an app keeps of a request in a static. Octane's sandbox sets
// the app statics for each request, so they are not reported.
if (getenv('CAIRO_OCTANE_DETECT_LEAKS') && !$inFile($app, 'detectLeaks')) {
    if (!method_exists($app, 'detectLeaks')) {
        throw new RuntimeException('--detect-leaks needs Cairo 0.5 or later (App::detectLeaks())');
    }
    $app->detectLeaks(ignore: AppStatics::names());
}

// The HTTP server of cairo.yml says where it listens; Octane's --host and --port are for an app without one.
$http = $inFile($app, 'http') ? $app->http() : $app->http((getenv('CAIRO_OCTANE_HOST') ?: '127.0.0.1') . ':' . (getenv('CAIRO_OCTANE_PORT') ?: '8000'));
if (($public = getenv('CAIRO_OCTANE_PUBLIC_PATH')) && method_exists($http, 'publicDir') && !$inFile($http, 'publicDir')) {
    $http->publicDir($public);
}

$client = new CairoClient();
$worker = new Worker(new ApplicationFactory($basePath), $client);
$worker->boot([DispatchesTasks::class => new CairoTaskDispatcher()]);
TaskConnections::install($worker->application());
// A request runs under its own context here, so its next wait ends once its client has left
// (Cairo\Context\Canceled). That is no error of the app's: it stays out of Laravel's log while
// the request's context says the client is gone, and only then.
$handler = $worker->application()->make(ExceptionHandler::class);
if (method_exists($handler, 'dontReportWhen')) {
    $handler->dontReportWhen(static fn (Throwable $e): bool => $e instanceof Canceled && Context::current()->err() instanceof Canceled);
}
// The app's routes/cairo.php, as in fiber mode, where the runtime loads it.
if (class_exists(CairoRoutes::class)) {
    CairoRoutes::load($http, $worker->application());
}
// The event that a request has let go of its worker is Octane 2.24's: an older Octane has nobody to tell.
$tellsReleased = method_exists($worker, 'operationReleased');
$http->fallback(static function (Request $req) use ($client, $worker, $tellsReleased): Response {
    try {
        return $client->handle($worker, $req);
    } catch (Throwable $e) {
        report($e);
        return CairoClient::serverError('Internal Server Error');
    } finally {
        if ($tellsReleased) {
            $worker->operationReleased();
        }
        // Before the next request gets this app, as its connections would
        // close with the request under PHP-FPM.
        OpenTransactions::rollBack($worker);
    }
});

return $app;
