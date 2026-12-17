<?php

declare(strict_types=1);

/*
 * Dependency-free test runner, so the suite runs wherever PHP does (CI,
 * WordPress hosts, machines without Packagist access).
 *
 *   php tests/run.php            all tests
 *   php tests/run.php Decimal    tests whose file or name contains "Decimal"
 *
 * Each *Test.php file returns an array of test name => callable.
 */

require __DIR__ . '/../autoload.php';
require __DIR__ . '/Assert.php';

$filter = $argv[1] ?? '';
$passed = 0;
$failures = [];
foreach (glob(__DIR__ . '/*Test.php') as $file) {
    $tests = require $file;
    $suite = basename($file, '.php');
    foreach ($tests as $name => $test) {
        if ($filter !== '' && stripos("{$suite} {$name}", $filter) === false) {
            continue;
        }
        try {
            $test();
            $passed++;
        } catch (Throwable $e) {
            $failures[] = "{$suite} > {$name}\n    " . get_class($e) . ': ' . $e->getMessage()
                . "\n    at " . $e->getFile() . ':' . $e->getLine();
        }
    }
}
foreach ($failures as $failure) {
    fwrite(STDERR, "FAIL {$failure}\n");
}
printf("%d passed, %d failed (PHP %s)\n", $passed, count($failures), PHP_VERSION);
exit($failures === [] ? 0 : 1);
