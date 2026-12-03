<?php

declare(strict_types=1);

namespace Cairo\Octane;

use Illuminate\Database\Connection;
use Laravel\Octane\Worker;
use Throwable;

/**
 * The database transactions that a request left open on its booted app.
 * Under PHP-FPM the connections close with the request and the database
 * rolls back. Here the app keeps its connections, and Laravel counts the
 * transactions that are open on each: the next request's transaction would
 * be a savepoint inside one that is never committed, or, once the server
 * has rolled the connection back by itself, a savepoint inside none.
 */
final class OpenTransactions
{
    /**
     * Rolls back what is still open on the connections of $worker's app,
     * through Laravel, so that its count is zero again. Call it when a
     * request has ended and before another one gets the app.
     */
    public static function rollBack(Worker $worker): void
    {
        $app = $worker->application();
        if (!$app->resolved('db')) {
            return;
        }
        $db = $app->make('db');
        foreach ($db->getConnections() as $name => $connection) {
            if (!$connection instanceof Connection || $connection->transactionLevel() === 0) {
                continue;
            }
            try {
                $connection->rollBack(0);
            } catch (Throwable $e) {
                // It could not answer: the next request connects anew.
                report($e);
                $db->purge($name);
            }
        }
    }
}
