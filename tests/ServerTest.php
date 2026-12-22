<?php

declare(strict_types=1);

namespace Cairo\Octane\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Starts `php artisan octane:start --server=cairo` on a Laravel app made by
 * tests/fixture/setup.sh (CAIRO_OCTANE_TEST_APP) with a cairo binary
 * (CAIRO_BINARY), on one PHP thread, and talks to it over HTTP.
 */
final class ServerTest extends TestCase
{
    private static ?Process $server = null;
    private static string $base = '';
    /** @var array<string, string> more environment for the server */
    private array $env = [];

    /** @return array<string, array{0: string}> */
    public static function modes(): array
    {
        return ['isolated' => ['isolated'], 'fibers' => ['fibers']];
    }

    #[DataProvider('modes')]
    public function testServesTheApp(string $mode): void
    {
        $this->start($mode);
        self::assertSame('hello', $this->get('/octane-test/hello')[1]);
        self::assertSame("User-agent: *\n", $this->get('/robots.txt')[1], 'public/ files are served');
        self::assertSame(404, $this->get('/missing.css')[0], 'a missing file reaches Laravel');
        self::assertSame(['octane' => true], $this->json('/octane-test/flag'), 'a request does not see Octane\'s flag in $_SERVER');
    }

    /**
     * The app's routes/cairo.php declares routes on Cairo's server, in both
     * modes: Cairo answers them, and a Laravel route of the same path is
     * never reached, which the log says. With a runtime that does not know
     * the file (before cairophp/laravel 0.5) the server does not start.
     */
    #[DataProvider('modes')]
    public function testRoutesCairoPhpIsServedBesideLaravel(string $mode): void
    {
        $app = getenv('CAIRO_OCTANE_TEST_APP');
        $binary = getenv('CAIRO_BINARY');
        if (!$app || !$binary) {
            self::markTestSkipped('set CAIRO_OCTANE_TEST_APP (see tests/fixture/setup.sh) and CAIRO_BINARY');
        }
        copy(__DIR__ . '/fixture/cairo-routes.php', $app . '/routes/cairo.php');
        if (!is_file($app . '/vendor/cairophp/laravel/src/CairoRoutes.php')) {
            $server = new Process([PHP_BINARY, 'artisan', 'octane:cairo', '--port=' . self::freePort(), '--workers=1', "--mode={$mode}", "--binary={$binary}"], $app);
            $server->setTimeout(30);
            $server->run();
            self::assertStringContainsString('routes/cairo.php needs cairophp/laravel 0.5.0', $server->getOutput() . $server->getErrorOutput());
            return;
        }
        $this->start($mode);
        self::assertSame([200, 'cairo 7'], $this->get('/octane-test/beside/7'));
        self::assertSame('hello', $this->get('/octane-test/hello')[1]);
        self::assertStringContainsString(
            'GET /octane-test/beside/{id} is answered by routes/cairo.php in PHP: the Laravel route of the same path',
            self::$server?->getOutput() . self::$server?->getErrorOutput(),
        );
    }

    /**
     * The app's cairo.yml (Cairo 0.18 and newer), in both modes: the app is
     * served on the file's HTTP server, and what the file sets wins over
     * Octane's options, which the App would otherwise refuse as set twice.
     */
    #[DataProvider('modes')]
    #[Group('cairo-yml')]
    public function testTheServerOfTheAppsCairoYml(string $mode): void
    {
        $app = getenv('CAIRO_OCTANE_TEST_APP');
        if (!$app) {
            self::markTestSkipped('set CAIRO_OCTANE_TEST_APP (see tests/fixture/setup.sh) and CAIRO_BINARY');
        }
        $port = self::freePort();
        file_put_contents($app . '/cairo.yml', <<<YAML
            threads: 1
            limits:
              max_requests: 50
            http:
              - listen: "127.0.0.1:{$port}"
                public_dir: public
            YAML);
        $this->startOn("http://127.0.0.1:{$port}", $mode, '--port=' . self::freePort(), '--max-requests=10');
        self::assertSame('hello', $this->get('/octane-test/hello')[1]);
        self::assertSame([200, "User-agent: *\n"], $this->get('/robots.txt'));
        self::assertStringContainsString('the address of cairo.yml', (string) self::$server?->getOutput());
    }

