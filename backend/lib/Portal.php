<?php
/**
 * Customer-facing logic shared by the API (webAPI/api.php) and the admin page: login with rate limiting,
 * account/call data in the JSON shape the Android app and the portal already expect (MagnusBilling's field
 * names), and refill requests.
 */
class SinitPortal
{
    private const VERIFY_ATTEMPT_USER = '__verify__';
    private const CODE_ATTEMPT_USER = '__code__';
    private const CODE_MAX_GUESSES = 5;

    /** @var PDO */ private $db;
    private $cfg;

    public function __construct(PDO $db, array $config)
    {
        $this->db = $db;
        $this->cfg = $config + [
            'default_country_code' => '49',
            'login_max_attempts' => 8,
            'login_window_seconds' => 900,
            'allow_registration' => false,
            'min_refill' => 25,
            'max_refill' => 500,
            'mail_from' => 'sinitPHONE <synitlab@gmail.com>',
            'support_email' => 'synitlab@gmail.com',
            'portal_url' => 'https://synitlabs.de/webAPI/login.php',
            'verify' => [],
            'portal_session_seconds' => 43200,
        ];
        $this->cfg['verify'] = (array)$this->cfg['verify'] + [
            'number' => '',             // number customers call to confirm their phone number ('' = off)
            'trunk' => 'sipgate',       // chan_sip peer the verification calls arrive on
            'ttl_seconds' => 600,       // how long a started verification (call or e-mail code) is valid
            'max_attempts' => 5,        // verifications started per IP and per phone number/e-mail ...
            'window_seconds' => 3600,   // ... within this window
        ];
    }

