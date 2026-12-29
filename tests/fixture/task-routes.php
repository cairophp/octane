<?php

declare(strict_types=1);

// Routes of tests/TasksWithTheDatabaseTest.php: five tasks at once, started
// with Octane::concurrently() or with Cairo\async().

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Laravel\Octane\Facades\Octane;

$atOnce = static function (string $how, Closure $task): array {
    $tasks = [];
    for ($i = 1; $i <= 5; $i++) {
        $tasks[] = static fn (): mixed => $task($i);
    }
    if ($how === 'octane') {
        return Octane::concurrently($tasks);
    }
    $results = [];
    $error = null;
    foreach (array_map(\Cairo\async(...), $tasks) as $running) {
        try {
            $results[] = \Cairo\await($running);
        } catch (Throwable $e) {
            $error ??= $e;
        }
    }
    return $error === null ? $results : throw $error;
};

Route::get('/octane-test/tasks/queries/{how}', function (string $how) use ($atOnce) {
    $t = microtime(true);
    $results = $atOnce($how, static fn (int $i): int => (int) DB::selectOne('select ? as i, sleep(0.1) as s', [$i])->i);
    return ['results' => $results, 'ms' => (int) ((microtime(true) - $t) * 1000)];
});

// The third task fails after its first row.
Route::get('/octane-test/tasks/transactions/{how}', function (string $how) use ($atOnce) {
    if (!Schema::hasTable('octane_test_tasks')) {
        Schema::create('octane_test_tasks', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
    }
    DB::table('octane_test_tasks')->delete();
    $failed = null;
    try {
        $atOnce($how, static fn (int $i): bool => DB::transaction(static function () use ($i): bool {
            DB::table('octane_test_tasks')->insert(['name' => "{$i}-a"]);
            usleep(5_000);
            if ($i === 3) {
                throw new RuntimeException('task 3');
            }
            return DB::table('octane_test_tasks')->insert(['name' => "{$i}-b"]);
        }));
    } catch (RuntimeException $e) {
        $failed = $e->getMessage();
    }
    return [
        'failed' => $failed,
        'rows' => DB::table('octane_test_tasks')->orderBy('name')->pluck('name')->all(),
        'level' => DB::transactionLevel(),
    ];
});
