<?php

declare(strict_types=1);

namespace Fixtures\Infection\Killed;

final class Calculator
{
    public function add(int $a, int $b): int
    {
        return $a + $b;
    }
}
