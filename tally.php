<?php

declare(strict_types=1);

use Tally\Configuration;

/**
 * Tally counts the benchmarks in tests/Benchmark against the workbench that scripts/benchmark-setup.sh builds.
 *
 * Each case runs in its own PHP process, so compiled scripts are kept in an opcache file cache, as a PHP-FPM worker
 * keeps them in shared memory. Tally runs each case natively before counting it, which fills the cache, so compiling
 * isn't counted. That only works when PHP loads the tally_hooks extension in both runs, because it changes opcache's
 * system ID, so CI loads it into `tally run` itself. The native run also writes the compiled Twig templates, and opcache
 * skips caching scripts modified within file_update_protection seconds of a request's start, so it's off: otherwise
 * whether the counted run starts within 2 seconds of the native run's writes would decide whether it caches those
 * templates, and flip the counts between runs. JIT is off because PHP doesn't use the file cache with it, and
 * setup-php turns it on in CI.
 *
 * CI compares a pull request with its base branch rather than with committed numbers, so the benchmarks have no
 * #[Expected] attributes. See .github/workflows/benchmarks.yml.
 */
return Configuration::create()
    ->withPaths([__DIR__.'/tests/Benchmark'])
    ->withIniEntries([
        'opcache.enable_cli=1',
        'opcache.file_cache='.__DIR__.'/.benchmarks/opcache',
        'opcache.jit=disable',
        'opcache.validate_timestamps=1',
        'opcache.file_update_protection=0',
        'memory_limit=1G',
        'variables_order=EGPCS',
    ])
    ->withEnvironmentVariables([
        'PATH',
        'HOME',
        'TMPDIR',
        'LANG',
        'LC_ALL',
        'PHPRC',
        'PHP_INI_SCAN_DIR',
        'CRAFT_BENCHMARK_PATH',
    ]);
