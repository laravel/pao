<?php

declare(strict_types=1);

namespace Fixtures\Infection\Escaped\Tests;

use Fixtures\Infection\Escaped\Calculator;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../src/Calculator.php';

final class CalculatorTest extends TestCase
{
    public function test_add(): void
    {
        $this->assertIsInt((new Calculator)->add(2, 3));
    }
}
