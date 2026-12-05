<?php
/**
 * Customer password handling.
 *
 * MagnusBilling stored passwords either in plain text or as an MD5 hex digest, and the old portal accepted
 * both. The migration hashes plain-text passwords with password_hash() right away; values that look like an
 * MD5 digest are kept as "md5:<digest>" (they could also be a 32-hex-char plain password, so both readings
 * are accepted) and replaced by a password_hash() at the customer's next successful login.
 */
class SinitPasswords
{
    const MD5_PREFIX = 'md5:';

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
        return strpos($hash, self::MD5_PREFIX) !== 0 && password_verify($magnusStored, $hash);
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
        return password_verify($password, $hash);
    }

    public static function needsRehash($hash)
    {
        $hash = (string)$hash;
        return strpos($hash, self::MD5_PREFIX) === 0 || password_needs_rehash($hash, PASSWORD_DEFAULT);
    }

    public static function hash($password)
    {
        return password_hash((string)$password, PASSWORD_DEFAULT);
    }
}
