<?php

declare(strict_types=1);

namespace Laravel\Pao\Drivers\Concerns;

use Pest\Plugins\Parallel\Paratest\WrapperRunner;
use PHPUnit\Event\Application\Finished as ApplicationFinished;
use PHPUnit\Event\Application\FinishedSubscriber as ApplicationFinishedSubscriber;
use PHPUnit\Event\Code\TestMethod;
use PHPUnit\Event\Code\Throwable;
use PHPUnit\Event\Facade as EventFacade;
use PHPUnit\Event\Test\Errored;
use PHPUnit\Event\Test\Failed;
use PHPUnit\Event\Test\Finished;
use PHPUnit\Event\Test\FinishedSubscriber;
use PHPUnit\Event\Test\Prepared;
use PHPUnit\Event\Test\PreparedSubscriber;
use PHPUnit\Event\TestRunner\ExecutionFinished;
use PHPUnit\Event\TestRunner\ExecutionFinishedSubscriber;
use PHPUnit\Event\TestRunner\ExecutionStarted;
use PHPUnit\Event\TestRunner\ExecutionStartedSubscriber;
use PHPUnit\TestRunner\TestResult\Facade as TestResultFacade;
use PHPUnit\TestRunner\TestResult\Issues\Issue;
use PHPUnit\TestRunner\TestResult\TestResult;
use PHPUnit\TextUI\Configuration\Registry as ConfigurationRegistry;
use PHPUnit\TextUI\ShellExitCodeCalculator;

/**
 * @internal
 *
 * @codeCoverageIgnore
 */
trait TestResultParsable
{
    private const int STACK_TRACE_LIMIT = 5;

    public ?TestResult $testResult = null;

    private ?int $exitCode = null;

    private bool $awaitsExitCode = false;

    private bool $executionFinished = false;

    public function recordExitCode(int $exitCode): void
    {
        $this->exitCode = $exitCode;
    }

    public function awaitExitCode(): void
    {
        $this->awaitsExitCode = true;
    }

    protected function registerExecutionFinishedSubscriber(): void
    {
        try {
            $markFinished = function (): void {
                $this->executionFinished = true;
            };

            EventFacade::instance()->registerSubscriber(
                new readonly class($markFinished) implements ExecutionFinishedSubscriber
                {
                    /**
                     * @param  \Closure(): void  $markFinished
                     */
                    public function __construct(private \Closure $markFinished) {}

                    public function notify(ExecutionFinished $event): void
                    {
                        ($this->markFinished)();
                    }
                },
            );
        } catch (\Throwable) {
            //
        }
    }

    protected function registerApplicationFinishedSubscriber(): void
    {
        try {
            EventFacade::instance()->registerSubscriber(
                new readonly class($this->recordExitCode(...)) implements ApplicationFinishedSubscriber
                {
                    /**
                     * @param  \Closure(int): void  $recordExitCode
                     */
                    public function __construct(private \Closure $recordExitCode) {}

                    public function notify(ApplicationFinished $event): void
                    {
                        ($this->recordExitCode)($event->shellExitCode());
                    }
                },
            );

            $this->awaitExitCode();
        } catch (\Throwable) {
            //
        }
    }

    protected function startTimer(): void
    {
        try {
            EventFacade::instance()->registerSubscriber(
                new class implements ExecutionStartedSubscriber
                {
                    public function notify(ExecutionStarted $event): void
                    {
                        ProfileCollector::executionStarted();
                        ProfileCollector::startTimer($event->telemetryInfo()->time());
                    }
                },
            );
        } catch (\Throwable) {
            //
        }
    }

