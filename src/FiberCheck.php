<?php

declare(strict_types=1);

namespace Cairo\Octane;

use Cairo\World;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteAction;
use Laravel\Octane\Worker;
use Throwable;

/**
 * Whether the app can run in fiber mode, tried and not guessed: fiber mode
 * boots several apps on one PHP thread, each in its own world, and this does
 * the same with two. An app's world has its own static properties, but what
 * code does to the thread is done once for all of them: a file that was
 * included, a function or a constant that was declared. Code that does
 * such a thing again in the second app, because a static told it that it
 * had not, fails there. So both apps boot, load what their routes name, and
 * answer the given URLs, and whatever the second cannot do that the first
 * could is a problem.
 *
 * Runs under `cairo php` (bin/cairo-check.php), in a process of its own: a
 * fatal error there ends that process, and its caller reads the error.
 */
final class FiberCheck
{
    /** @var array<string, array{step: string, message: string, file: string, line: int}> */
    private array $problems = [];

    /**
     * @param list<string> $urls paths to GET on each app
     * @return list<array{step: string, message: string, file: string, line: int}>
     */
    public static function run(string $basePath, array $urls): array
    {
        $check = new self();
        if (!class_exists(World::class)) {
            return [$check->problem('start', 'This cairo binary has no Cairo\\World: fiber mode needs Cairo 0.12 or later.')];
        }
        $apps = [];
        foreach (['first', 'second'] as $which) {
            $app = $check->step("booting the {$which} app", static fn (): array => WorkerPool::boot($basePath, new CairoClient()));
            if ($app === null) {
                return array_values($check->problems);
            }
            $apps[$which] = $app;
        }
        // The first app once more at the end: the second must not have
        // broken what the first one did to the thread.
        foreach (['first', 'second', 'first'] as $which) {
            [$world, $worker] = $apps[$which];
            $world->run(static fn () => $check->exercise($which, $worker, $urls));
        }
        return array_values($check->problems);
    }

    /** @param list<string> $urls */
    private function exercise(string $which, Worker $worker, array $urls): void
    {
        $app = $worker->application();
        foreach ($app->make('router')->getRoutes()->getRoutes() as $route) {
            $this->step("loading the route {$route->uri()} on the {$which} app", static fn () => self::load($app, $route));
        }
        foreach ($urls as $url) {
            $this->step("GET {$url} on the {$which} app", static function () use ($app, $url): void {
                $response = $app->make(Kernel::class)->handle(Request::create($url));
                if (($response->exception ?? null) instanceof Throwable) {
                    throw $response->exception;
                }
            });
        }
    }

    /** Loads what a route names without running it: its closure from the route cache, its controller, its middleware. */
    private static function load(Application $app, Route $route): void
    {
        if (RouteAction::containsSerializedClosure($route->getAction())) {
            unserialize($route->getAction('uses'))->getClosure();
        } elseif (is_string($route->getAction('uses'))) {
            class_exists($route->getControllerClass() ?? '');
        }
        foreach ($app->make('router')->gatherRouteMiddleware($route) as $middleware) {
            if (is_string($middleware)) {
                class_exists(explode(':', $middleware, 2)[0]);
            }
        }
    }

    /**
     * @template T
     * @param callable(): T $do
     * @return T|null null when it threw, which is then a problem
     */
    private function step(string $step, callable $do): mixed
    {
        try {
            return $do();
        } catch (Throwable $e) {
            $this->problem($step, $e::class . ': ' . $e->getMessage(), $e->getFile(), $e->getLine());
            return null;
        }
    }

    /**
     * One problem for each place in the code, at the step that met it first.
     *
     * @return array{step: string, message: string, file: string, line: int}
     */
    private function problem(string $step, string $message, string $file = '', int $line = 0): array
    {
        return $this->problems["{$file}:{$line}:{$message}"] ??= ['step' => $step, 'message' => $message, 'file' => $file, 'line' => $line];
    }
}
