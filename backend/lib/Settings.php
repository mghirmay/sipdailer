<?php
/**
 * Settings the admin can change in the admin page (tab "Settings") without editing /etc/sinitphone/config.php.
 * They are stored in the meta table as "setting.<name>" (JSON) and override the config file; a setting
 * without a stored value uses the config file's value. Only the settings listed in definitions() exist,
 * each with its own validation, so the admin page can't inject arbitrary config (e.g. db credentials).
 */
class SinitSettings
{
    private const PREFIX = 'setting.';

    /**
     * name => [type, label, help, min, max, default]. Dotted names are nested config keys (verify.number).
     * default = the value the code uses when the config file doesn't set it (same as the classes' defaults).
     */
    public static function definitions()
    {
        return [
            'allow_registration' => ['bool', 'Self-registration open',
                'New customers can create an account in the app and the portal (start credit EUR 0).', null, null, false],
            'hide_unverified_caller_id' => ['bool', 'Hide caller ID of unconfirmed numbers',
                'Customers whose phone number was not confirmed (by call, or by you on the customer page) call with the caller ID hidden, so nobody can present someone else\'s number.', null, null, true],
            'verify.number' => ['phone', 'Verification number (call)',
                'Number customers call to confirm their phone number. Empty = off: sign-up confirms the e-mail by code only.', null, null, ''],
            'verify.max_attempts' => ['int', 'Sign-up / sign-in attempts per number and hour',
                'Started verifications (e-mail codes, calls) per phone number or e-mail within an hour; per IP twice as many.', 1, 50, 5],
            'verify.ttl_seconds' => ['int', 'Code / call validity (seconds)', 'How long an e-mail code or a started call verification is valid.', 120, 3600, 600],
            'login_max_attempts' => ['int', 'Failed password logins before lock-out', 'Per username and IP within 15 minutes (per IP over all usernames: 4x).', 3, 50, 8],
            'portal_session_seconds' => ['int', 'Portal session length (seconds)', 'How long a portal sign-in by e-mail code stays valid.', 600, 604800, 43200],
            'max_concurrent_calls' => ['int', 'Parallel calls per customer', 'Each call may use the full credit, so more than 1 can overspend.', 1, 5, 1],
            'max_call_seconds' => ['int', 'Maximum call length (seconds)', 'Hard limit for one call, whatever the credit.', 60, 14400, 7200],
            'min_refill' => ['int', 'Minimum top-up (EUR)', 'Smallest amount customers can request in the portal/app.', 1, 1000, 25],
            'max_refill' => ['int', 'Maximum top-up (EUR)', 'Largest amount customers can request in the portal/app.', 1, 5000, 500],
            'support_email' => ['email', 'Support e-mail', 'Shown to customers and used as Reply-To of all e-mails.', null, null, 'synitlab@gmail.com'],
        ];
    }

    /** Value of $name in $config, or the built-in default when the config doesn't set it. */
    public static function effective(array $config, $name)
    {
        $v = self::get($config, $name);
        if ($v === null) {
            $defs = self::definitions();
            return $defs[$name][5] ?? null;
        }
        return $v;
    }

    /** Value of a (possibly dotted) setting in a config array, or null. */
    public static function get(array $config, $name)
    {
        $v = $config;
        foreach (explode('.', $name) as $k) {
            if (!is_array($v) || !array_key_exists($k, $v)) {
                return null;
            }
            $v = $v[$k];
        }
        return $v;
    }

    private static function set(array $config, $name, $value)
    {
        $keys = explode('.', $name, 2);
        if (count($keys) === 1) {
            $config[$name] = $value;
            return $config;
        }
        $sub = isset($config[$keys[0]]) && is_array($config[$keys[0]]) ? $config[$keys[0]] : [];
        $config[$keys[0]] = self::set($sub, $keys[1], $value);
        return $config;
    }

    /** Stored overrides: name => value. */
    public static function stored(PDO $db)
    {
        $out = [];
        $st = $db->prepare('SELECT k, v FROM meta WHERE k LIKE ?');
        $st->execute([self::PREFIX . '%']);
        $defs = self::definitions();
        foreach ($st as $row) {
            $name = substr($row['k'], strlen(self::PREFIX));
            if (isset($defs[$name])) {
                $out[$name] = json_decode($row['v'], true);
            }
        }
        return $out;
    }

    /** The config with the admin's overrides applied. */
    public static function apply(array $config, PDO $db)
    {
        foreach (self::stored($db) as $name => $value) {
            if ($value !== null) {
                $config = self::set($config, $name, $value);
            }
        }
        return $config;
    }

    /** Validates one value for $name; returns the normalized value or throws InvalidArgumentException. */
    public static function validate($name, $raw)
    {
        $defs = self::definitions();
        if (!isset($defs[$name])) {
            throw new InvalidArgumentException("Unknown setting $name");
        }
        $d = $defs[$name];
        $label = $d[1];
        switch ($d[0]) {
            case 'bool':
                return !empty($raw) && $raw !== '0';
            case 'int':
                $s = trim((string)$raw);
                if (!preg_match('/^\d{1,7}$/', $s) || (int)$s < $d[3] || (int)$s > $d[4]) {
                    throw new InvalidArgumentException("$label: a whole number from {$d[3]} to {$d[4]}");
                }
                return (int)$s;
            case 'phone':
                $s = trim((string)$raw);
                if ($s !== '' && !preg_match('/^\+?[0-9 ()\/-]{6,30}$/', $s)) {
                    throw new InvalidArgumentException("$label: digits, spaces and + only (e.g. +49 711 1234567)");
                }
                return $s;
            case 'email':
                return SinitPortal::validateEmail($raw, true);
        }
        throw new InvalidArgumentException("Unknown setting type for $name");
    }

    /**
     * Saves the submitted settings (all of definitions(); a missing checkbox = false). Validates everything
     * first, so either all or nothing is stored. Only values that differ from the config file are stored;
     * the others fall back to the file. Returns the names whose effective value changed.
     */
    public static function save(PDO $db, array $in, array $fileConfig, array $currentConfig)
    {
        $values = [];
        foreach (self::definitions() as $name => $d) {
            $key = str_replace('.', '__', $name);
            $values[$name] = self::validate($name, $in[$key] ?? ($d[0] === 'bool' ? '' : null));
        }
        if ($values['min_refill'] > $values['max_refill']) {
            throw new InvalidArgumentException('Minimum top-up must not be larger than the maximum');
        }
        $changed = [];
        $db->beginTransaction();
        try {
            $up = $db->prepare('INSERT INTO meta (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)');
            $del = $db->prepare('DELETE FROM meta WHERE k = ?');
            foreach ($values as $name => $value) {
                if (self::effective($currentConfig, $name) !== $value) {
                    $changed[] = $name;
                }
                if (self::effective($fileConfig, $name) === $value) {
                    $del->execute([self::PREFIX . $name]);
                } else {
                    $up->execute([self::PREFIX . $name, json_encode($value)]);
                }
            }
            $db->commit();
        } catch (Exception $e) {
            $db->rollBack();
            throw $e;
        }
        return $changed;
    }

    /** Drops all overrides: the config file applies again. */
    public static function reset(PDO $db)
    {
        $db->prepare('DELETE FROM meta WHERE k LIKE ?')->execute([self::PREFIX . '%']);
    }
}
