<?php

declare(strict_types=1);

namespace Cairo\Octane\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * The tasks of Octane::concurrently() and of Cairo\async() on a database
 * server (CAIRO_OCTANE_TEST_DB_*, a MySQL or MariaDB): each has a connection
 * and transactions of its own, in both modes.
 */
final class TasksWithTheDatabaseTest extends TestCase
{
    private ?Process $server = null;
    private string $base = '';

    /** @return array<string, array{0: string}> */
    public static function modes(): array
    {
        return ['isolated' => ['isolated'], 'fibers' => ['fibers']];
    }

    protected function tearDown(): void
    {
        $this->server?->stop(10);
    }

    #[DataProvider('modes')]
    public function testTheQueriesOfTasksOverlap(string $mode): void
    {
        if (!$this->start($mode)) {
            return;
        }
        // The second time every connection is open already.
        foreach (['octane', 'async', 'octane', 'async'] as $how) {
            $out = $this->json("/octane-test/tasks/queries/{$how}");
            self::assertSame([1, 2, 3, 4, 5], $out['results'] ?? $out, $how);
            self::assertLessThan(400, $out['ms'], "{$how}: five queries of 100 ms ran one after another");
        }
    }

    #[DataProvider('modes')]
    public function testEachTaskHasItsOwnTransaction(string $mode): void
    {
        if (!$this->start($mode)) {
            return;
        }
        foreach (['octane', 'async', 'octane', 'async'] as $how) {
            self::assertSame(
                ['failed' => 'task 3', 'rows' => ['1-a', '1-b', '2-a', '2-b', '4-a', '4-b', '5-a', '5-b'], 'level' => 0],
                $this->json("/octane-test/tasks/transactions/{$how}"),
                "{$how}: a task's rows are there when it committed, and only then",
            );
        }
    }

    /** False with a runtime whose pools count the transactions of all tasks as one (before cairophp/laravel 0.6). */
    private function start(string $mode): bool
    {
        $app = (string) getenv('CAIRO_OCTANE_TEST_APP');
        $binary = (string) getenv('CAIRO_BINARY');
        $host = (string) getenv('CAIRO_OCTANE_TEST_DB_HOST');
        if ($app === '' || $binary === '' || $host === '') {
            self::markTestSkipped('set CAIRO_OCTANE_TEST_APP (see tests/fixture/setup.sh), CAIRO_BINARY and CAIRO_OCTANE_TEST_DB_HOST, _DATABASE, _USERNAME and _PASSWORD');
        }
        if (!is_file($app . '/vendor/cairophp/laravel/src/Database/TransactionsOfTasks.php')) {
            self::assertDirectoryExists($app . '/vendor/cairophp/laravel');
            return false;
        }
        $env = ['DB_CONNECTION' => 'mysql', 'DB_PORT' => '3306'];
        foreach (['HOST', 'DATABASE', 'USERNAME', 'PASSWORD'] as $name) {
            $env["DB_{$name}"] = (string) getenv("CAIRO_OCTANE_TEST_DB_{$name}");
        }
        $s = stream_socket_server('tcp://127.0.0.1:0');
        $address = (string) stream_socket_get_name($s, false);
        fclose($s);
        $this->base = "http://{$address}";
        $port = substr((string) strrchr($address, ':'), 1);
        $this->server = new Process([PHP_BINARY, 'artisan', 'octane:cairo', '--workers=1', "--port={$port}", "--mode={$mode}", "--binary={$binary}"], $app, $env);
        $this->server->start();
        $deadline = microtime(true) + 30;
        while (@file_get_contents($this->base . '/octane-test/hello') !== 'hello') {
            if (microtime(true) > $deadline || !$this->server->isRunning()) {
                self::fail("the server did not start:\n" . $this->server->getOutput() . $this->server->getErrorOutput());
            }
            usleep(100_000);
        }
        return true;
    }

    /** @return array<string, mixed> the answer, or what came instead */
    private function json(string $path): array
    {
        $h = curl_init($this->base . $path);
        curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HTTPHEADER => ['Accept: application/json']]);
        $body = (string) curl_exec($h);
        $json = json_decode($body, true);
        return is_array($json) ? array_diff_key($json, ['trace' => 0]) : ['status' => curl_getinfo($h, CURLINFO_RESPONSE_CODE), 'body' => $body];
    }
}
