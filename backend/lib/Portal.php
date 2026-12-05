<?php
/**
 * Customer-facing logic shared by the API (webAPI/api.php) and the admin page: login with rate limiting,
 * account/call data in the JSON shape the Android app and the portal already expect (MagnusBilling's field
 * names), and refill requests.
 */
class SinitPortal
{
    /** @var PDO */ private $db;
    private $cfg;

    public function __construct(PDO $db, array $config)
    {
        $this->db = $db;
        $this->cfg = $config + ['login_max_attempts' => 8, 'login_window_seconds' => 900, 'min_refill' => 25, 'max_refill' => 500];
    }

    /** True if this username/IP has used up its failed attempts. */
    public function isLockedOut($username, $ip)
    {
        $window = (int)$this->cfg['login_window_seconds'];
        $this->db->prepare('DELETE FROM login_attempts WHERE created_at < NOW() - INTERVAL ? SECOND')->execute([$window]);
        $st = $this->db->prepare('SELECT
              SUM(username = ? AND ip = ?) AS user_ip,
              SUM(ip = ?) AS ip_total
            FROM login_attempts WHERE created_at >= NOW() - INTERVAL ? SECOND');
        $st->execute([(string)$username, (string)$ip, (string)$ip, $window]);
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
        if ($this->isLockedOut($username, $ip)) {
            throw new SinitTooManyAttempts('Too many failed logins, try again later');
        }
        $st = $this->db->prepare('SELECT * FROM users WHERE username = ? OR (email <> \'\' AND email = ?) ORDER BY username = ? DESC LIMIT 1');
        $st->execute([$username, $username, $username]);
        $user = $st->fetch();
        if (!$user || !(int)$user['active'] || !SinitPasswords::verify($password, $user['password_hash'])
            || ($requireAdmin && !(int)$user['is_admin'])) {
            if (!$user) {
                // Same work as a real check, so response times don't reveal which usernames exist.
                password_verify($password, '$2y$12$OViyioRbM22yXjiVAD87EetPn0MKe0zGqBeZeWk/TUy3uwB3vBVne');
            }
            $this->db->prepare('INSERT INTO login_attempts (username, ip) VALUES (?, ?)')->execute([$username, (string)$ip]);
            return null;
        }
        $this->db->prepare('DELETE FROM login_attempts WHERE username = ? AND ip = ?')->execute([$username, (string)$ip]);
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
}

class SinitTooManyAttempts extends RuntimeException
{
}
