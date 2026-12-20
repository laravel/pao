<?php

declare(strict_types=1);

it('reports the result that matches the exit code', function (string $binary, array $runnerArgs, string $filter, array $args, array $env, int $exitCode): void {
    $process = runWith($binary, $filter, extraArgs: [...$runnerArgs, ...$args], extraEnv: $env);

    expect($process->getExitCode())->toBe($exitCode)
        ->and(decodeOutput($process)['result'])->toBe($exitCode === 0 ? 'passed' : 'failed');
})->with([
    'phpunit' => ['phpunit', []],
    'paratest' => ['paratest', []],
    'pest' => ['pest', []],
    'pest --parallel' => ['pest', ['--parallel']],
])->with([
    'phpunit warning' => ['ProviderArgumentsTest', [], ['PAO_TRIGGER_PHPUNIT_WARNING' => '1'], 1],
    'phpunit warning, --do-not-fail-on-phpunit-warning' => ['ProviderArgumentsTest', ['--do-not-fail-on-phpunit-warning'], ['PAO_TRIGGER_PHPUNIT_WARNING' => '1'], 0],
    'risky' => ['RiskyTest', [], [], 0],
    'risky, --fail-on-risky' => ['RiskyTest', ['--fail-on-risky'], [], 1],
    'skipped, --fail-on-skipped' => ['SkippedTest', ['--fail-on-skipped'], [], 1],
    'deprecation, --fail-on-deprecation' => ['DeprecationTest', ['--fail-on-deprecation'], [], 1],
    'no tests' => ['NoSuchTestAnywhere', [], [], 1],
    'no tests, --do-not-fail-on-empty-test-suite' => ['NoSuchTestAnywhere', ['--do-not-fail-on-empty-test-suite'], [], 0],
]);
