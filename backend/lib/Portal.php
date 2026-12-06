<?php
/**
 * Customer-facing logic shared by the API (webAPI/api.php) and the admin page: login with rate limiting,
 * account/call data in the JSON shape the Android app and the portal already expect (MagnusBilling's field
 * names), and refill requests.
 */
class SinitPortal
{
    private const REGISTER_ATTEMPT_USER = '__register__';

    /** @var PDO */ private $db;
    private $cfg;

    public function __construct(PDO $db, array $config)
    {
        $this->db = $db;
        $this->cfg = $config + [
            'default_country_code' => '49',
            'login_max_attempts' => 8,
            'login_window_seconds' => 900,
            'register_max_attempts' => 5,
            'register_window_seconds' => 3600,
            'allow_registration' => false,
            'min_refill' => 25,
            'max_refill' => 500,
        ];
    }

    private function rateLimitKey($username)
    {
        $norm = SinitBilling::normalizeNumber($username, $this->cfg['default_country_code']);
        return $norm !== null ? $norm : trim((string)$username);
    }

    /** True if this username/IP has used up its failed attempts. */
    public function isLockedOut($username, $ip)
    {
        $window = (int)$this->cfg['login_window_seconds'];
        $this->db->prepare('DELETE FROM login_attempts WHERE username <> ? AND created_at < NOW() - INTERVAL ? SECOND')
            ->execute([self::REGISTER_ATTEMPT_USER, $window]);
        $st = $this->db->prepare('SELECT
              SUM(username = ? AND ip = ?) AS user_ip,
              SUM(ip = ?) AS ip_total
            FROM login_attempts WHERE username <> ? AND created_at >= NOW() - INTERVAL ? SECOND');
        $st->execute([(string)$username, (string)$ip, (string)$ip, self::REGISTER_ATTEMPT_USER, $window]);
        $r = $st->fetch();
        $max = (int)$this->cfg['login_max_attempts'];
        // Per IP over all usernames a few times more, so one address can't walk through the phone numbers.
        return (int)$r['user_ip'] >= $max || (int)$r['ip_total'] >= $max * 4;
    }

    /**
     * Returns the user row, or null for wrong credentials / inactive user.
     * Throws SinitTooManyAttempts when rate-limited. Rehashes legacy (MD5) hashes on success.
     */
    public function authenticate($username, $password, $ip, $requireAdmin = false)
    {
        $username = trim((string)$username);
        $password = (string)$password;
        if ($username === '' || $password === '') {
            return null;
        }
        $limitKey = $this->rateLimitKey($username);
        if ($this->isLockedOut($limitKey, $ip)) {
            throw new SinitTooManyAttempts('Too many failed logins, try again later');
        }
        $norm = SinitBilling::normalizeNumber($username, $this->cfg['default_country_code']);
        $st = $this->db->prepare('SELECT * FROM users WHERE username = ? OR (? IS NOT NULL AND username = ?) OR (email <> \'\' AND email = ?)
            ORDER BY username = ? DESC LIMIT 1');
        $st->execute([$username, $norm, $norm, $username, $username]);
        $user = $st->fetch();
        if (!$user || !(int)$user['active'] || !SinitPasswords::verify($password, $user['password_hash'])
            || ($requireAdmin && !(int)$user['is_admin'])) {
            if (!$user) {
                // Same work as a real check, so response times don't reveal which usernames exist.
                password_verify($password, '$2y$12$OViyioRbM22yXjiVAD87EetPn0MKe0zGqBeZeWk/TUy3uwB3vBVne');
            }
            $this->db->prepare('INSERT INTO login_attempts (username, ip) VALUES (?, ?)')->execute([$limitKey, (string)$ip]);
            return null;
        }
        $this->db->prepare('DELETE FROM login_attempts WHERE username = ? AND ip = ?')->execute([$limitKey, (string)$ip]);
        if (SinitPasswords::needsRehash($user['password_hash'])) {
            $hash = SinitPasswords::hash($password);
            $this->db->prepare('UPDATE users SET password_hash = ?, password_source = \'local\' WHERE id = ?')->execute([$hash, $user['id']]);
            $user['password_hash'] = $hash;
            $user['password_source'] = 'local';
        }
        return $user;
    }

    public function sipAccount($userId)
    {
        $st = $this->db->prepare('SELECT * FROM sip_accounts WHERE user_id = ? ORDER BY active DESC, id LIMIT 1');
        $st->execute([(int)$userId]);
        return $st->fetch() ?: null;
    }

    /**
     * The "data" object of login/user_info. $peerStatus: result of SinitAmi::sipPeer() or null.
     */
    public function userData(array $user, $peerStatus = null)
    {
        $sip = $this->sipAccount($user['id']);
        $name = $sip ? $sip['name'] : $user['username'];
        return [
            'firstname' => $user['firstname'],
            'lastname' => $user['lastname'],
            'email' => $user['email'],
            'credit' => SinitBilling::fromUnits(SinitBilling::toUnits($user['credit'])),
            'accountcode' => $user['username'],
            'sip-username' => $name,
            'sip-password' => $sip ? $sip['secret'] : '',
            'auth-name' => $name,
            'useragent' => $peerStatus ? $peerStatus['useragent'] : '',
            'latency' => $peerStatus ? $peerStatus['latency'] : '0',
            'sip-status' => ($peerStatus && $peerStatus['registered']) ? 'Registered' : 'Offline',
            'callerid' => $sip && $sip['callerid'] !== '' ? $sip['callerid'] : trim($user['firstname'] . ' ' . $user['lastname']),
        ];
    }

    /** Recent calls in MagnusBilling's field names (starttime, calledstation, sessiontime, sessionbill). */
    public function calls($userId, $limit = 20)
    {
        $st = $this->db->prepare('SELECT id, started_at, called_number, destination, seconds, cost, hangup_cause, sip_name
            FROM calls WHERE user_id = ? ORDER BY started_at DESC, id DESC LIMIT ' . max(1, min(200, (int)$limit)));
        $st->execute([(int)$userId]);
        $out = [];
        foreach ($st as $c) {
            $out[] = [
                'id' => (int)$c['id'],
                'starttime' => $c['started_at'],
                'calledstation' => $c['called_number'],
                'destination' => $c['destination'],
                'sessiontime' => (int)$c['seconds'],
                'sessionbill' => $c['cost'],
                'terminatecause' => $c['hangup_cause'],
                'src' => $c['sip_name'],
            ];
        }
        return $out;
    }

    /** Records a pending PayPal refill; the admin confirms it once the money has arrived. Returns the refill id. */
    public function requestRefill($userId, $amount, $method = 'PayPal')
    {
        $amount = filter_var($amount, FILTER_VALIDATE_FLOAT);
        if ($amount === false || $amount < $this->cfg['min_refill'] || $amount > $this->cfg['max_refill']) {
            throw new InvalidArgumentException('Minimum refill is ' . $this->cfg['min_refill'] . ' Euro');
        }
        // One open request per customer and amount is enough (double-clicks, retries).
        $st = $this->db->prepare('SELECT id FROM refills WHERE user_id = ? AND status = \'pending\' AND amount = ?
            AND created_at > NOW() - INTERVAL 1 DAY');
        $st->execute([(int)$userId, SinitBilling::fromUnits(SinitBilling::toUnits($amount))]);
        $existing = $st->fetchColumn();
        if ($existing) {
            return (int)$existing;
        }
        $this->db->prepare('INSERT INTO refills (user_id, amount, note, method, status) VALUES (?, ?, ?, ?, \'pending\')')
            ->execute([(int)$userId, SinitBilling::fromUnits(SinitBilling::toUnits($amount)), 'Requested by customer', substr((string)$method, 0, 40)]);
        return (int)$this->db->lastInsertId();
    }

    /**
     * Self-registration from the app (behind allow_registration). Starts with EUR 0 credit and is
     * rate-limited per IP. Creates both the customer row and an active SIP account with the same secret
     * (LoginActivity reuses the portal password for SIP registration).
     */
    public function register(array $in, $ip)
    {
        if (empty($this->cfg['allow_registration'])) {
            throw new InvalidArgumentException('Registration is not available. Please contact support.');
        }
        $window = (int)$this->cfg['register_window_seconds'];
        $this->db->prepare('DELETE FROM login_attempts WHERE username = ? AND created_at < NOW() - INTERVAL ? SECOND')
            ->execute([self::REGISTER_ATTEMPT_USER, $window]);
        $st = $this->db->prepare('SELECT COUNT(*) FROM login_attempts WHERE username = ? AND ip = ? AND created_at >= NOW() - INTERVAL ? SECOND');
        $st->execute([self::REGISTER_ATTEMPT_USER, (string)$ip, $window]);
        if ((int)$st->fetchColumn() >= (int)$this->cfg['register_max_attempts']) {
            throw new SinitTooManyAttempts('Too many registration attempts, try again later');
        }
        $this->db->prepare('INSERT INTO login_attempts (username, ip) VALUES (?, ?)')
            ->execute([self::REGISTER_ATTEMPT_USER, (string)$ip]);

        $username = SinitBilling::normalizeNumber($in['username'] ?? '', $this->cfg['default_country_code']);
        if ($username === null || strlen($username) > 64) {
            throw new InvalidArgumentException('Please enter a valid phone number (e.g. 491781234567)');
        }
        $password = (string)($in['password'] ?? '');
        if (strlen($password) < 8 || strlen($password) > 80 || preg_match('/[\s;\[\]:@\/]/', $password)) {
            throw new InvalidArgumentException('Password: 8-80 characters, no spaces or ; [ ] : @ /');
        }
        $clean = static function ($v, $max, $what) {
            $v = trim((string)$v);
            if (strlen($v) > $max || preg_match('/[\x00-\x1f]/', $v)) {
                throw new InvalidArgumentException("Invalid $what");
            }
            return $v;
        };
        $firstname = $clean($in['firstname'] ?? '', 100, 'first name');
        $lastname = $clean($in['lastname'] ?? '', 100, 'last name');
        $email = $clean($in['email'] ?? '', 190, 'e-mail');
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Invalid e-mail');
        }
        $callerid = trim($firstname . ' ' . $lastname);
        if ($callerid === '') {
            $callerid = $username;
        }
        SinitSipConfig::value($callerid, 'caller ID');

        $this->db->beginTransaction();
        try {
            $dupeUser = $this->db->prepare('SELECT id FROM users WHERE username = ? OR (? <> \'\' AND email = ?)');
            $dupeUser->execute([$username, $email, $email]);
            if ($dupeUser->fetchColumn()) {
                throw new InvalidArgumentException('Username or e-mail already exists');
            }
            $dupeSip = $this->db->prepare('SELECT id FROM sip_accounts WHERE name = ?');
            $dupeSip->execute([$username]);
            if ($dupeSip->fetchColumn()) {
                throw new InvalidArgumentException('Username already exists');
            }
            $this->db->prepare('INSERT INTO users (username, firstname, lastname, email, credit, active, is_admin, password_hash, password_source)
                VALUES (?, ?, ?, ?, 0, 1, 0, ?, \'local\')')
                ->execute([$username, $firstname, $lastname, $email, SinitPasswords::hash($password)]);
            $userId = (int)$this->db->lastInsertId();
            $this->db->prepare('INSERT INTO sip_accounts (user_id, name, secret, callerid, codecs, active)
                VALUES (?, ?, ?, ?, \'gsm,alaw,ulaw\', 1)')
                ->execute([$userId, $username, $password, $callerid]);
            $this->db->commit();
        } catch (Exception $e) {
            $this->db->rollBack();
            throw $e;
        }
        $row = $this->db->prepare('SELECT * FROM users WHERE id = ?');
        $row->execute([$userId]);
        return $row->fetch();
    }
}

class SinitTooManyAttempts extends RuntimeException
{
}
