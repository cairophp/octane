<?php

declare(strict_types=1);

namespace Cairo\Octane\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * More requests than the server can run, and clients that give up:
 * `--max-queue-wait` refuses a request that has waited too long for its
 * turn, and a request whose client left ends at its next wait (always in
 * isolated mode, with `--stop-when-client-leaves` in fiber mode).
 */
final class OverloadTest extends TestCase
{
    private ?Process $server = null;
    private string $base = '';
    private string $app = '';
    private string $binary = '';

    /** @return array<string, array{0: string}> */
    public static function modes(): array
    {
        return ['isolated' => ['isolated'], 'fibers' => ['fibers']];
    }

    protected function setUp(): void
    {
        $this->app = (string) getenv('CAIRO_OCTANE_TEST_APP');
        $this->binary = (string) getenv('CAIRO_BINARY');
        if ($this->app === '' || $this->binary === '') {
            self::markTestSkipped('set CAIRO_OCTANE_TEST_APP (see tests/fixture/setup.sh) and CAIRO_BINARY');
        }
    }

    protected function tearDown(): void
    {
        $this->server?->stop(10);
    }

    #[DataProvider('modes')]
    public function testARequestThatWaitedTooLongForItsTurnIsRefused(string $mode): void
    {
        $options = ["--mode={$mode}", '--concurrency=1', '--max-queue-wait=0.3'];
        if ($mode === 'fibers' && !$this->runtimeKnows('max_queue_wait')) {
            $this->refuses('needs cairophp/laravel 0.3.0', ...$options);
            return;
        }
        $has = new Process([$this->binary, 'php', '-r', 'exit(method_exists(Cairo\\App::class, "maxQueueWait") ? 0 : 1);']);
        if ($has->run() !== 0) {
            // A Cairo before 0.16.0 would serve without the limit and say nothing.
            $this->refuses('needs Cairo 0.16.0', ...$options);
            return;
        }
        $this->start(...$options);
        $start = microtime(true);
        $multi = curl_multi_init();
        $handles = [];
        foreach (['/octane-test/spins/1200', '/octane-test/spins/10'] as $path) {
            $handles[] = $h = curl_init($this->base . $path);
            curl_setopt($h, CURLOPT_RETURNTRANSFER, true);
            curl_multi_add_handle($multi, $h);
            // The request is on the wire before the next one starts, and the
            // server has had it for a while: the first holds the one thread,
            // or its one place, when the second comes. One exec only starts
            // the connection, so both requests could go out together.
            $sending = microtime(true) + 5;
            do {
                curl_multi_exec($multi, $running);
                curl_multi_select($multi, 0.01);
            } while (curl_getinfo($h, CURLINFO_REQUEST_SIZE) === 0 && microtime(true) < $sending);
            usleep(100_000);
        }
        $refusedAfter = null;
        do {
            curl_multi_exec($multi, $running);
            curl_multi_select($multi, 0.05);
            if ($refusedAfter === null && curl_getinfo($handles[1], CURLINFO_RESPONSE_CODE) === 503) {
                $refusedAfter = microtime(true) - $start;
            }
        } while ($running > 0);
        self::assertSame(200, curl_getinfo($handles[0], CURLINFO_RESPONSE_CODE));
        self::assertSame(503, curl_getinfo($handles[1], CURLINFO_RESPONSE_CODE));
        self::assertNotNull($refusedAfter);
        self::assertLessThan(1.0, $refusedAfter, 'the request was refused when the thread was free, not when it had waited its longest');
        self::assertSame(['spins: start', 'spins: end'], $this->notes(), 'the refused request ran');
    }

    public function testInIsolatedModeARequestEndsAtItsNextWaitOnceItsClientLeft(): void
    {
        $this->start('--mode=isolated');
        self::assertSame(['waits: start', 'waits: caught Cairo\\Context\\Canceled'], $this->afterTheClientLeft());
    }

    public function testInFiberModeARequestRunsOnUnlessTheOptionStopsIt(): void
    {
        $this->start('--mode=fibers');
        self::assertSame(['waits: start', 'waits: after the wait'], $this->afterTheClientLeft());
        $this->server?->stop(10);

        if (!$this->runtimeKnows('stop_when_client_leaves')) {
            $this->refuses('needs cairophp/laravel 0.3.0', '--mode=fibers', '--stop-when-client-leaves');
            return;
        }
        $this->start('--mode=fibers', '--stop-when-client-leaves');
        self::assertSame(['waits: start', 'waits: caught Cairo\\Context\\Canceled'], $this->afterTheClientLeft());
    }

    /**
     * A client asks for a page that waits 600 ms and leaves after 150.
     *
     * @return list<string> how far its request came, a second later
     */
    private function afterTheClientLeft(): array
    {
        $log = $this->app . '/storage/logs/laravel.log';
        $logged = is_file($log) ? filesize($log) : 0;
        $h = curl_init($this->base . '/octane-test/waits/600');
        curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => 150]);
        self::assertFalse(curl_exec($h), 'the client was to leave before the answer');
        $deadline = microtime(true) + 5;
        do {
            usleep(100_000);
            $notes = $this->notes();
        } while (count($notes) < 2 && microtime(true) < $deadline);
        // A client that stays is served as ever, and nobody's leaving is an error in the app's log.
        self::assertSame('{"done":true}', (string) file_get_contents($this->base . '/octane-test/waits/10'));
        clearstatcache();
        self::assertSame($logged, is_file($log) ? filesize($log) : 0, 'a client that left was logged as an error');
        return array_slice($notes, 0, 2);
    }

    /** Whether the installed runtime (cairophp/laravel) has the setting that fiber mode hands it. */
    private function runtimeKnows(string $setting): bool
    {
        $asks = new Process([PHP_BINARY, '-r', 'require "vendor/autoload.php"; exit(isset(Cairo\\Laravel\\Settings::OPTIONS[$argv[1]]) ? 0 : 1);', $setting], $this->app);
        return $asks->run() === 0;
    }

    /** The server does not start with these options, and says what they need. */
    private function refuses(string $needs, string ...$options): void
    {
        $server = new Process([PHP_BINARY, 'artisan', 'octane:cairo', '--port=' . self::freePort(), '--workers=1', "--binary={$this->binary}", ...$options], $this->app);
        $server->setTimeout(30);
        $server->run();
        self::assertStringContainsString($needs, $server->getOutput() . $server->getErrorOutput());
    }

    private function start(string ...$options): void
    {
        @unlink($this->app . '/storage/octane-test-notes');
        $port = self::freePort();
        $this->base = "http://127.0.0.1:{$port}";
        $this->server = new Process([PHP_BINARY, 'artisan', 'octane:cairo', "--port={$port}", '--workers=1', "--binary={$this->binary}", ...$options], $this->app);
        $this->server->start();
        $deadline = microtime(true) + 30;
        while (@file_get_contents($this->base . '/octane-test/hello') !== 'hello') {
            if (microtime(true) > $deadline || !$this->server->isRunning()) {
                self::fail("the server did not start:\n" . $this->server->getOutput() . $this->server->getErrorOutput());
            }
            usleep(100_000);
        }
    }

    /** @return list<string> */
    private function notes(): array
    {
        return json_decode((string) file_get_contents($this->base . '/octane-test/notes'), true, flags: JSON_THROW_ON_ERROR)['notes'];
    }

    private static function freePort(): int
    {
        $s = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr((string) stream_socket_get_name($s, false), ':'), 1);
        fclose($s);
        return $port;
    }
}