    /**
     * A cairo.yml that sets app.mode: fibers is served on the runtime's fiber path,
     * whatever --mode says: eight requests at once on one thread each keep their own
     * user, route, URL and query after a wait, and they overlap.
     */
    #[Group('cairo-yml')]
    public function testAFileThatSaysFibersIsServedInFiberMode(): void
    {
        $app = getenv('CAIRO_OCTANE_TEST_APP');
        if (!$app) {
            self::markTestSkipped('set CAIRO_OCTANE_TEST_APP (see tests/fixture/setup.sh) and CAIRO_BINARY');
        }
        $port = self::freePort();
        file_put_contents($app . '/cairo.yml', <<<YAML
            threads: 1
            app:
              mode: fibers
            http:
              - listen: "127.0.0.1:{$port}"
            YAML);
        $this->startOn("http://127.0.0.1:{$port}", 'isolated', '--port=' . self::freePort());
        $multi = curl_multi_init();
        $handles = [];
        for ($i = 1; $i <= 8; $i++) {
            $handles[$i] = curl_init(self::$base . "/octane-test/mixed/{$i}");
            curl_setopt($handles[$i], CURLOPT_RETURNTRANSFER, true);
            curl_multi_add_handle($multi, $handles[$i]);
        }
        $start = microtime(true);
        do {
            curl_multi_exec($multi, $running);
            curl_multi_select($multi, 0.1);
        } while ($running > 0);
        $took = microtime(true) - $start;
        $waits = [];
        foreach ($handles as $i => $h) {
            $out = json_decode((string) curl_multi_getcontent($h), true);
            $waits[] = $out['waited'] ?? null;
            unset($out['waited']);
            self::assertSame(['auth' => $i, 'route' => $i, 'url' => self::$base . "/octane-test/mixed/{$i}", 'db' => $i], $out, "request {$i} saw another request's state");
        }
        self::assertWaitsOverlap($waits);
        // Eight requests waiting 100 ms each on one thread: one at a time would take 0.8 s.
        self::assertLessThan(0.6, $took, sprintf('took %.2fs: the requests did not overlap', $took));
    }

    #[DataProvider('modes')]
    public function testStateDoesNotCarryOver(string $mode): void
    {
        $this->start($mode);
        self::assertSame(['user' => 7], $this->json('/octane-test/login/7'));
        self::assertSame(['user' => null], $this->json('/octane-test/whoami'));
        self::assertSame(['user' => null], $this->json('/octane-test/whoami'));
    }

    #[DataProvider('modes')]
    public function testConcurrentlyOverlapsTheTasks(string $mode): void
    {
        $this->start($mode);
        $out = $this->json('/octane-test/concurrently');
        self::assertSame(['a' => 1, 'b' => 2, 'c' => 3], $out['results']);
        self::assertLessThan(450, $out['ms'], 'three 200 ms tasks ran one after another');
        self::assertSame(500, $this->get('/octane-test/timeout')[0], 'a task past its wait ends the request');
    }

    #[DataProvider('modes')]
    public function testStreamedResponsesArriveWhileTheyAreMade(string $mode): void
    {
        $this->start($mode);
        [$early, $body, $gap] = $this->timed('/octane-test/stream');
        self::assertSame("part 1\npart 2 for nobody\n", $body);
        self::assertLessThan(0.25, $early, 'the first part waited for the second');
        self::assertGreaterThan(0.2, $gap, 'the parts came together, not while the response was made');

        if ($mode === 'isolated') {
            // Fiber mode is the runtime's, whose own tests have this stream (cairophp/laravel).
            [$early, $body, $gap] = $this->timed('/octane-test/stream/generator');
            self::assertSame("part 1\npart 2 for nobody\n", $body, 'a generator stream sends what it yields');
            self::assertLessThan(0.25, $early, 'the first piece waited for the second');
            self::assertGreaterThan(0.2, $gap, 'the pieces came together, not while the response was made');
        }

        [$early, $body, $gap] = $this->timed('/octane-test/events');
        self::assertStringStartsWith("event: update\ndata: one\n\nevent: update\ndata: two\n\n", $body);
        self::assertLessThan(0.25, $early, 'the first event waited for the second');
        self::assertGreaterThan(0.2, $gap, 'the events came together, not while the response was made');

        $file = (string) file_get_contents(getenv('CAIRO_OCTANE_TEST_APP') . '/composer.json');
        self::assertSame([200, $file], $this->get('/octane-test/download'));
        self::assertSame([206, substr($file, 3, 5)], $this->get('/octane-test/download', ['Range: bytes=3-7']));
        // The app that streamed is as clean for the next request as any.
        self::assertSame(['user' => null], $this->json('/octane-test/whoami'));
    }

