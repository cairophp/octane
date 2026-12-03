<?php

declare(strict_types=1);

namespace Cairo\Octane;

use Cairo\World;
use Laravel\Octane\ApplicationFactory;
use Laravel\Octane\Contracts\DispatchesTasks;
use Laravel\Octane\Worker;

/**
 * Fiber mode's booted apps on one PHP thread: every request in flight takes
 * one, so no two requests share an app (Octane's per-request sandbox is a
 * shallow clone: its managers, router and connections are the app's own).
 * Each app has a world (Cairo\World): inside it every static property of
 * Laravel, the app and its packages holds that app's value, with no list of
 * them. Apps are booted on first need, up to the thread's request limit
 * (App::maxInFlight()).
 */
final class WorkerPool
{
    /** @var list<array{0: World, 1: Worker}> */
    private array $idle = [];

    /** Boots the thread's first app: call it in server.php. */
    public function __construct(private readonly string $basePath, private readonly CairoClient $client)
    {
        $this->idle[] = self::boot($basePath, $client);
    }

    /**
     * Runs $serve with a booted app that no other request has, in its world.
     *
     * @template T
     * @param callable(Worker): T $serve
     * @return T
     */
    public function with(callable $serve): mixed
    {
        [$world, $worker] = array_pop($this->idle) ?? self::boot($this->basePath, $this->client);
        try {
            return $world->run(static fn (): mixed => $serve($worker));
        } finally {
            $this->idle[] = [$world, $worker];
        }
    }

    /**
     * A new world with an app booted in it.
     *
     * @return array{0: World, 1: Worker}
     */
    public static function boot(string $basePath, CairoClient $client): array
    {
        $world = new World();
        return [$world, $world->run(static function () use ($basePath, $client): Worker {
            $worker = new Worker(new ApplicationFactory($basePath), $client);
            $worker->boot([DispatchesTasks::class => new CairoTaskDispatcher()]);
            return $worker;
        })];
    }
}
