<?php

declare(strict_types=1);

namespace Cairo\Octane;

use Cairo\Laravel\Database\TransactionsOfTasks;
use Cairo\Laravel\Pools;
use Cairo\Laravel\Settings;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Database\SQLiteConnection;

/**
 * A database connection for each task of a request in isolated mode. The
 * tasks of Octane::concurrently() run at once, and a database session runs
 * one statement at a time: on the app's one connection the second task's
 * query failed (MySQL: "Cannot execute queries while other unbuffered
 * queries are active"), and the transactions of two tasks were one.
 *
 * So the app takes its connections from the thread's pools, as in fiber
 * mode: the request has one until it ends, and so has each of its tasks,
 * with its own transactions. The pools are the runtime's (cairophp/laravel),
 * with its settings: `pool` and `pool_max` of config/cairo.php.
 *
 * Not SQLite: its statements never wait beside each other on a thread, and
 * its file has one writer. A task that waits inside a transaction would
 * have the next one's INSERT hold the thread for the lock until SQLite
 * gives up, so the app's one connection stays.
 */
final class TaskConnections
{
    public static function install(Application $app): void
    {
        // The pools of an older runtime count the transactions of all tasks as one: with them a
        // task's rows would be lost without an error, so the app keeps its one connection there.
        if (!class_exists(TransactionsOfTasks::class)) {
            return;
        }
        $settings = Settings::from((array) $app->make('config')->get('cairo', []), getenv());
        if ($settings->pool === 'off') {
            return;
        }
        $sqlite = Connection::getResolver('sqlite')
            ?? static fn (...$connection): SQLiteConnection => new SQLiteConnection(...$connection);
        Pools::install($app, $settings->pool, $settings->poolMax);
        Connection::resolverFor('sqlite', $sqlite);
    }
}
