<?php
declare(strict_types=1);

/*
 * Loads the real production code without running any of its CLI entry points.
 *
 * bin/import.php has top-level code (argument parsing, database writes), so only the part
 * before its `try {` entry point is evaluated, with ROOT pointed at a disposable directory.
 * The monitor libraries are plain function files and are required directly.
 */

require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/Support/Fixtures.php';
require __DIR__ . '/Support/MazurTestCase.php';
require __DIR__ . '/Support/TestDatabase.php';

define('MAZUR_REPO', dirname(__DIR__));
define('MAZUR_PRIVATE', MAZUR_REPO . '/server/mls/private');

$root = sys_get_temp_dir() . '/mazur-phpunit-' . bin2hex(random_bytes(6));
if (!mkdir($root, 0700)) throw new RuntimeException('Cannot create the importer fixture root');

$code = file_get_contents(MAZUR_PRIVATE . '/bin/import.php');
$entry = strpos($code, "\ntry {\n");
$rootLine = "const ROOT = __DIR__ . '/..';";
if ($code === false || $entry === false || !str_contains($code, $rootLine)) {
    throw new RuntimeException('bin/import.php layout changed; update tests/bootstrap.php');
}
eval(str_replace($rootLine, 'const ROOT = ' . var_export($root, true) . ';', substr($code, 5, $entry - 5)));

require_once MAZUR_PRIVATE . '/integration-health.php';
require_once MAZUR_PRIVATE . '/integration-alerts.php';

register_shutdown_function(static fn() => Fixtures::remove($root));
