<?php
/**
 * Tests without WordPress: the shared logic against fakes, then the EDD adapter against stand-ins for the EDD and
 * WordPress functions it calls, with its claims table on in-memory SQLite. Run: php tests/run.php
 */

error_reporting(E_ALL);
set_error_handler(function ($no, $str, $file, $line) { throw new ErrorException($str, 0, $no, $file, $line); });

define('ABSPATH', __DIR__ . '/');

$lib = __DIR__ . '/../stegopay-edd/includes/';
foreach (['core/Money', 'core/Client', 'core/Store', 'core/Logic', 'EddStore'] as $f) {
    require $lib . $f . '.php';
}

require __DIR__ . '/core_tests.php';
require __DIR__ . '/adapter_tests.php';

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
