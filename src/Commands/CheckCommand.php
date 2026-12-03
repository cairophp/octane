<?php

declare(strict_types=1);

namespace Cairo\Octane\Commands;

use Cairo\Octane\CheckProcess;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'cairo:check')]
final class CheckCommand extends Command
{
    /** @var string */
    protected $signature = 'cairo:check
                    {--url=* : A path to GET on each app, such as /health (repeat it for more)}
                    {--binary= : The path to the cairo binary}';

    /** @var string */
    protected $description = 'Check that this app can run in Cairo\'s fiber mode';

    public function handle(): int
    {
        $problems = CheckProcess::run(CheckProcess::binary($this->option('binary')), (array) $this->option('url'));
        if ($problems === []) {
            $this->components->info('This app can run in fiber mode: two apps booted on one thread, loaded their routes'
                . ($this->option('url') ? ' and answered the URLs' : '') . '.');
            return self::SUCCESS;
        }
        $this->components->error('This app cannot run in fiber mode yet. It runs in isolated mode.');
        foreach ($problems as $problem) {
            $this->components->twoColumnDetail($problem['step'], $problem['file'] !== '' ? "{$problem['file']}:{$problem['line']}" : '');
            $this->line('  ' . $problem['message']);
        }
        $this->newLine();
        $this->line('  Fiber mode boots several apps on one PHP thread. Each has its own static properties, but an');
        $this->line('  included file, a function and a constant are the thread\'s. Code that includes or defines one');
        $this->line('  again because a static property said it had not must ask PHP instead: require_once,');
        $this->line('  function_exists(), defined().');
        return self::FAILURE;
    }
}
