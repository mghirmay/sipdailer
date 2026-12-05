<?php
/**
 * Minimal test runner (no Composer/PHPUnit needed on the server or a dev machine):
 *   php tests/run.php                 unit tests only
 *   SINITPHONE_TEST_DSN='mysql:host=127.0.0.1;port=3306' SINITPHONE_TEST_USER=root SINITPHONE_TEST_PASS=… \
 *     php tests/run.php               also the database tests (they create/drop the databases
 *                                     sp_test_sinitphone and sp_test_mbilling — never point this at production)
 *   php tests/run.php Billing         only files matching "Billing"
 */
require_once __DIR__ . '/lib.php';

$filter = $argv[1] ?? '';
foreach (glob(__DIR__ . '/*Test.php') as $file) {
    if ($filter === '' || stripos(basename($file), $filter) !== false) {
        require_once $file;
    }
}
$failed = 0; $passed = 0; $skipped = 0;
foreach (get_defined_functions()['user'] as $fn) {
    if (strpos($fn, 'test_') !== 0) continue;
    try {
        $fn();
        $passed++;
        echo "  ok    $fn\n";
    } catch (SkipTest $e) {
        $skipped++;
        echo "  skip  $fn ({$e->getMessage()})\n";
    } catch (Throwable $e) {
        $failed++;
        echo "  FAIL  $fn: {$e->getMessage()}\n        at " . $e->getFile() . ':' . $e->getLine() . "\n";
    }
}
echo "\n$passed passed, $failed failed, $skipped skipped\n";
exit($failed ? 1 : 0);
