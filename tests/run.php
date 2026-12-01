<?php

declare(strict_types=1);

// Minimal test runner without dependencies: php tests/run.php
// Each *_test.php file returns an array of test name => closure.

require dirname(__DIR__) . '/rssman/bootstrap.php';
require __DIR__ . '/helpers.php';

$failures = [];
$count = 0;
foreach (glob(__DIR__ . '/*_test.php') as $file) {
    foreach (require $file as $name => $test) {
        $count++;
        try {
            $test();
            echo '.';
        } catch (\Throwable $error) {
            echo 'F';
            $failures[] = sprintf(
                "%s :: %s\n  %s: %s\n  at %s:%d",
                basename($file),
                $name,
                get_class($error),
                $error->getMessage(),
                $error->getFile(),
                $error->getLine(),
            );
        } finally {
            removeTemporaryDirectories();
        }
    }
}

echo "\n\n";
foreach ($failures as $failure) {
    echo "FAILED $failure\n\n";
}
printf("%d passed, %d failed\n", $count - count($failures), count($failures));
exit($failures ? 1 : 0);
