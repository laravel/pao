<?php

declare(strict_types=1);

use Pest\Contracts\Plugins\ObservesExitCode;
use Symfony\Component\Process\Process;

it('matches the exit status with and without strict outcome policies', function (string $binary, array $arguments, string $filter, string $flag, bool $strict): void {
    $extraArgs = $strict ? [...$arguments, $flag] : $arguments;
    $native = runWith($binary, $filter, withAgent: false, extraArgs: $extraArgs);
    $process = runWith($binary, $filter, extraArgs: $extraArgs);

    expect($native->getExitCode())->toBe($strict ? 1 : 0)
        ->and($process->getExitCode())->toBe($native->getExitCode())
        ->and(decodeOutput($process)['result'])->toBe($strict ? 'failed' : 'passed');
})->with('runners')->with([
    'warning' => ['WarningTest', '--fail-on-warning'],
    'notice' => ['NoticeTest', '--fail-on-notice'],
    'deprecation' => ['DeprecationTest', '--fail-on-deprecation'],
    'skipped' => ['SkippedTest', '--fail-on-skipped'],
    'incomplete' => ['IncompleteTest', '--fail-on-incomplete'],
    'risky' => ['RiskyTest', '--fail-on-risky'],
])->with([
    'default' => [false],
    'strict' => [true],
]);

it('matches the exit status when no test matches the filter', function (string $binary, array $arguments, bool $allowEmpty): void {
    $extraArgs = $allowEmpty ? [...$arguments, '--do-not-fail-on-empty-test-suite'] : $arguments;
    $native = runWith($binary, 'NoTestMatchesThisFilter', withAgent: false, extraArgs: $extraArgs);
    $process = runWith($binary, 'NoTestMatchesThisFilter', extraArgs: $extraArgs);

    expect($native->getExitCode())->toBe($allowEmpty ? 0 : 1)
        ->and($process->getExitCode())->toBe($native->getExitCode())
        ->and(decodeOutput($process)['result'])->toBe($allowEmpty ? 'passed' : 'failed');
})->with('runners')->with([
    'default' => [false],
    'allowed' => [true],
]);

it('matches the exit status when PHPUnit reports a warning of its own', function (string $binary, array $arguments): void {
    $environment = ['PAO_TRIGGER_PHPUNIT_WARNING' => '1'];
    $native = runWith($binary, 'ProviderArgumentsTest', withAgent: false, extraArgs: $arguments, extraEnv: $environment);
    $process = runWith($binary, 'ProviderArgumentsTest', extraArgs: $arguments, extraEnv: $environment);

    expect($native->getExitCode())->toBe(1)
        ->and($process->getExitCode())->toBe(1)
        ->and(decodeOutput($process)['result'])->toBe('failed');
})->with('runners');

it('matches the exit status after Pest coverage policies', function (array $arguments, string $policy, int $threshold): void {
    $extraArgs = [...$arguments, '--coverage', '--coverage-filter', 'src', $policy.'='.$threshold];
    $native = runWith('pest', 'PassingTest', withAgent: false, extraArgs: $extraArgs, extraEnv: ['PARATEST' => false]);
    $process = runWith('pest', 'PassingTest', extraArgs: $extraArgs, extraEnv: ['PARATEST' => false]);
    $output = decodeOutput($process);

    expect(cleanOutput($native->getOutput()))->toContain('Total: 0.0 %')
        ->and($native->getExitCode())->toBe($threshold === 0 ? 0 : 1)
        ->and($process->getExitCode())->toBe($native->getExitCode())
        ->and($output['result'])->toBe($threshold === 0 ? 'passed' : 'failed')
        ->and($output['tests'])->toBe(2)
        ->and($output['passed'])->toBe(2);
})->with([
    'pest' => [[]],
    'pest parallel' => [['--parallel', '--processes=2']],
])->with(['--min', '--exactly'])->with([0, 100])
    ->skip(fn (): bool => ! interface_exists(ObservesExitCode::class), 'Requires Pest >= 5.4.0.')
    ->skip(fn (): bool => ! extension_loaded('pcov') && ! extension_loaded('xdebug'), 'Requires a code coverage driver.');

it('reports the result when Pest does not load the plugin', function (string $filter, int $exitCode, string $result): void {
    $root = dirname(__DIR__, 2);
    $directory = sys_get_temp_dir().'/pao-without-plugin-'.getmypid();
    $prepend = $directory.'/prepend.php';

    @mkdir($directory.'/bin', recursive: true);

    /** @var list<string> $plugins */
    $plugins = json_decode((string) file_get_contents($root.'/vendor/pest-plugins.json'), associative: true);

    file_put_contents($directory.'/pest-plugins.json', json_encode(array_values(array_filter(
        $plugins,
        fn (string $plugin): bool => ! str_starts_with($plugin, 'Laravel\\Pao\\'),
    ))));
    file_put_contents($prepend, '<?php $GLOBALS[\'_composer_bin_dir\'] = '.var_export($directory.'/bin', true).';');

    try {
        $process = new Process(
            command: [PHP_BINARY, '-d', 'auto_prepend_file='.$prepend, 'vendor/pestphp/pest/bin/pest', '--configuration', 'tests/Fixtures/phpunit.xml', '--filter', $filter],
            cwd: $root,
            env: buildAgentEnvironment(),
        );

        $process->run();

        expect($process->getExitCode())->toBe($exitCode)
            ->and(decodeOutput($process)['result'])->toBe($result);
    } finally {
        @unlink($prepend);
        @unlink($directory.'/pest-plugins.json');
        @rmdir($directory.'/bin');
        @rmdir($directory);
    }
})->with([
    'passing' => ['PassingTest', 0, 'passed'],
    'failing' => ['FailingTest', 1, 'failed'],
]);

it('keeps the collected failures when ParaTest aborts while completing the run', function (): void {
    $process = runWith('paratest', 'FailingTest', extraArgs: ['--processes=2', '--testdox-text', 'tests/Fixtures/FailingTest.php/testdox.txt']);
    $output = decodeOutput($process);

    expect($process->isSuccessful())->toBeFalse()
        ->and($output['result'])->toBe('failed')
        ->and($output['failed'])->toBe(1);
});

it('does not report success when ParaTest aborts while completing the run', function (): void {
    $process = runWith('paratest', 'PassingTest', extraArgs: ['--processes=2', '--testdox-text', 'tests/Fixtures/PassingTest.php/testdox.txt']);

    expect($process->isSuccessful())->toBeFalse()
        ->and($process->getOutput())->not->toContain('"tool"');
});
