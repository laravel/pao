<?php

declare(strict_types=1);

namespace Laravel\Pao\Drivers\Pest;

use Pest\Contracts\Plugins\ObservesExitCode as PestObservesExitCode;

if (interface_exists(PestObservesExitCode::class)) {
    /**
     * @internal
     */
    interface ObservesExitCode extends PestObservesExitCode {}
} else {
    /**
     * @internal
     */
    interface ObservesExitCode
    {
        public function observeExitCode(int $exitCode): void;
    }
}
