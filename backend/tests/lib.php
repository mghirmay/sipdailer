<?php
require_once __DIR__ . '/../lib/bootstrap.php';

class SkipTest extends Exception {}

function assert_eq($expected, $actual, $msg = '')
{
    if ($expected !== $actual) {
        throw new Exception(($msg ? "$msg: " : '') . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function assert_true($cond, $msg = 'assertion failed')
{
    if (!$cond) throw new Exception($msg);
}

function db_pdo($db = null)
{
    $dsn = getenv('SINITPHONE_TEST_DSN');
    if (!$dsn) throw new SkipTest('SINITPHONE_TEST_DSN not set');
    $pdo = new PDO($dsn . ($db ? ";dbname=$db" : '') . ';charset=utf8mb4', getenv('SINITPHONE_TEST_USER') ?: 'root',
        getenv('SINITPHONE_TEST_PASS') ?: '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    return $pdo;
}

function run_sql_file(PDO $pdo, $file)
{
    $sql = preg_replace('/--[^\n]*/', '', file_get_contents($file));
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
        $pdo->exec($stmt);
    }
}

/** Fresh sp_test_mbilling (fixture) + sp_test_sinitphone (schema). Returns [src, dst]. */
function fresh_test_dbs()
{
    $root = db_pdo();
    foreach (['sp_test_mbilling', 'sp_test_sinitphone'] as $db) {
        $root->exec("DROP DATABASE IF EXISTS $db");
        $root->exec("CREATE DATABASE $db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    }
    $src = db_pdo('sp_test_mbilling');
    run_sql_file($src, __DIR__ . '/fixtures/mbilling-fixture.sql');
    $dst = db_pdo('sp_test_sinitphone');
    run_sql_file($dst, __DIR__ . '/../sql/schema.sql');
    return [$src, $dst];
}