    public static function validateEmail($email, $required = true)
    {
        $email = trim((string)$email);
        if ($email === '') {
            if ($required) {
                throw new InvalidArgumentException('Please enter a valid e-mail address');
            }
            return '';
        }
        if (strlen($email) > 190 || preg_match('/[\x00-\x1f]/', $email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Please enter a valid e-mail address');
        }
        return $email;
    }

    private function rateLimitKey($username)
    {
        $norm = SinitBilling::normalizeNumber($username, $this->cfg['default_country_code']);
        return $norm !== null ? $norm : trim((string)$username);
    }

    /** Records an attempt for an internal action bucket and throws when the window limit is reached. */
    private function consumeRateLimit($bucket, $ip, $max, $window, $message)
    {
        $this->db->prepare('DELETE FROM login_attempts WHERE username = ? AND created_at < NOW() - INTERVAL ? SECOND')
            ->execute([$bucket, (int)$window]);
        $st = $this->db->prepare('SELECT COUNT(*) FROM login_attempts WHERE username = ? AND ip = ? AND created_at >= NOW() - INTERVAL ? SECOND');
        $st->execute([$bucket, (string)$ip, (int)$window]);
        if ((int)$st->fetchColumn() >= (int)$max) {
            throw new SinitTooManyAttempts($message);
        }
        $this->db->prepare('INSERT INTO login_attempts (username, ip) VALUES (?, ?)')
            ->execute([$bucket, (string)$ip]);
    }

    /** True if this username/IP has used up its failed attempts. */
    public function isLockedOut($username, $ip)
    {
        $window = (int)$this->cfg['login_window_seconds'];
        $this->db->prepare('DELETE FROM login_attempts WHERE LEFT(username, 2) <> \'__\' AND created_at < NOW() - INTERVAL ? SECOND')
            ->execute([$window]);
        $st = $this->db->prepare('SELECT
              SUM(username = ? AND ip = ?) AS user_ip,
              SUM(ip = ?) AS ip_total
            FROM login_attempts WHERE LEFT(username, 2) <> \'__\' AND created_at >= NOW() - INTERVAL ? SECOND');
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
        $limitKey = $this->rateLimitKey($username);
        if ($this->isLockedOut($limitKey, $ip)) {
            throw new SinitTooManyAttempts('Too many failed logins, try again later');
        }
        $norm = SinitBilling::normalizeNumber($username, $this->cfg['default_country_code']);
        $st = $this->db->prepare('SELECT * FROM users WHERE username = ? OR (? IS NOT NULL AND username = ?) OR (email <> \'\' AND LOWER(email) = LOWER(?))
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

    /** What the app/portal can offer: call verification needs a configured verification number. */
    public function verifyMethods()
    {
        $number = trim((string)$this->cfg['verify']['number']);
        return [
            'call' => $number !== '',
            'verify_number' => $number,
            'email' => true,
            'registration' => !empty($this->cfg['allow_registration']),
        ];
    }

    private static function cleanName($v, $max, $what)
    {
        $v = trim((string)$v);
        if (strlen($v) > $max || preg_match('/[\x00-\x1f;\[\]]/', $v)) {
            throw new InvalidArgumentException("Invalid $what");
        }
        return $v;
    }

    private static function tokenHash($token)
    {
        return hash('sha256', (string)$token);
    }

    /** Random SIP secret, also the app's API password; only the app (and Asterisk) ever see it. */
    public static function newSecret()
    {
        return bin2hex(random_bytes(12));
    }

    public static function maskEmail($email)
    {
        $parts = explode('@', (string)$email, 2);
        if (count($parts) !== 2) {
            return '';
        }
        $local = $parts[0];
        $shown = strlen($local) <= 2 ? substr($local, 0, 1) : substr($local, 0, 2);
        return $shown . str_repeat('*', max(1, strlen($local) - strlen($shown))) . '@' . $parts[1];
    }

    private function findUserForLogin($identifier)
    {
        $identifier = trim((string)$identifier);
        if ($identifier === '') {
            return null;
        }
        $norm = SinitBilling::normalizeNumber($identifier, $this->cfg['default_country_code']);
        $st = $this->db->prepare('SELECT * FROM users WHERE username = ? OR (? IS NOT NULL AND username = ?)
            OR (email <> \'\' AND LOWER(email) = LOWER(?)) ORDER BY username = ? DESC LIMIT 1');
        $st->execute([$identifier, $norm, $norm, $identifier, $identifier]);
        return $st->fetch() ?: null;
    }

    /**
     * Starts a phone-number (call) or e-mail (code) verification, for a new account or to sign in to an
     * existing one. No passwords: after verification the app gets a fresh random SIP secret, the portal a session.
     *
     * $in: username (phone number; for sign-in also the e-mail), method (call|email), client (app|portal),
     *      and for a new account email (required), firstname, lastname.
     * Returns token (keep it secret, it is needed to finish), purpose (register|login), method,
     * verify_number (call), email_hint (email), expires_in.
     */
    public function startVerification(array $in, $ip)
    {
        $method = (string)($in['method'] ?? 'call');
        $client = (string)($in['client'] ?? 'app');
        if (!in_array($method, ['call', 'email'], true) || !in_array($client, ['app', 'portal'], true)) {
            throw new InvalidArgumentException('Invalid verification request');
        }
        $methods = $this->verifyMethods();
        if ($method === 'call' && !$methods['call']) {
            throw new InvalidArgumentException('Verification by call is not available, please use e-mail.');
        }
        $support = $this->cfg['support_email'];
        $identifier = trim((string)($in['username'] ?? ''));
        $user = $this->findUserForLogin($identifier);
        $norm = SinitBilling::normalizeNumber($identifier, $this->cfg['default_country_code']);
        $v = $this->cfg['verify'];

        $this->consumeRateLimit(self::VERIFY_ATTEMPT_USER, $ip, $v['max_attempts'] * 2, $v['window_seconds'],
            'Too many attempts, please try again later.');
        $this->consumeRateLimit(self::VERIFY_ATTEMPT_USER . ':' . sha1(strtolower($user ? $user['username'] : ($norm ?? $identifier))),
            'any', $v['max_attempts'], $v['window_seconds'], "Too many attempts for this number, please try again later or write to $support.");

        $email = '';
        $firstname = '';
        $lastname = '';
        if ($user) {
            if (!(int)$user['active']) {
                throw new InvalidArgumentException("This account is disabled. Please write an e-mail to $support.");
            }
            $purpose = 'login';
            if ($method === 'call' && ($norm === null || $user['username'] !== $norm)) {
                throw new InvalidArgumentException('Please enter your phone number to verify by call, or use e-mail.');
            }
            if ($method === 'email' && trim((string)$user['email']) === '') {
                throw new InvalidArgumentException("There is no e-mail address on this account. Please verify by call or write an e-mail to $support.");
            }
            $username = $user['username'];
            $email = $user['email'];
        } else {
            if (!$methods['registration']) {
                throw new InvalidArgumentException("Unknown number. Registration is not available, please write an e-mail to $support.");
            }
            if ($norm === null || strlen($norm) > 64) {
                throw new InvalidArgumentException('Please enter a valid phone number (e.g. 491781234567)');
            }
            // New accounts confirm the phone number by call whenever that is set up.
            if ($method === 'email' && $methods['call']) {
                throw new InvalidArgumentException('Please confirm your phone number by call.');
            }
            $purpose = 'register';
            $username = $norm;
            $email = self::validateEmail($in['email'] ?? '', true);
            $dupe = $this->db->prepare('SELECT id FROM users WHERE email <> \'\' AND LOWER(email) = LOWER(?)');
            $dupe->execute([$email]);
            if ($dupe->fetchColumn()) {
                throw new InvalidArgumentException("This e-mail address is already used by another account. Please sign in or write to $support.");
            }
            $firstname = self::cleanName($in['firstname'] ?? '', 100, 'first name');
            $lastname = self::cleanName($in['lastname'] ?? '', 100, 'last name');
        }

        $token = bin2hex(random_bytes(16));
        $code = $method === 'email' ? sprintf('%06d', random_int(0, 999999)) : '';
        $ttl = max(60, (int)$v['ttl_seconds']);
        $this->db->prepare('DELETE FROM verifications WHERE expires_at < NOW() - INTERVAL 1 DAY')->execute();
        $this->db->prepare('INSERT INTO verifications (token_hash, client, method, purpose, username, user_id, email,
              firstname, lastname, code_hash, expires_at, ip)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL ? SECOND), ?)')
            ->execute([self::tokenHash($token), $client, $method, $purpose, $username, $user ? (int)$user['id'] : null,
                $email, $firstname, $lastname, $code !== '' ? SinitPasswords::hash($code) : '', $ttl, substr((string)$ip, 0, 45)]);
        $id = (int)$this->db->lastInsertId();

        if ($method === 'email') {
            $mail = $this->buildCodeEmail($firstname !== '' ? $firstname : ($user['firstname'] ?? ''), $username, $code, $ttl);
            if (!$this->sendMail($email, $mail['subject'], $mail['body'])) {
                $this->db->prepare('DELETE FROM verifications WHERE id = ?')->execute([$id]);
                throw new SinitMailFailed("Could not send the e-mail. Please try again later or write to $support.");
            }
        }
        return [
            'token' => $token,
            'purpose' => $purpose,
            'method' => $method,
            'verify_number' => $method === 'call' ? $methods['verify_number'] : '',
            'email_hint' => $method === 'email' ? self::maskEmail($email) : '',
            'expires_in' => $ttl,
        ];
    }

    /**
     * Called by the AGI when someone calls the verification number. Confirms the open call verification for
     * that caller ID. Only when exactly one is open, so a second (attacker's) verification for the same number
     * never gets confirmed by the owner's call. Returns verified | none | ambiguous | invalid.
     */
    public function confirmCallVerification($callerNumber)
    {
        $norm = SinitBilling::normalizeNumber((string)$callerNumber, $this->cfg['default_country_code']);
        if ($norm === null) {
            return 'invalid';
        }
        $st = $this->db->prepare('SELECT id FROM verifications WHERE method = \'call\' AND username = ?
            AND verified_at IS NULL AND expires_at > NOW() LIMIT 2');
        $st->execute([$norm]);
        $ids = $st->fetchAll(PDO::FETCH_COLUMN);
        if (count($ids) === 0) {
            return 'none';
        }
        if (count($ids) > 1) {
            return 'ambiguous';
        }
        $this->db->prepare('UPDATE verifications SET verified_at = NOW() WHERE id = ?')->execute([(int)$ids[0]]);
        return 'verified';
    }

    /**
     * Finishes a verification (the app polls this while the customer calls). Returns
     *   ['status' => 'pending'] while waiting for the call / when no code was given, or
     *   ['status' => 'verified', 'purpose', 'user', 'session' (portal), 'sip_changed' (bool)].
     * The token is single use: on success the verification is deleted.
     */
    public function finishVerification($token, $code, $ip)
    {
        $support = $this->cfg['support_email'];
        $st = $this->db->prepare('SELECT *, (expires_at > NOW()) AS valid_time FROM verifications WHERE token_hash = ?');
        $st->execute([self::tokenHash($token)]);
        $ver = $st->fetch();
        if (!$ver || !(int)$ver['valid_time']) {
            throw new InvalidArgumentException('This verification has expired. Please start again.');
        }
        if ($ver['method'] === 'email') {
            $code = trim((string)$code);
            if ($code === '') {
                return ['status' => 'pending'];
            }
            $this->consumeRateLimit(self::CODE_ATTEMPT_USER, $ip, self::CODE_MAX_GUESSES * 4, $this->cfg['verify']['window_seconds'],
                "Too many attempts, please try again later or write to $support.");
            if (!preg_match('/^\d{6}$/', $code) || !password_verify($code, $ver['code_hash'])) {
                $attempts = (int)$ver['attempts'] + 1;
                if ($attempts >= self::CODE_MAX_GUESSES) {
                    $this->db->prepare('DELETE FROM verifications WHERE id = ?')->execute([(int)$ver['id']]);
                    throw new InvalidArgumentException('Too many wrong codes. Please start again.');
                }
                $this->db->prepare('UPDATE verifications SET attempts = ? WHERE id = ?')->execute([$attempts, (int)$ver['id']]);
                throw new InvalidArgumentException('Wrong code. Please check the e-mail and try again.');
            }
        } elseif ($ver['verified_at'] === null) {
            return ['status' => 'pending'];
        }

        $phoneVerified = $ver['method'] === 'call';
        $sipChanged = false;
        $session = null;
        $this->db->beginTransaction();
        try {
            $del = $this->db->prepare('DELETE FROM verifications WHERE id = ?');
            $del->execute([(int)$ver['id']]);
            if ($del->rowCount() !== 1) {
                throw new InvalidArgumentException('This verification was already used. Please start again.');
            }
            if ($ver['purpose'] === 'register') {
                $userId = $this->createAccount($ver, $phoneVerified);
                $sipChanged = true;
            } else {
                $userId = (int)$ver['user_id'];
                if ($phoneVerified) {
                    $this->db->prepare('UPDATE users SET phone_verified = 1 WHERE id = ?')->execute([$userId]);
                }
                if ($ver['client'] === 'app') {
                    // New device / reinstall: a fresh secret, so a lost or old device stops working.
                    $this->rotateSecret($userId);
                    $sipChanged = true;
                }
            }
            if ($ver['client'] === 'portal') {
                $session = $this->createPortalSession($userId);
            }
            $this->db->commit();
        } catch (Exception $e) {
            $this->db->rollBack();
            throw $e;
        }
        $user = $this->userById($userId);
        if ($ver['purpose'] === 'register') {
            $mail = $this->buildWelcomeEmail($user);
            if (!$this->sendMail($user['email'], $mail['subject'], $mail['body'])) {
                error_log('sinitphone welcome email failed for user ' . $user['username']);
            }
        }
        return ['status' => 'verified', 'purpose' => $ver['purpose'], 'user' => $user, 'session' => $session, 'sip_changed' => $sipChanged];
    }

    private function userById($id)
    {
        $st = $this->db->prepare('SELECT * FROM users WHERE id = ?');
        $st->execute([(int)$id]);
        return $st->fetch() ?: null;
    }

    /** Creates customer + SIP account (EUR 0 credit) from a finished registration. Runs inside a transaction. */
    private function createAccount(array $ver, $phoneVerified)
    {
        $username = $ver['username'];
        $dupeUser = $this->db->prepare('SELECT id FROM users WHERE username = ? OR (email <> \'\' AND LOWER(email) = LOWER(?))');
        $dupeUser->execute([$username, $ver['email']]);
        $dupeSip = $this->db->prepare('SELECT id FROM sip_accounts WHERE name = ?');
        $dupeSip->execute([$username]);
        if ($dupeUser->fetchColumn() || $dupeSip->fetchColumn()) {
            throw new InvalidArgumentException('This number or e-mail address is already registered. Please sign in.');
        }
        $callerid = trim($ver['firstname'] . ' ' . $ver['lastname']);
        if ($callerid === '') {
            $callerid = $username;
        }
        SinitSipConfig::value($callerid, 'caller ID');
        $secret = self::newSecret();
        $this->db->prepare('INSERT INTO users (username, firstname, lastname, email, credit, active, is_admin, password_hash,
              password_source, phone_verified)
            VALUES (?, ?, ?, ?, 0, 1, 0, ?, \'local\', ?)')
            ->execute([$username, $ver['firstname'], $ver['lastname'], $ver['email'], SinitPasswords::hash($secret), $phoneVerified ? 1 : 0]);
        $userId = (int)$this->db->lastInsertId();
        $this->db->prepare('INSERT INTO sip_accounts (user_id, name, secret, callerid, codecs, active)
            VALUES (?, ?, ?, ?, \'gsm,alaw,ulaw\', 1)')
            ->execute([$userId, $username, $secret, $callerid]);
        return $userId;
    }

    /** New random secret for the user's SIP account and app login. Runs inside a transaction. */
    private function rotateSecret($userId)
    {
        $secret = self::newSecret();
        $this->db->prepare('UPDATE users SET password_hash = ?, password_source = \'local\' WHERE id = ?')
            ->execute([SinitPasswords::hash($secret), (int)$userId]);
        $this->db->prepare('UPDATE sip_accounts SET secret = ? WHERE user_id = ?')->execute([$secret, (int)$userId]);
        return $secret;
    }

    public function createPortalSession($userId)
    {
        $token = bin2hex(random_bytes(24));
        $this->db->prepare('DELETE FROM portal_sessions WHERE expires_at < NOW()')->execute();
        $this->db->prepare('INSERT INTO portal_sessions (token_hash, user_id, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL ? SECOND))')
            ->execute([self::tokenHash($token), (int)$userId, max(300, (int)$this->cfg['portal_session_seconds'])]);
        return $token;
    }

    /** The active user of a portal session, or null. */
    public function sessionUser($token)
    {
        $token = (string)$token;
        if (!preg_match('/^[0-9a-f]{48}$/', $token)) {
            return null;
        }
        $st = $this->db->prepare('SELECT u.* FROM portal_sessions s JOIN users u ON u.id = s.user_id
            WHERE s.token_hash = ? AND s.expires_at > NOW() AND u.active = 1');
        $st->execute([self::tokenHash($token)]);
        return $st->fetch() ?: null;
    }

    public function endPortalSession($token)
    {
        $this->db->prepare('DELETE FROM portal_sessions WHERE token_hash = ?')->execute([self::tokenHash((string)$token)]);
    }

    public function buildWelcomeEmail(array $user)
    {
        $name = trim((string)($user['firstname'] ?? ''));
        $greeting = $name !== '' ? "Hello $name," : 'Hello,';
        $portalUrl = $this->cfg['portal_url'];
        $support = $this->cfg['support_email'];
        $username = (string)($user['username'] ?? '');

        $body = "$greeting\n\n"
            . "Welcome to sinitPHONE! Your account has been created.\n\n"
            . "Your phone number / account: $username\n\n"
            . "Quick Start Guide:\n"
            . "1. The sinitPHONE app is ready to use - no password needed. Just dial a number.\n"
            . "2. Top up your credit and see your call history in the User Portal:\n"
            . "   $portalUrl\n"
            . "   Sign in there with your phone number or this e-mail address; you get a one-time code by e-mail.\n"
            . "3. New phone or reinstalled the app? Sign in again with your phone number - you confirm it with a\n"
            . "   short call or a code sent to this e-mail address.\n\n"
            . "Need help or have questions? Write an e-mail to $support.\n\n"
            . "Best regards,\n"
            . "sinitPHONE / SynitLab\n";

        return ['subject' => 'Welcome to sinitPHONE', 'body' => $body];
    }

    public function buildCodeEmail($firstname, $username, $code, $ttlSeconds)
    {
        $name = trim((string)$firstname);
        $greeting = $name !== '' ? "Hello $name," : 'Hello,';
        $support = $this->cfg['support_email'];
        $minutes = max(1, (int)round(((int)$ttlSeconds) / 60));

        $body = "$greeting\n\n"
            . "Your sinitPHONE code: $code\n\n"
            . "Enter it in the sinitPHONE app or the User Portal to sign in ($username).\n"
            . "The code is valid for $minutes minutes.\n\n"
            . "If you did not request this code, you can ignore this e-mail.\n"
            . "Need help? Write an e-mail to $support.\n";

        return ['subject' => "sinitPHONE code: $code", 'body' => $body];
    }

    private function sendMail($to, $subject, $body)
    {
        $cleanHeader = static function ($v) {
            return str_replace(["\r", "\n"], '', trim((string)$v));
        };
        $to = $cleanHeader($to);
        $subject = $cleanHeader($subject);
        $from = $cleanHeader($this->cfg['mail_from']);
        $replyTo = $cleanHeader($this->cfg['support_email']);
        $headers = "From: $from\r\n"
            . "Reply-To: $replyTo\r\n"
            . "MIME-Version: 1.0\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: 8bit";

        if (isset($this->cfg['mail_fn']) && is_callable($this->cfg['mail_fn'])) {
            return (bool)call_user_func($this->cfg['mail_fn'], $to, $subject, $body, $headers);
        }
        return @mail($to, $subject, $body, $headers);
    }
}

class SinitTooManyAttempts extends RuntimeException
{
}

/** The verification e-mail could not be sent (message is safe to show). */
class SinitMailFailed extends RuntimeException
{
}
