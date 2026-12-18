<?php

declare(strict_types=1);

namespace Fixtures\Infection\Escaped;

final class Calculator
{
    public function add(int $a, int $b): int
    {
        return $a + $b;
    }
}
