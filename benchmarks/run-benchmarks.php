#!/usr/bin/env php
<?php

require_once __DIR__ . '/../vendor/autoload.php';

use bcmath_compat\Benchmarks\BenchmarkRunner;

// Parse command line arguments
$options = getopt('f:o:h', ['format:', 'output:', 'without-gmp', 'help']);

if (isset($options['h']) || isset($options['help'])) {
    showHelp();
    exit(0);
}

$format = $options['f'] ?? $options['format'] ?? null;
$output = $options['o'] ?? $options['output'] ?? null;
$withoutGmp = isset($options['without-gmp']);

// Create and run benchmark
try {
    $benchmark = new BenchmarkRunner($withoutGmp);
} catch (\Exception $e) {
    echo "Error: " . $e->getMessage() . "\n";
    exit(1);
}
$benchmark->run();

// Export results if requested
if ($format !== null) {
    try {
        $results = $benchmark->exportResults($format);

        if ($output !== null) {
            file_put_contents($output, $results);
            echo "\nResults exported to: $output\n";
        } else {
            echo "\n" . $results . "\n";
        }
    } catch (\InvalidArgumentException $e) {
        echo "Error: " . $e->getMessage() . "\n";
        exit(1);
    }
}

function showHelp(): void
{
    echo <<<HELP
BCMath Performance Benchmark Tool

Usage: php benchmarks/run-benchmarks.php [OPTIONS]

Options:
  -f, --format FORMAT   Export results in specified format (json, csv, markdown)
  -o, --output FILE     Save results to file (instead of stdout)
  --without-gmp         Compute without ext-gmp even when it is loaded, to measure
                        an environment without ext-gmp.
  -h, --help           Show this help message

Examples:
  # Run benchmark with console output only
  php benchmarks/run-benchmarks.php

  # Export results as JSON
  php benchmarks/run-benchmarks.php -f json -o results.json

  # Export results as Markdown
  php benchmarks/run-benchmarks.php -f markdown -o BENCHMARK.md

  # Export results as CSV
  php benchmarks/run-benchmarks.php -f csv -o results.csv

  # Measure without ext-gmp, as on a system without it
  php benchmarks/run-benchmarks.php --without-gmp

HELP;
}