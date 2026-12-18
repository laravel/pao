<?php

declare(strict_types=1);

$requiresCoverage = fn (): bool => ! coverageDriverAvailable();

it('outputs json for escaped mutants that fail the minimum msi', function (): void {
    $process = runInfection(['--threads=2', '--configuration', 'tests/Fixtures/Infection/escaped/infection.json5']);

    $output = decodeOutput($process);

    expect($process->getExitCode())->toBe(1)
        ->and(cleanOutput($process->getOutput()))->toStartWith('{"tool":"infection"')
        ->and($output['result'])->toBe('failed')
        ->and($output['mutants'])->toBe(2)
        ->and($output['killed'])->toBe(1)
        ->and($output['escaped'])->toBe(1)
        ->and($output['msi'])->toEqual(50)
        ->and($output['covered_msi'])->toEqual(50)
        ->and($output['min_msi_failures'])->toBe(['The minimum required MSI percentage should be 100%, but actual is 50%. Improve your tests!'])
        ->and($output['escaped_mutants'])->toHaveCount(1)
        ->and(normalizePath($output['escaped_mutants'][0]['file']))->toEndWith('tests/Fixtures/Infection/escaped/src/Calculator.php')
        ->and($output['escaped_mutants'][0]['line'])->toBe(11)
        ->and($output['escaped_mutants'][0]['mutator'])->toBe('Plus')
        ->and($output['escaped_mutants'][0]['diff'])->toContain('+        return $a - $b;')
        ->and($output)->not->toHaveKey('raw');
})->skip($requiresCoverage, 'Infection needs a code coverage driver.');

it('outputs json when every mutant is killed', function (): void {
    $process = runInfection(['--threads=2', '--configuration', 'tests/Fixtures/Infection/killed/infection.json5']);

    $output = decodeOutput($process);

    expect($process->getExitCode())->toBe(0)
        ->and($output['result'])->toBe('passed')
        ->and($output['mutants'])->toBe(2)
        ->and($output['killed'])->toBe(2)
        ->and($output['escaped'])->toBe(0)
        ->and($output['msi'])->toEqual(100)
        ->and($output)->not->toHaveKeys(['escaped_mutants', 'min_msi_failures', 'raw']);
})->skip($requiresCoverage, 'Infection needs a code coverage driver.');

it('reads and keeps a json log passed on the command line', function (): void {
    $log = dirname(__DIR__, 2).'/.phpunit.cache/infection/cli.json';
    @unlink($log);

    $output = decodeOutput(runInfection([
        '--threads=2', '--configuration', 'tests/Fixtures/Infection/escaped/infection.json5',
        '--logger-json', '../../../../.phpunit.cache/infection/cli.json',
    ]));

    expect($output['escaped'])->toBe(1)
        ->and($log)->toBeFile()
        ->and(json_decode((string) file_get_contents($log), true)['stats']['escapedCount'])->toBe(1);

    unlink($log);
})->skip($requiresCoverage, 'Infection needs a code coverage driver.');

it('still writes the json log the configuration asks for', function (): void {
    $log = dirname(__DIR__, 2).'/.phpunit.cache/infection/configured.json';
    @unlink($log);

    $output = decodeOutput(runInfection(['--threads=2', '--configuration', 'tests/Fixtures/Infection/killed/infection.logs.json5']));

    expect($output['result'])->toBe('passed')
        ->and($log)->toBeFile()
        ->and(json_decode((string) file_get_contents($log), true)['stats']['killedCount'])->toBe(2);

    unlink($log);
})->skip($requiresCoverage, 'Infection needs a code coverage driver.');

it('outputs normal infection output when no agent is detected', function (): void {
    $process = runInfection(['--threads=2', '--configuration', 'tests/Fixtures/Infection/escaped/infection.json5'], withAgent: false);

    expect($process->getOutput())->not->toContain('{"tool":"infection"')
        ->and($process->getOutput())->toContain('Infection - PHP Mutation Testing Framework')
        ->and($process->getOutput())->toContain('Escaped mutants:');
})->skip($requiresCoverage, 'Infection needs a code coverage driver.');

it('leaves commands other than run untouched', function (): void {
    $process = runInfection(['describe', 'Plus']);

    expect($process->getExitCode())->toBe(0)
        ->and($process->getOutput())->not->toContain('{"tool":"infection"')
        ->and($process->getOutput())->toContain('Replaces an addition operator');
});
