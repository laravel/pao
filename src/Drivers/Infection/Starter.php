<?php

declare(strict_types=1);

namespace Laravel\Pao\Drivers\Infection;

use Laravel\Pao\Drivers\Starter as BaseStarter;
use Laravel\Pao\OutputCleaner;
use Laravel\Pao\UserFilters\CaptureFilter;
use Laravel\Pao\UserFilters\StderrCaptureFilter;

/**
 * @internal
 *
 * @codeCoverageIgnore
 */
final class Starter extends BaseStarter
{
    private const string LOG_ENV = 'PAO_INFECTION_LOG';

    private const int DETAIL_LIMIT = 30;

    private const array NON_RUN_COMMANDS = [
        'completion', 'configure', 'describe', 'help', 'list', 'make:mutator', 'initial-test:run',
    ];

    private const array CONFIG_FILES = [
        'infection.json5', 'infection.json', 'infection.json5.dist', 'infection.json.dist',
    ];

    private ?string $logPath = null;

    private bool $ownsLog = false;

    private float $startedAt = 0.0;

    public function name(): string
    {
        return 'infection';
    }

    public function start(): void
    {
        /** @var array<int, string> $argv */
        $argv = $_SERVER['argv'];

        if (! $this->shouldTransform($argv)) {
            return;
        }

        $this->startedAt = microtime(true);

        $this->logPath = $this->optionValue($argv, 'logger-json');

        if ($this->logPath !== null) {
            $this->logPath = $this->relativeToConfig($this->logPath, $this->configFile());
        } else {
            $this->logPath = tempnam(sys_get_temp_dir(), 'pao-infection-') ?: null;

            if ($this->logPath === null) {
                return;
            }

            $argv = $this->addOption($argv, '--logger-json='.$this->logPath);
            $_SERVER['argv'] = $argv;
            $GLOBALS['argv'] = $argv;

            $_SERVER[self::LOG_ENV] = $this->logPath;
            putenv(self::LOG_ENV.'='.$this->logPath);
        }

        $this->ownsLog = $this->logPath === ($_SERVER[self::LOG_ENV] ?? getenv(self::LOG_ENV));

        if (! in_array('--no-progress', $argv, true)) {
            $argv = $this->addOption($argv, '--no-progress');
            $_SERVER['argv'] = $argv;
            $GLOBALS['argv'] = $argv;
        }

        $this->captureStderr();
        $this->silenceStdout();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function parse(): ?array
    {
        if ($this->logPath === null) {
            return null;
        }

        $stdout = trim(CaptureFilter::output());
        $stderr = trim(StderrCaptureFilter::output());

        CaptureFilter::reset();
        StderrCaptureFilter::reset();

        if ($stdout === '' && $stderr === '') {
            if ($this->ownsLog && is_file($this->logPath)) {
                @unlink($this->logPath);
            }

            return null;
        }

        $report = $this->readReport();

        if ($this->ownsLog && is_file($this->logPath)) {
            $this->keepConfiguredJsonLog();

            @unlink($this->logPath);
        }

        $errors = $this->lines($stderr);

        if ($report === null) {
            $lines = [...$errors, ...$this->lines($stdout)];

            return $lines === [] ? null : ['result' => 'failed', 'raw' => $lines];
        }

        return $this->summarise($report, $errors, $this->lines($stdout));
    }

    /**
     * @param  array<string, mixed>  $report
     * @param  list<string>  $errors
     * @param  list<string>  $output
     * @return array<string, mixed>
     */
    private function summarise(array $report, array $errors, array $output): array
    {
        /** @var array<string, int|float> $stats */
        $stats = is_array($report['stats'] ?? null) ? $report['stats'] : [];

        $stat = static fn (string $key): int => (int) ($stats[$key] ?? 0);

        $text = (string) preg_replace('/\s+/', ' ', implode(' ', [...$output, ...$errors]));
        preg_match_all('/The minimum required (?:Covered Code )?MSI percentage should be .+?Improve your tests!/', $text, $matches);
        $minMsiFailures = $matches[0];

        $result = [
            'result' => $minMsiFailures === [] ? 'passed' : 'failed',
            'mutants' => $stat('totalMutantsCount'),
            'killed' => $stat('killedCount') + $stat('killedByStaticAnalysisCount'),
            'escaped' => $stat('escapedCount'),
        ];

        foreach ([
            'uncovered' => 'notCoveredCount',
            'timed_out' => 'timeOutCount',
            'errors' => 'errorCount',
            'syntax_errors' => 'syntaxErrorCount',
            'skipped' => 'skippedCount',
            'ignored' => 'ignoredCount',
        ] as $name => $key) {
            if ($stat($key) > 0) {
                $result[$name] = $stat($key);
            }
        }

        $result += [
            'msi' => $this->percentage($stats['msi'] ?? 0),
            'covered_msi' => $this->percentage($stats['coveredCodeMsi'] ?? 0),
            'mutation_code_coverage' => $this->percentage($stats['mutationCodeCoverage'] ?? 0),
            'duration_ms' => (int) round((microtime(true) - $this->startedAt) * 1000),
        ];

        if ($minMsiFailures !== []) {
            $result['min_msi_failures'] = $minMsiFailures;
        }

        $truncated = false;

        foreach ([
            'escaped_mutants' => ['escaped', false],
            'timed_out_mutants' => ['timeouted', false],
            'errored_mutants' => ['errored', true],
            'syntax_error_mutants' => ['syntaxErrors', true],
            'uncovered_mutants' => ['uncovered', false],
        ] as $name => [$key, $withOutput]) {
            $mutants = is_array($report[$key] ?? null) ? array_values($report[$key]) : [];

            if ($mutants === []) {
                continue;
            }

            if (! $this->isVerbose() && count($mutants) > self::DETAIL_LIMIT) {
                $mutants = array_slice($mutants, 0, self::DETAIL_LIMIT);
                $truncated = true;
            }

            $result[$name] = array_map(fn (mixed $mutant): array => $this->mutant($mutant, $withOutput), $mutants);
        }

        if ($truncated) {
            $result['truncated'] = true;
            $result['hint'] = 'Pass -v to see every mutant.';
        }

        if ($minMsiFailures === [] && $errors !== []) {
            $result['raw'] = $errors;
        }

        return $result;
    }

    /**
     * @return array{file: string, line: int, mutator: string, diff: string, output?: string}
     */
    private function mutant(mixed $mutant, bool $withOutput): array
    {
        $mutant = is_array($mutant) ? $mutant : [];
        $mutator = is_array($mutant['mutator'] ?? null) ? $mutant['mutator'] : [];

        $detail = [
            'file' => is_string($mutator['originalFilePath'] ?? null) ? $mutator['originalFilePath'] : '',
            'line' => is_int($mutator['originalStartLine'] ?? null) ? $mutator['originalStartLine'] : 0,
            'mutator' => is_string($mutator['mutatorName'] ?? null) ? $mutator['mutatorName'] : '',
            'diff' => is_string($mutant['diff'] ?? null) ? trim($mutant['diff']) : '',
        ];

        $output = is_string($mutant['processOutput'] ?? null) ? trim(OutputCleaner::clean($mutant['processOutput'])) : '';

        if ($withOutput && $output !== '') {
            $detail['output'] = $output;
        }

        return $detail;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readReport(): ?array
    {
        if ($this->logPath === null || ! is_file($this->logPath)) {
            return null;
        }

        clearstatcache(true, $this->logPath);

        if (! $this->ownsLog && filemtime($this->logPath) < (int) floor($this->startedAt)) {
            return null;
        }

        $contents = file_get_contents($this->logPath);

        if ($contents === false || trim($contents) === '') {
            return null;
        }

        /** @var array<string, mixed>|null $report */
        $report = json_decode($contents, associative: true);

        return is_array($report) && is_array($report['stats'] ?? null) ? $report : null;
    }

    private function keepConfiguredJsonLog(): void
    {
        $config = $this->configFile();

        if ($config === null || ! function_exists('json5_decode') || $this->logPath === null) {
            return;
        }

        $contents = file_get_contents($config);

        try {
            $decoded = $contents === false ? null : json5_decode($contents, true);
        } catch (\Throwable) {
            return;
        }

        $path = is_array($decoded) && is_array($decoded['logs'] ?? null) ? ($decoded['logs']['json'] ?? null) : null;

        if (! is_string($path) || $path === '') {
            return;
        }

        $path = $this->relativeToConfig($path, $config);

        if (! is_dir(dirname($path))) {
            @mkdir(dirname($path), 0777, true);
        }

        @copy($this->logPath, $path);
    }

    private function relativeToConfig(string $path, ?string $config): string
    {
        if (str_starts_with($path, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1) {
            return $path;
        }

        return dirname($config ?? (getcwd() ?: '.').DIRECTORY_SEPARATOR.'.').DIRECTORY_SEPARATOR.$path;
    }

    private function configFile(): ?string
    {
        /** @var array<int, string> $argv */
        $argv = $_SERVER['argv'] ?? [];

        $configured = $this->optionValue($argv, 'configuration', 'c');

        if ($configured !== null) {
            return is_file($configured) ? $configured : null;
        }

        $cwd = getcwd() ?: '.';

        foreach (self::CONFIG_FILES as $file) {
            if (is_file($cwd.DIRECTORY_SEPARATOR.$file)) {
                return $cwd.DIRECTORY_SEPARATOR.$file;
            }
        }

        return null;
    }

    /**
     * @param  array<int, string>  $argv
     */
    private function shouldTransform(array $argv): bool
    {
        $command = $this->commandName($argv);

        if ($command === null || $command === 'run') {
            return true;
        }

        return ! in_array($command, self::NON_RUN_COMMANDS, true)
            && ! preg_match('/^(config|debug|git):/', $command);
    }

    /**
     * @param  array<int, string>  $argv
     */
    private function optionValue(array $argv, string $long, ?string $short = null): ?string
    {
        foreach ($argv as $index => $arg) {
            if ($arg === '--') {
                break;
            }

            if (str_starts_with($arg, "--{$long}=")) {
                return substr($arg, strlen($long) + 3);
            }

            if ($arg === "--{$long}" || ($short !== null && $arg === "-{$short}")) {
                return $argv[$index + 1] ?? null;
            }

            if ($short !== null && str_starts_with($arg, "-{$short}") && ! str_starts_with($arg, '--')) {
                return ltrim(substr($arg, 2), '=');
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function lines(string $output): array
    {
        $lines = array_map(trim(...), explode("\n", OutputCleaner::clean($output)));

        return array_values(array_filter($lines, static fn (string $line): bool => $line !== ''));
    }

    private function percentage(int|float $value): float
    {
        return round((float) $value, 2);
    }

    private function isVerbose(): bool
    {
        /** @var array<int, string> $argv */
        $argv = $_SERVER['argv'] ?? [];

        return array_intersect($argv, ['-v', '-vv', '-vvv', '--verbose']) !== [];
    }
}
