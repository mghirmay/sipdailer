<?php
/**
 * Shared bootstrap for the sinitPHONE backend (API, admin page, AGI script, CLI tools).
 * PHP 7.4 compatible (the server runs Debian 11).
 */

foreach (['Billing', 'Passwords', 'Codecs', 'Agi', 'CallRouter', 'Ami', 'SipConfig', 'Portal', 'Admin', 'Settings'] as $sinitLib) {
    require_once __DIR__ . '/' . $sinitLib . '.php';
}
unset($sinitLib);

function sinitphone_config_path()
{
    $env = getenv('SINITPHONE_CONFIG');
    return ($env !== false && $env !== '') ? $env : '/etc/sinitphone/config.php';
}

/** The config file only, without the admin's overrides (the admin page shows these as defaults). */
function sinitphone_file_config()
{
    static $file = null;
    if ($file === null) {
        $path = sinitphone_config_path();
        if (!is_readable($path)) {
            throw new RuntimeException("sinitPHONE config not readable: $path");
        }
        $file = require $path;
        if (!is_array($file)) {
            throw new RuntimeException("sinitPHONE config must return an array: $path");
        }
    }
    return $file;
}

/**
 * The config: the config file plus the settings changed in the admin page (SinitSettings, meta table).
 * If the database can't be read, the config file alone applies.
 */
function sinitphone_config($key = null)
{
    static $config = null;
    if ($config === null) {
        // Set first: sinitphone_db() below reads sinitphone_config('db').
        $config = sinitphone_file_config();
        if (isset($config['db'])) {
            try {
                $config = SinitSettings::apply($config, sinitphone_db());
            } catch (Exception $e) {
                error_log('sinitphone settings not loaded, using config file only: ' . $e->getMessage());
            }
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
