<?php

declare(strict_types=1);

namespace Laravel\Pao\Drivers\Pest;

use Laravel\Pao\Execution;
use Pest\Contracts\Plugins\HandlesArguments;
use Pest\Contracts\Plugins\ObservesExitCode as PestObservesExitCode;

/**
 * @internal
 *
 * @codeCoverageIgnore
 */
final class Plugin implements HandlesArguments, ObservesExitCode
{
    public function __construct()
    {
        //
    }

    /**
     * @param  array<int, string>  $arguments
     * @return array<int, string>
     */
    public function handleArguments(array $arguments): array
    {
        if (! Execution::running()) {
            return $arguments;
        }

        if (interface_exists(PestObservesExitCode::class)) {
            $this->driver()?->awaitExitCode();
        }

        if (! in_array('--no-output', $arguments, true)) {
            $arguments[] = '--no-output';
        }

        if (! in_array('--no-progress', $arguments, true)) {
            $arguments[] = '--no-progress';
        }

        return $arguments;
    }

    public function observeExitCode(int $exitCode): void
    {
        $this->driver()?->recordExitCode($exitCode);
    }

    private function driver(): ?Starter
    {
        $driver = Execution::running() ? Execution::current()->driver : null;

        return $driver instanceof Starter ? $driver : null;
    }
}
