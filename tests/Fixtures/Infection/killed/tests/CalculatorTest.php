<?php

declare(strict_types=1);

namespace Fixtures\Infection\Killed\Tests;

use Fixtures\Infection\Killed\Calculator;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../src/Calculator.php';

final class CalculatorTest extends TestCase
{
    public function test_add(): void
    {
        $this->assertSame(5, (new Calculator)->add(2, 3));
    }
}
