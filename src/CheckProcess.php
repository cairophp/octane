<?php

declare(strict_types=1);

namespace Cairo\Octane;

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Runs the fiber check (FiberCheck) with the cairo binary, in a process of
 * its own, and reads what it found.
 */
final class CheckProcess
{
    /**
     * @param list<string> $urls paths to GET on each app
     * @return list<array{step: string, message: string, file: string, line: int}> empty: the app can run in fiber mode
     */
    public static function run(string $binary, array $urls = []): array
    {
        $process = new Process([$binary, 'php', dirname(__DIR__) . '/bin/cairo-check.php'], base_path(), [
            'APP_ENV' => app()->environment(),
            'APP_BASE_PATH' => base_path(),
            'LARAVEL_OCTANE' => 1,
            'CAIRO_OCTANE_CHECK_URLS' => json_encode(array_values($urls)),
        ], null, 120);
        $process->run();
        // Its result is the last line that begins "cairo-check:"; an app that
        // fails may print a page about its error after it.
        if (preg_match_all('/^cairo-check:(.+)$/m', $process->getOutput(), $lines) > 0) {
            $found = json_decode(end($lines[1]), true);
            if (is_array($found) && is_array($found['problems'] ?? null)) {
                return $found['problems'];
            }
        }
        $said = trim($process->getErrorOutput() . "\n" . $process->getOutput());
        return [[
            'step' => 'running the check',
            'message' => $said !== '' ? mb_strimwidth($said, 0, 2000, '...') : 'cairo php ended with status ' . $process->getExitCode(),
            'file' => '',
            'line' => 0,
        ]];
    }

    /** The cairo binary: the option, the config, CAIRO_BINARY, PATH or the project root. */
    public static function binary(?string $option): string
    {
        $binary = $option ?: config('octane.cairo.binary') ?: ($_ENV['CAIRO_BINARY'] ?? null)
            ?: (new ExecutableFinder())->find('cairo', null, [base_path()]);
        if (!is_string($binary) || !is_executable($binary)) {
            throw new \RuntimeException('The cairo binary was not found: put it on PATH or in the project root, or pass --binary.');
        }
        return $binary;
    }
}
