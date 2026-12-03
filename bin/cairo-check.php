<?php

// What `php artisan cairo:check` runs, and `php artisan octane:cairo` before
// it starts fiber mode: `cairo php cairo-check.php`, which boots two apps on
// one thread as fiber mode does (Cairo\Octane\FiberCheck) and prints what it
// found as one line of JSON behind "cairo-check:". A fatal error ends the
// process before that: the function below, which is registered before the
// app's own and so runs first, prints the error as the problem.

declare(strict_types=1);

use Cairo\Octane\FiberCheck;

$report = static function (array $problems): void {
    echo "\ncairo-check:", json_encode(['problems' => $problems], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), "\n";
};
$done = false;
register_shutdown_function(static function () use ($report, &$done): void {
    $error = error_get_last();
    if (!$done && $error !== null && ($error['type'] & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR)) !== 0) {
        $report([['step' => 'booting two apps on one thread', 'message' => strtok($error['message'], "\n"), 'file' => $error['file'], 'line' => $error['line']]]);
    }
});

$basePath = getenv('APP_BASE_PATH') ?: dirname(__DIR__, 4);
require_once (getenv('COMPOSER_VENDOR_DIR') ?: $basePath . '/vendor') . '/autoload.php';

$_ENV['APP_RUNNING_IN_CONSOLE'] = false;
$problems = FiberCheck::run($basePath, json_decode(getenv('CAIRO_OCTANE_CHECK_URLS') ?: '[]', true));
$done = true;
$report($problems);
exit($problems === [] ? 0 : 1);