    #[DataProvider('modes')]
    public function testATransactionLeftOpenEndsWithItsRequest(string $mode): void
    {
        $this->start($mode);
        self::assertSame(500, $this->get('/octane-test/transaction/forgets')[0]);
        // The same booted app serves the next request: Laravel counts no
        // transaction on its connection, and a transaction of its own works.
        self::assertSame(['level' => 0, 'pdo' => false], $this->json('/octane-test/transaction/state'));
    }

    public function testFiberModeRunsRequestsAtOnceWithTheirOwnState(): void
    {
        $this->start('fibers', '--detect-leaks');
        $n = 40;
        $multi = curl_multi_init();
        $handles = [];
        for ($i = 1; $i <= $n; $i++) {
            $handles[$i] = curl_init(self::$base . "/octane-test/mixed/{$i}");
            curl_setopt($handles[$i], CURLOPT_RETURNTRANSFER, true);
            curl_multi_add_handle($multi, $handles[$i]);
        }
        $start = microtime(true);
        do {
            curl_multi_exec($multi, $running);
            curl_multi_select($multi, 0.1);
        } while ($running > 0);
        $took = microtime(true) - $start;
        $waits = [];
        foreach ($handles as $i => $h) {
            $out = json_decode((string) curl_multi_getcontent($h), true);
            $waits[] = $out['waited'] ?? null;
            unset($out['waited']);
            self::assertSame(['auth' => $i, 'route' => $i, 'url' => self::$base . "/octane-test/mixed/{$i}", 'db' => $i], $out, "request {$i} saw another request's state");
        }
        self::assertWaitsOverlap($waits);
        // 40 requests waiting 100 ms each, 8 at a time on one thread.
        self::assertLessThan(2.0, $took, sprintf('took %.2fs: requests did not overlap', $took));
        // Each request had a world of its own on the thread's app: none left the others anything.
        self::assertStringNotContainsString('leak watch:', self::$server->getOutput() . self::$server->getErrorOutput());
    }

    public function testIsolatedModeReplacesAThreadAfterMaxRequests(): void
    {
        $this->start('isolated', '--max-requests=3');
        self::assertNotNull($this->servedByOneThread(50, 400), 'the thread was never replaced');
    }

    public function testFiberModeCountsMaxRequestsForEachRequestAtOnce(): void
    {
        // One thread with 4 requests at once: replaced after 3 x 4
        // requests, one of which the start has made.
        $this->start('fibers', '--max-requests=3', '--concurrency=4');
        $served = $this->servedByOneThread(100, 200);
        self::assertNotNull($served, 'the thread was never replaced');
        self::assertGreaterThanOrEqual(11, $served);
    }

    public function testMaxRequestsOfZeroNeverReplacesAThread(): void
    {
        $this->start('isolated', '--max-requests=0');
        self::assertNull($this->servedByOneThread(2, 700));
    }

    #[DataProvider('modes')]
    public function testReloadGivesTheWorkersNewCode(string $mode): void
    {
        $this->probe('one', time() - 10);
        $this->start($mode);
        self::assertSame('one', $this->get('/octane-test/probe')[1]);

        $this->probe('two', time());
        self::assertSame('one', $this->get('/octane-test/probe')[1], 'a worker keeps the code it has loaded');
        $reload = new Process([PHP_BINARY, 'artisan', 'octane:reload', '--server=cairo'], (string) getenv('CAIRO_OCTANE_TEST_APP'));
        self::assertSame(0, $reload->run(), $reload->getOutput() . $reload->getErrorOutput());
        $this->waitForProbe('two');
        self::assertSame(['user' => null], $this->json('/octane-test/whoami'));
    }

