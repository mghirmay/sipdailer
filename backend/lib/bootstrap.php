<?php
/**
 * Shared bootstrap for the sinitPHONE backend (API, admin page, AGI script, CLI tools).
 * PHP 7.4 compatible (the server runs Debian 11).
 */

foreach (['Billing', 'Passwords', 'Codecs', 'Agi', 'CallRouter', 'Ami', 'SipConfig', 'Portal', 'Admin'] as $sinitLib) {
    require_once __DIR__ . '/' . $sinitLib . '.php';
}
unset($sinitLib);

function sinitphone_config_path()
{
    $env = getenv('SINITPHONE_CONFIG');
    return ($env !== false && $env !== '') ? $env : '/etc/sinitphone/config.php';
}

function sinitphone_config($key = null)
{
    static $config = null;
    if ($config === null) {
        $path = sinitphone_config_path();
        if (!is_readable($path)) {
            throw new RuntimeException("sinitPHONE config not readable: $path");
        }
        $config = require $path;
        if (!is_array($config)) {
            throw new RuntimeException("sinitPHONE config must return an array: $path");
        }
    }
    if ($key === null) {
        return $config;
    }
    return array_key_exists($key, $config) ? $config[$key] : null;
}

/** @return PDO */
function sinitphone_db($which = 'db')
{
    static $pdos = [];
    if (!isset($pdos[$which])) {
        $c = sinitphone_config($which);
        if (!is_array($c)) {
            throw new RuntimeException("Missing '$which' database settings in config");
        }
        $pdos[$which] = new PDO($c['dsn'], $c['user'], $c['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }
    return $pdos[$which];
}
