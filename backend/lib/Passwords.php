<?php
/**
 * Customer password handling.
 *
 * MagnusBilling stores customer passwords in plain text, but the admin (root) as SHA1 hex (its web UI sends
 * SHA1(password)); the old portal also accepted MD5. The migration hashes plain-text passwords with
 * password_hash() right away; values that look like an MD5 or SHA1 digest are kept as "md5:<hex>" /
 * "sha1:<hex>" (they could also be plain passwords of that shape, so both readings are accepted) and are
 * replaced by a password_hash() at the next successful login.
 */
class SinitPasswords
{
    const MD5_PREFIX = 'md5:';
    const SHA1_PREFIX = 'sha1:';

    /** Converts a MagnusBilling password column value to what we store in users.password_hash. */
    public static function fromMagnus($stored)
    {
        $stored = (string)$stored;
        if ($stored === '') {
            return '';
        }
        if (preg_match('/^[0-9a-fA-F]{32}$/', $stored)) {
            return self::MD5_PREFIX . strtolower($stored);
        }
        if (preg_match('/^[0-9a-fA-F]{40}$/', $stored)) {
            return self::SHA1_PREFIX . strtolower($stored);
        }
        return password_hash($stored, PASSWORD_DEFAULT);
    }

    /** True if $hash (users.password_hash) was produced by fromMagnus($magnusStored), i.e. nothing changed. */
    public static function verifyMagnusUnchanged($hash, $magnusStored)
    {
        $magnusStored = (string)$magnusStored;
        $hash = (string)$hash;
        if ($magnusStored === '' || $hash === '') {
            return $magnusStored === $hash;
        }
        if (preg_match('/^[0-9a-fA-F]{32}$/', $magnusStored)) {
            return $hash === self::MD5_PREFIX . strtolower($magnusStored);
        }
        if (preg_match('/^[0-9a-fA-F]{40}$/', $magnusStored)) {
            return $hash === self::SHA1_PREFIX . strtolower($magnusStored);
        }
        return !self::isLegacy($hash) && password_verify($magnusStored, $hash);
    }

    public static function verify($password, $hash)
    {
        $password = (string)$password;
        $hash = (string)$hash;
        if ($password === '' || $hash === '') {
            return false;
        }
        if (strpos($hash, self::MD5_PREFIX) === 0) {
            $digest = substr($hash, strlen(self::MD5_PREFIX));
            return hash_equals($digest, md5($password)) || hash_equals($digest, strtolower($password));
        }
        if (strpos($hash, self::SHA1_PREFIX) === 0) {
            $digest = substr($hash, strlen(self::SHA1_PREFIX));
            return hash_equals($digest, sha1($password)) || hash_equals($digest, strtolower($password));
        }
        return password_verify($password, $hash);
    }

    public static function needsRehash($hash)
    {
        $hash = (string)$hash;
        return self::isLegacy($hash) || password_needs_rehash($hash, PASSWORD_DEFAULT);
    }

    private static function isLegacy($hash)
    {
        return strpos($hash, self::MD5_PREFIX) === 0 || strpos($hash, self::SHA1_PREFIX) === 0;
    }

    public static function hash($password)
    {
        return password_hash((string)$password, PASSWORD_DEFAULT);
    }
}