    #[DataProvider('modes')]
    public function testWatchReloadsWhenAFileChanges(string $mode): void
    {
        $this->probe('one', time() - 10);
        $this->start($mode, '--watch');
        self::assertSame('one', $this->get('/octane-test/probe')[1]);
        $this->probe('two', time());
        $this->waitForProbe('two');
    }

    public function testFiberModeServesAnAppThatDeclaresFunctionsBehindAStatic(): void
    {
        // The app boots once for a thread, as in isolated mode: what it
        // declares then, it declares once.
        $this->env = ['CAIRO_OCTANE_TEST_UNSAFE' => '1'];
        $this->start('fibers', '--concurrency=4');
        self::assertStringContainsString('(fibers mode)', self::$server->getOutput() . self::$server->getErrorOutput());
        for ($i = 1; $i <= 12; $i++) {
            self::assertSame(['user' => $i], $this->json("/octane-test/login/{$i}"));
        }
    }

    #[DataProvider('modes')]
    public function testTheServerFileServesWithItsSettingsInTheEnvironment(string $mode): void
    {
        // A container starts `cairo serve bin/cairo-worker.php` itself, with
        // what octane:cairo would have set.
        $app = getenv('CAIRO_OCTANE_TEST_APP');
        $binary = getenv('CAIRO_BINARY');
        if (!$app || !$binary) {
            self::markTestSkipped('set CAIRO_OCTANE_TEST_APP (see tests/fixture/setup.sh) and CAIRO_BINARY');
        }
        $port = self::freePort();
        self::$base = "http://127.0.0.1:{$port}";
        self::$server = new Process([$binary, 'serve', dirname(__DIR__) . '/bin/cairo-worker.php'], $app, [
            'LARAVEL_OCTANE' => 1,
            'APP_BASE_PATH' => $app,
            'CAIRO_OCTANE_HOST' => '127.0.0.1',
            'CAIRO_OCTANE_PORT' => $port,
            'CAIRO_OCTANE_PUBLIC_PATH' => $app . '/public',
            'CAIRO_OCTANE_MODE' => $mode,
            'CAIRO_OCTANE_WORKERS' => 3,
            'CAIRO_OCTANE_CONCURRENCY' => 4,
            'CAIRO_OCTANE_MAX_REQUESTS' => 3,
        ]);
        self::$server->start();
        $this->waitForTheServer();
        self::assertStringContainsString('request_threads=3 ', self::$server->getOutput() . self::$server->getErrorOutput());
        self::assertSame(['user' => 7], $this->json('/octane-test/login/7'));
        self::assertSame(['user' => null], $this->json('/octane-test/whoami'));
    }

    protected function tearDown(): void
    {
        self::$server?->stop(10);
        self::$server = null;
        foreach (['/app/ReloadProbe.php', '/routes/cairo.php', '/cairo.yml'] as $made) {
            if (is_file($file = getenv('CAIRO_OCTANE_TEST_APP') . $made)) {
                unlink($file);
            }
        }
    }

    /** Writes app/ReloadProbe.php with $value, changed at $time. */
    private function probe(string $value, int $time): void
    {
        $app = getenv('CAIRO_OCTANE_TEST_APP');
        if (!$app) {
            self::markTestSkipped('set CAIRO_OCTANE_TEST_APP (see tests/fixture/setup.sh) and CAIRO_BINARY');
        }
        $file = $app . '/app/ReloadProbe.php';
        file_put_contents($file . '.next', "<?php\n\nnamespace App;\n\nfinal class ReloadProbe\n{\n    public const VALUE = '{$value}';\n}\n");
        touch($file . '.next', $time);
        rename($file . '.next', $file);
    }

    private function waitForProbe(string $value): void
    {
        $deadline = microtime(true) + 15;
        while (($got = $this->get('/octane-test/probe')[1]) !== $value) {
            if (microtime(true) > $deadline) {
                self::fail("the workers still answer '{$got}', not '{$value}':\n" . self::$server?->getOutput() . self::$server?->getErrorOutput());
            }
            usleep(50_000);
        }
    }

