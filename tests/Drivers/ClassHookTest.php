<?php

declare(strict_types=1);

it('includes diagnostics for errors in class hooks', function (string $binary, array $arguments, string $filter, string $method, string $message): void {
    $native = runWith($binary, $filter, withAgent: false, extraArgs: $arguments);
    $process = runWith($binary, $filter, extraArgs: $arguments);
    $output = decodeOutput($process);

    expect($native->isSuccessful())->toBeFalse()
        ->and($process->getExitCode())->toBe($native->getExitCode())
        ->and($output['result'])->toBe('failed')
        ->and($output['errors'])->toBe(1)
        ->and($output['error_details'])->toHaveCount(1)
        ->and($output['error_details'][0]['test'])->toEndWith($filter.'::'.$method)
        ->and($output['error_details'][0]['file'])->toEndWith($filter.'.php')
        ->and($output['error_details'][0]['line'])->toBe(14)
        ->and($output['error_details'][0]['message'])->toBe($message);
})->with('runners')->with([
    'before class' => ['BeforeClassExceptionTest', 'setUpBeforeClass', 'Error inside the beforeClass hook'],
    'after class' => ['AfterClassExceptionTest', 'tearDownAfterClass', 'Error inside the afterClass hook'],
]);
