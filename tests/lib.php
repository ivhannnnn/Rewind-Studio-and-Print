<?php
// Minimal test harness, so the project needs no Composer packages.
// Each test file calls test() and ends when the process does.
error_reporting(E_ALL);
set_error_handler(function (int $no, string $msg, string $file, int $line) {
    if (error_reporting() & $no) {
        throw new ErrorException($msg, 0, $no, $file, $line);
    }
    return false;
});

$GLOBALS['failed'] = 0;

function test(string $name, callable $body): void
{
    try {
        $body();
        echo "  ok    $name\n";
    } catch (Throwable $e) {
        $GLOBALS['failed']++;
        echo "  FAIL  $name\n        {$e->getMessage()}\n";
    }
}

function same(mixed $expected, mixed $actual, string $what = 'value'): void
{
    if ($expected !== $actual) {
        throw new Exception("$what: expected " . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

register_shutdown_function(function () {
    if ($GLOBALS['failed']) {
        echo "{$GLOBALS['failed']} failed\n";
        exit(1);
    }
});
