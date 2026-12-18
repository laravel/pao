<p align="center">
    <img src="./art/logo.png" alt="PAO" width="300">
    <p align="center">
        <a href="https://github.com/laravel/pao/actions"><img alt="GitHub Workflow Status (main)" src="https://github.com/laravel/pao/actions/workflows/tests.yml/badge.svg"></a>
        <a href="https://packagist.org/packages/laravel/pao"><img alt="Total Downloads" src="https://img.shields.io/packagist/dt/laravel/pao"></a>
        <a href="https://packagist.org/packages/laravel/pao"><img alt="Latest Version" src="https://img.shields.io/packagist/v/laravel/pao"></a>
        <a href="https://packagist.org/packages/laravel/pao"><img alt="License" src="https://img.shields.io/packagist/l/laravel/pao"></a>
    </p>
</p>

## Introduction

**Laravel PAO** is agent-optimized output for PHP tools. It works with any PHP project — **Laravel**, **Symfony**, **Laminas**, **vanilla PHP**, or anything else that uses **PHPUnit**, **Pest**, **Paratest**, **PHPStan**, **Rector**, **Infection**, or **Laravel Artisan**.

It detects when your tools are running inside an AI agent — **Claude Code**, **Cursor**, **Devin**, **Gemini CLI**, and others — and replaces the verbose, human-readable output with compact, super minimal, structured JSON. For Laravel Artisan commands, it strips ANSI colors, box-drawing characters, and excess whitespace. Zero config — just install and it works.

## Installation

> **Requires [PHP 8.3+](https://php.net/releases/)** — Works with **PHPUnit 12-13**, **Pest 4-5**, **Paratest**, **PHPStan**, **Rector**, **Infection**, and **Laravel 12+**.

```bash
composer require laravel/pao --dev
```

That's it. PAO hooks into PHPUnit, Pest, Paratest, PHPStan, Rector, and Infection automatically through Composer's autoloader. For Laravel projects, a service provider is auto-discovered to clean Artisan command output.

> **PAO only activates when it detects an AI agent** (Claude Code, Cursor, Devin, Gemini CLI, etc.). When you or your team run tools directly in the terminal, the output is completely unchanged — same colors, same formatting, same experience. Zero impact on human workflows.

### Docker & Other Containers

PAO detects agents through environment variables, so when your tools run inside a container (Docker, Sail, DDEV, etc.), forward them in:

```yaml
# compose.yaml
services:
    app:
        environment:
            - AI_AGENT
            - CLAUDECODE
            - CURSOR_AGENT
```

Or per command:

```bash
docker compose exec -e AI_AGENT -e CLAUDECODE app vendor/bin/pest
```

If forwarding isn't an option, set `PAO_FORCE=true` on the commands your agent runs to activate PAO without detection.

## Before & After

Your test suite with **1,000 tests** goes from this:

```
PHPUnit 12.5.14 by Sebastian Bergmann and contributors.

.............................................................   61 / 1002 (  6%)
.............................................................  122 / 1002 ( 12%)
...
..........................                                    1002 / 1002 (100%)

Time: 00:00.321, Memory: 46.50 MB

OK (1002 tests, 1002 assertions)
```

To this:

```json
{
  "tool": "phpunit",
  "result": "passed",
  "tests": 1002,
  "passed": 1002,
  "duration_ms": 321
}
```

That's up to **99.8% fewer AI tokens**. The output is **constant-size** regardless of how many tests you have — and when tests fail, it includes file paths, line numbers, and failure messages.

Extra output from Pest plugins like `--coverage` or `--profile` is captured, cleaned of ANSI codes and decorations, and included as a `raw` array in the JSON:

```json
{
  "tool": "pest",
  "result": "passed",
  "tests": 1002,
  "passed": 1002,
  "duration_ms": 1520,
  "raw": [
    "Http/Controllers/Controller 100.0%",
    "Models/User 0.0%",
    "Total: 33.3 %"
  ]
}
```

### Laravel Artisan

When installed in a Laravel 12+ application, PAO automatically cleans Artisan command output in agent environments — stripping ANSI colors, box-drawing characters, dot separators, and excess whitespace:

```
# Before (without PAO) — 2,111 characters
  Environment ................................................................
  Application Name ................................................... Laravel
  Laravel Version ..................................................... 13.3.0
  PHP Version .......................................................... 8.5.4
  Debug Mode ......................................................... ENABLED

# After (with PAO) — 535 characters
 Environment ..
 Application Name .. Laravel
 Laravel Version .. 13.3.0
 PHP Version .. 8.5.4
 Debug Mode .. ENABLED
```

Up to **75% fewer tokens** on commands like `about`, `db:show`, and `migrate:status` — same information, no decoration.

### PHPStan

PHPStan output is also converted to structured JSON:

```json
{
  "tool": "phpstan",
  "result": "failed",
  "errors": 2,
  "error_details": {
    "/app/Http/Controllers/Controller.php": [
      {
        "line": 9,
        "message": "Method Controller::index() should return int but returns string.",
        "identifier": "return.type"
      },
      {
        "line": 14,
        "message": "Call to an undefined method Controller::doesNotExist().",
        "identifier": "method.notFound"
      }
    ]
  }
}
```

### Rector

Rector is automatically run with its native JSON output format:

```json
{
  "tool": "rector",
  "result": "failed",
  "totals": {
    "changed_files": 1,
    "errors": 0
  },
  "file_diffs": [
    {
      "file": "app/Models/User.php",
      "diff": "--- Original\n+++ New\n@@ ...",
      "applied_rectors": [
        "Rector\\Php54\\Rector\\Array_\\LongArrayToShortArrayRector"
      ]
    }
  ],
  "changed_files": [
    "app/Models/User.php"
  ]
}
```

### Infection

Infection's mutation run is summarised from its own JSON log, with the diff of every mutant your tests let through. `result` is `failed` when the run misses its `minMsi` or `minCoveredMsi`:

```json
{
  "tool": "infection",
  "result": "failed",
  "mutants": 2,
  "killed": 1,
  "escaped": 1,
  "msi": 50,
  "covered_msi": 50,
  "mutation_code_coverage": 100,
  "duration_ms": 700,
  "min_msi_failures": [
    "The minimum required MSI percentage should be 100%, but actual is 50%. Improve your tests!"
  ],
  "escaped_mutants": [
    {
      "file": "/app/src/Calculator.php",
      "line": 11,
      "mutator": "Plus",
      "diff": "@@ @@\n-        return $a + $b;\n+        return $a - $b;"
    }
  ]
}
```

The PHPUnit runs Infection starts for each mutant keep their normal output, because Infection reads it to tell killed mutants from escaped ones.

## Contributing

Thank you for considering contributing to Laravel! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

Please review [our security policy](https://github.com/laravel/pao/security/policy) on how to report security vulnerabilities.

## License

The Laravel PAO is open-sourced software licensed under the [MIT license](LICENSE.md).