    private function start(string $mode, string ...$options): void
    {
        $port = self::freePort();
        $this->startOn("http://127.0.0.1:{$port}", $mode, "--port={$port}", ...$options);
    }

    /** Runs octane:cairo in $mode with $options and waits until $base answers. */
    private function startOn(string $base, string $mode, string ...$options): void
    {
        $app = getenv('CAIRO_OCTANE_TEST_APP');
        $binary = getenv('CAIRO_BINARY');
        if (!$app || !$binary) {
            self::markTestSkipped('set CAIRO_OCTANE_TEST_APP (see tests/fixture/setup.sh) and CAIRO_BINARY');
        }
        self::$base = $base;
        self::$server = new Process([PHP_BINARY, 'artisan', 'octane:cairo', '--workers=1', "--mode={$mode}", "--binary={$binary}", ...$options], $app, $this->env);
        self::$server->start();
        $this->waitForTheServer();
    }

    private function waitForTheServer(): void
    {
        $deadline = microtime(true) + 30;
        while (@file_get_contents(self::$base . '/octane-test/hello') !== 'hello') {
            if (microtime(true) > $deadline || !self::$server->isRunning()) {
                self::fail("the server did not start:\n" . self::$server->getOutput() . self::$server->getErrorOutput());
            }
            usleep(100_000);
        }
    }

    /**
     * @param list<string> $headers
     * @return array{0: int, 1: string} status and body
     */
    private function get(string $path, array $headers = []): array
    {
        $h = curl_init(self::$base . $path);
        curl_setopt($h, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($h, CURLOPT_HTTPHEADER, $headers);
        $body = (string) curl_exec($h);
        return [(int) curl_getinfo($h, CURLINFO_RESPONSE_CODE), $body];
    }

    /**
     * @return array{0: float, 1: string, 2: float} the seconds until the body's first bytes, the body, and the
     *   seconds from its first bytes to its last: the handler's wait between them when it is sent as it is made
     */
    private function timed(string $path): array
    {
        $start = microtime(true);
        $early = null;
        $last = null;
        $body = '';
        $h = curl_init(self::$base . $path);
        curl_setopt($h, CURLOPT_WRITEFUNCTION, static function ($h, string $piece) use (&$early, &$last, &$body, $start): int {
            $last = microtime(true) - $start;
            $early ??= $last;
            $body .= $piece;
            return strlen($piece);
        });
        curl_exec($h);
        return [(float) $early, $body, (float) $last - (float) $early];
    }

    /**
     * At least two of the requests' waits (hrtime ns, [from, to]) were under way at once: a server that serves
     * one request at a time never gives that, whatever its speed, and two is all that it takes to show it. More
     * would count how many the server took up before the first wait ended, which depends on how fast it is.
     *
     * @param list<?array{0: int, 1: int}> $waits
     */
    private static function assertWaitsOverlap(array $waits): void
    {
        self::assertNotContains(null, $waits, 'a request did not say when it waited');
        usort($waits, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $overlap = false;
        for ($i = 1; $i < count($waits); $i++) {
            $overlap = $overlap || $waits[$i][0] < $waits[$i - 1][1];
        }
        self::assertTrue($overlap, 'no two requests waited at once: they were served one after another');
    }

    /** @return array<string, mixed> */
    private function json(string $path): array
    {
        [$status, $body] = $this->get($path);
        self::assertSame(200, $status, $body);
        return json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * How many requests in a row, each waiting $ms, the thread that answers
     * the first one answers before another thread does; null when it
     * answered all $most.
     */
    private function servedByOneThread(int $ms, int $most): ?int
    {
        $first = $this->json("/octane-test/thread/{$ms}")['thread'];
        for ($n = 1; $n < $most; $n++) {
            if ($this->json("/octane-test/thread/{$ms}")['thread'] !== $first) {
                return $n;
            }
        }
        return null;
    }

    private static function freePort(): int
    {
        $s = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr((string) stream_socket_get_name($s, false), ':'), 1);
        fclose($s);
        return $port;
    }
}