    protected function registerProfileSubscriber(): void
    {
        /** @var list<string> $argv */
        $argv = $_SERVER['argv'] ?? [];

        if (! in_array('--profile', $argv, true)) {
            return;
        }

        EventFacade::instance()->registerSubscribers(
            new class implements PreparedSubscriber
            {
                public function notify(Prepared $event): void
                {
                    ProfileCollector::prepared();
                }
            },
            new class implements FinishedSubscriber
            {
                public function notify(Finished $event): void
                {
                    ProfileCollector::finished($event);
                }
            },
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function parse(): ?array
    {
        $testResult = $this->resolveTestResult();

        if (! $testResult instanceof TestResult) {
            return null;
        }

        if ($this->awaitsExitCode && $this->exitCode === null && $testResult->wasSuccessful()) {
            return null;
        }

        if ($testResult->numberOfTestsRun() > 0 || ProfileCollector::hasExecutionStarted()) {
            return $this->parseTestResult($testResult);
        }

        return null;
    }

    private function resolveTestResult(): ?TestResult
    {
        if ($this->testResult instanceof TestResult) {
            return $this->testResult;
        }

        if (class_exists(WrapperRunner::class, false)
            && WrapperRunner::$result instanceof TestResult) {
            return WrapperRunner::$result;
        }

        if (! $this->executionFinished) {
            return null;
        }

        try {
            return TestResultFacade::result();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function parseTestResult(TestResult $testResult): array
    {
        $failedCount = $testResult->numberOfTestFailedEvents();
        $erroredCount = $testResult->numberOfTestErroredEvents();
        $skipped = $testResult->numberOfTestSkippedEvents() + $testResult->numberOfTestSkippedByTestSuiteSkippedEvents();
        $incomplete = $testResult->numberOfTestMarkedIncompleteEvents();
        $tests = $testResult->numberOfTestsRun();
        $assertions = $testResult->numberOfAssertions();
        $deprecations = $testResult->numberOfPhpOrUserDeprecations();
        $warnings = $testResult->numberOfWarnings();
        $notices = $testResult->numberOfNotices();
        $risky = $testResult->numberOfTestsWithTestConsideredRiskyEvents();
        $ignoredByBaseline = $testResult->numberOfIssuesIgnoredByBaseline();
        $hasNoTests = $tests === 0;

        $durationMs = ProfileCollector::durationMs();

        /** @var list<array{test: string, file: string, line: int, message: string, trace?: list<string>}> $failureDetails */
        $failureDetails = [];

        foreach ($testResult->testFailedEvents() as $event) {
            $throwable = $event->throwable();
            $message = trim($throwable->description());

            if ($event instanceof Failed) {
                $test = $event->test();
                $file = $test->file();
                $line = $test instanceof TestMethod ? $test->line() : 0;

                [$file, $line] = $this->resolveTestLocation($file, $line, $throwable);

                $failureDetails[] = $this->buildTestDetail(
                    $test instanceof TestMethod ? $test->nameWithClass() : $test->id(),
                    $file,
                    $line,
                    $message,
                    $throwable,
                );

                continue;
            }

            [$file, $line] = $this->resolveTestLocation('', 0, $throwable);

            $failureDetails[] = $this->buildTestDetail(
                $event->testClassName().'::'.$event->calledMethod()->methodName(),
                $file,
                $line,
                $message,
                $throwable,
            );
        }

        /** @var list<array{test: string, file: string, line: int, message: string, trace?: list<string>}> $errorDetails */
        $errorDetails = [];

        foreach ($testResult->testErroredEvents() as $event) {
            if ($event instanceof Errored) {
                $test = $event->test();
                $throwable = $event->throwable();
                $message = trim($throwable->message());
                $file = $test->file();
                $line = $test instanceof TestMethod ? $test->line() : 0;

                [$file, $line] = $this->resolveTestLocation($file, $line, $throwable);

                $errorDetails[] = $this->buildTestDetail(
                    $test instanceof TestMethod ? $test->nameWithClass() : $test->id(),
                    $file,
                    $line,
                    $message,
                    $throwable,
                );
            }
        }

        /** @var array<string, mixed> $result */
        $result = [
            'result' => $this->passed($testResult) ? 'passed' : 'failed',
            'tests' => $tests,
            'passed' => $tests - $failedCount - $erroredCount - $skipped,
            'assertions' => $assertions,
            'duration_ms' => $durationMs,
        ];

        if ($hasNoTests) {
            $result['raw'] = ['No tests found.'];
        }

        if ($failedCount > 0) {
            $result['failed'] = $failedCount;
            $result['failures'] = $failureDetails;
        }

        if ($erroredCount > 0) {
            $result['errors'] = $erroredCount;
            $result['error_details'] = $errorDetails;
        }

        if ($skipped > 0) {
            $result['skipped'] = $skipped;
        }

        if ($incomplete > 0) {
            $result['incomplete'] = $incomplete;
        }

        if ($deprecations > 0) {
            $result['deprecations'] = $deprecations;
            $result['deprecation_details'] = $this->extractIssueDetails(
                [...$testResult->deprecations(), ...$testResult->phpDeprecations()],
            );
        }

        if ($warnings > 0) {
            $result['warnings'] = $warnings;
            $result['warning_details'] = $this->extractIssueDetails(
                [...$testResult->warnings(), ...$testResult->phpWarnings()],
            );
        }

        if ($notices > 0) {
            $result['notices'] = $notices;
            $result['notice_details'] = $this->extractIssueDetails(
                [...$testResult->notices(), ...$testResult->phpNotices()],
            );
        }

        $phpErrors = $testResult->errors();

        if ($phpErrors !== []) {
            $result['php_errors'] = count($phpErrors);
            $result['php_error_details'] = $this->extractIssueDetails($phpErrors);
        }

        if ($risky > 0) {
            $result['risky'] = $risky;
        }

        if ($ignoredByBaseline > 0) {
            $result['ignored_by_baseline'] = $ignoredByBaseline;
        }

        $profileEntries = ProfileCollector::entries();

        if ($profileEntries !== []) {
            usort($profileEntries, fn (array $a, array $b): int => $b['duration_ms'] <=> $a['duration_ms']);
            $result['profile'] = array_slice($profileEntries, 0, 10);
        }

        return $result;
    }

    /**
     * @return array{test: string, file: string, line: int, message: string, trace?: list<string>}
     */
    private function buildTestDetail(string $test, string $file, int $line, string $message, Throwable $throwable): array
    {
        $trace = $this->stackTraceFrames($throwable);

        foreach ($trace as $frame) {
            if (str_starts_with($frame, $file.':')) {
                $line = (int) substr($frame, strlen($file) + 1);

                break;
            }
        }

        $detail = [
            'test' => $test,
            'file' => $file,
            'line' => $line,
            'message' => $message,
        ];

        if ($trace !== [] && $trace !== [$file.':'.$line]) {
            $detail['trace'] = $trace;
        }

        return $detail;
    }

    /**
     * @return list<string>
     */
    private function stackTraceFrames(Throwable $throwable): array
    {
        $frames = array_values(array_filter(
            array_map(trim(...), explode("\n", $throwable->stackTrace())),
            fn (string $frame): bool => $frame !== '',
        ));

        $frames = array_values(array_filter(
            $frames,
            fn (string $frame, int $index): bool => $index === 0 || ! $this->isVendorFrame($frame),
            ARRAY_FILTER_USE_BOTH,
        ));

        return array_slice($frames, 0, self::STACK_TRACE_LIMIT);
    }

    private function isVendorFrame(string $frame): bool
    {
        return str_contains($frame, '/vendor/') || str_contains($frame, '\\vendor\\');
    }

    private function passed(TestResult $testResult): bool
    {
        if ($this->exitCode !== null) {
            return $this->exitCode === 0;
        }

        try {
            return (new ShellExitCodeCalculator)->calculate(ConfigurationRegistry::get(), $testResult) === 0;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @param  list<Issue>  $issues
     * @return list<array{file: string, line: int, message: string}>
     */
    private function extractIssueDetails(array $issues): array
    {
        $details = [];

        foreach ($issues as $issue) {
            $details[] = [
                'file' => $issue->file(),
                'line' => $issue->line(),
                'message' => $issue->description(),
            ];
        }

        return $details;
    }

    /**
     * @return array{string, int}
     */
    private function resolveTestLocation(string $file, int $line, Throwable $throwable): array
    {
        $isReal = $line > 0 && ! str_contains($file, "eval()'d code");

        if ($isReal) {
            return [$file, $line];
        }

        $text = $throwable->description()."\n".$throwable->stackTrace();

        if (preg_match('/\bat\s+(.+\.php):(\d+)/', $text, $matches) === 1) {
            return [$matches[1], (int) $matches[2]];
        }

        if (preg_match('#([\w/\\\\._-]+\.php):(\d+)#', $throwable->stackTrace(), $matches) === 1) {
            return [$matches[1], (int) $matches[2]];
        }

        return [$file, $line];
    }
}
