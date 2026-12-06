<?php
/**
 * Customer-facing logic shared by the API (webAPI/api.php) and the admin page: login with rate limiting,
 * account/call data in the JSON shape the Android app and the portal already expect (MagnusBilling's field
 * names), and refill requests.
 */
class SinitPortal
{
    private const REGISTER_ATTEMPT_USER = '__register__';
    private const RESET_REQUEST_ATTEMPT_USER = '__pwreset__';
    private const RESET_CONFIRM_ATTEMPT_USER = '__pwconfirm__';
    private const RESET_CODE_MAX_GUESSES = 5;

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
            'mail_from' => 'sinitPHONE <noreply@synitlabs.de>',
            'support_email' => 'synitlab@gmail.com',
            'portal_url' => 'https://synitlabs.de/webAPI/login.php',
            'reset_code_ttl_seconds' => 1800,
            'reset_max_attempts' => 5,
            'reset_window_seconds' => 3600,
        ];
    }

    public static function validatePassword($password)
    {
        $password = (string)$password;
        if (strlen($password) < 8 || strlen($password) > 80 || preg_match('/[\s;\[\]:@\/]/', $password)) {
            throw new InvalidArgumentException('Password: 8-80 characters, no spaces or ; [ ] : @ /');
        }
        return $password;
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

    /**
     * Self-registration from the app (behind allow_registration). Starts with EUR 0 credit and is
     * rate-limited per IP. Creates both the customer row and an active SIP account with the same secret
     * (LoginActivity reuses the portal password for SIP registration), and sends a welcome e-mail.
     */
    public function register(array $in, $ip)
    {
        if (empty($this->cfg['allow_registration'])) {
            throw new InvalidArgumentException('Registration is not available. Please contact support.');
        }
        $this->consumeRateLimit(
            self::REGISTER_ATTEMPT_USER,
            $ip,
            $this->cfg['register_max_attempts'],
            $this->cfg['register_window_seconds'],
            'Too many registration attempts, try again later'
        );

        $username = SinitBilling::normalizeNumber($in['username'] ?? '', $this->cfg['default_country_code']);
        if ($username === null || strlen($username) > 64) {
            throw new InvalidArgumentException('Please enter a valid phone number (e.g. 491781234567)');
        }
        $password = self::validatePassword($in['password'] ?? '');
        $clean = static function ($v, $max, $what) {
            $v = trim((string)$v);
            if (strlen($v) > $max || preg_match('/[\x00-\x1f]/', $v)) {
                throw new InvalidArgumentException("Invalid $what");
            }
            return $v;
        };
        $firstname = $clean($in['firstname'] ?? '', 100, 'first name');
        $lastname = $clean($in['lastname'] ?? '', 100, 'last name');
        $email = self::validateEmail($in['email'] ?? '', true);
        $callerid = trim($firstname . ' ' . $lastname);
        if ($callerid === '') {
            $callerid = $username;
        }
        SinitSipConfig::value($callerid, 'caller ID');

        $this->db->beginTransaction();
        try {
            $dupeUser = $this->db->prepare('SELECT id FROM users WHERE username = ? OR (email <> \'\' AND LOWER(email) = LOWER(?))');
            $dupeUser->execute([$username, $email]);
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
        $user = $row->fetch();

        $mail = $this->buildWelcomeEmail($user);
        if (!$this->sendMail($user['email'], $mail['subject'], $mail['body'])) {
            error_log('sinitphone welcome email failed for user ' . $user['username']);
        }
        return $user;
    }

    /**
     * Generates and emails a 6-digit password reset code when a unique active account matches $email.
     * Never reveals whether an email exists; accounts without an email are instructed to contact support_email.
     */
    public function requestPasswordReset($email, $ip)
    {
        $email = self::validateEmail($email, true);
        $support = $this->cfg['support_email'];
        $this->consumeRateLimit(
            self::RESET_REQUEST_ATTEMPT_USER,
            $ip,
            $this->cfg['reset_max_attempts'],
            $this->cfg['reset_window_seconds'],
            "Too many password reset requests, try again later or write to $support."
        );
        $this->consumeRateLimit(
            self::RESET_REQUEST_ATTEMPT_USER . ':' . sha1(strtolower($email)),
            'email',
            $this->cfg['reset_max_attempts'],
            $this->cfg['reset_window_seconds'],
            "Too many password reset requests for this e-mail, try again later or write to $support."
        );

        $genericMessage = "If an active account with this e-mail address exists, a password reset code has been sent. Otherwise, please write an e-mail to $support.";
        $st = $this->db->prepare('SELECT * FROM users WHERE active = 1 AND email <> \'\' AND LOWER(email) = LOWER(?) LIMIT 2');
        $st->execute([$email]);
        $matches = $st->fetchAll();
        if (count($matches) !== 1) {
            if (count($matches) > 1) {
                error_log("sinitphone pwreset: multiple active users share email $email");
            }
            return ['sent' => false, 'message' => $genericMessage];
        }
        $user = $matches[0];
        $code = sprintf('%06d', random_int(0, 999999));
        $ttl = max(60, (int)$this->cfg['reset_code_ttl_seconds']);
        $this->db->prepare('INSERT INTO password_resets (user_id, code_hash, attempts, expires_at, created_at)
            VALUES (?, ?, 0, DATE_ADD(NOW(), INTERVAL ? SECOND), NOW())
            ON DUPLICATE KEY UPDATE code_hash = VALUES(code_hash), attempts = 0, expires_at = VALUES(expires_at), created_at = NOW()')
            ->execute([(int)$user['id'], SinitPasswords::hash($code), $ttl]);

        $mail = $this->buildPasswordResetEmail($user, $code);
        if (!$this->sendMail($user['email'], $mail['subject'], $mail['body'])) {
            $this->db->prepare('DELETE FROM password_resets WHERE user_id = ?')->execute([(int)$user['id']]);
            throw new RuntimeException("Could not send reset e-mail. Please write an e-mail to $support.");
        }
        return ['sent' => true, 'message' => $genericMessage];
    }

    /**
     * Verifies a 6-digit reset code and updates both the portal password and SIP account secret.
     * The caller should reload Asterisk SIP config afterwards.
     */
    public function resetPassword($email, $code, $newPassword, $ip)
    {
        $email = self::validateEmail($email, true);
        $code = trim((string)$code);
        if (!preg_match('/^\d{6}$/', $code)) {
            throw new InvalidArgumentException('Please enter the 6-digit reset code from your e-mail');
        }
        $newPassword = self::validatePassword($newPassword);
        $support = $this->cfg['support_email'];

        $this->consumeRateLimit(
            self::RESET_CONFIRM_ATTEMPT_USER,
            $ip,
            (int)$this->cfg['reset_max_attempts'] * 2,
            $this->cfg['reset_window_seconds'],
            "Too many reset attempts, try again later or write to $support."
        );

        $st = $this->db->prepare('SELECT u.id, u.username, r.code_hash, r.attempts, (r.expires_at > NOW()) AS valid_time
            FROM users u
            JOIN password_resets r ON r.user_id = u.id
            WHERE u.active = 1 AND u.email <> \'\' AND LOWER(u.email) = LOWER(?)
            LIMIT 2');
        $st->execute([$email]);
        $rows = $st->fetchAll();
        if (count($rows) !== 1) {
            throw new InvalidArgumentException("Invalid or expired reset code. Please request a new code or write to $support.");
        }
        $row = $rows[0];
        if (!(int)$row['valid_time']) {
            $this->db->prepare('DELETE FROM password_resets WHERE user_id = ?')->execute([(int)$row['id']]);
            throw new InvalidArgumentException("Reset code has expired. Please request a new code or write to $support.");
        }
        if (!password_verify($code, $row['code_hash'])) {
            $attempts = (int)$row['attempts'] + 1;
            if ($attempts >= self::RESET_CODE_MAX_GUESSES) {
                $this->db->prepare('DELETE FROM password_resets WHERE user_id = ?')->execute([(int)$row['id']]);
                throw new InvalidArgumentException("Too many wrong codes. Please request a new code or write to $support.");
            }
            $this->db->prepare('UPDATE password_resets SET attempts = ? WHERE user_id = ?')->execute([$attempts, (int)$row['id']]);
            throw new InvalidArgumentException("Invalid reset code. Please check your e-mail or write to $support.");
        }

        $this->db->beginTransaction();
        try {
            $this->db->prepare('UPDATE users SET password_hash = ?, password_source = \'local\' WHERE id = ?')
                ->execute([SinitPasswords::hash($newPassword), (int)$row['id']]);
            $this->db->prepare('UPDATE sip_accounts SET secret = ? WHERE user_id = ?')
                ->execute([$newPassword, (int)$row['id']]);
            $this->db->prepare('DELETE FROM password_resets WHERE user_id = ?')
                ->execute([(int)$row['id']]);
            $this->db->prepare('DELETE FROM login_attempts WHERE ip = ? AND (username = ? OR LOWER(username) = LOWER(?))')
                ->execute([(string)$ip, $row['username'], $email]);
            $this->db->commit();
        } catch (Exception $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $row['username'];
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
            . "Account details:\n"
            . "- Phone Number / Username: $username\n"
            . "- SIP Server: synitlabs.de\n\n"
            . "Quick Start Guide:\n"
            . "1. Sign in to the sinitPHONE app with your phone number (or e-mail) and password.\n"
            . "2. Open the User Portal to view your SIP details, call history, and top up your credit via PayPal:\n"
            . "   $portalUrl\n"
            . "3. Forgot your password? You can reset it in the app or User Portal using this e-mail address.\n\n"
            . "Need help or have questions? Write an e-mail to $support.\n\n"
            . "Best regards,\n"
            . "sinitPHONE / SynitLab\n";

        return ['subject' => 'Welcome to sinitPHONE', 'body' => $body];
    }

    public function buildPasswordResetEmail(array $user, $code)
    {
        $name = trim((string)($user['firstname'] ?? ''));
        $greeting = $name !== '' ? "Hello $name," : 'Hello,';
        $portalUrl = $this->cfg['portal_url'];
        $support = $this->cfg['support_email'];
        $username = (string)($user['username'] ?? '');
        $minutes = max(1, (int)round(((int)$this->cfg['reset_code_ttl_seconds']) / 60));

        $body = "$greeting\n\n"
            . "We received a request to reset the password for your sinitPHONE account ($username).\n\n"
            . "Your password reset code: $code\n"
            . "This code is valid for $minutes minutes.\n\n"
            . "Enter this code together with your new password in the sinitPHONE app (\"Forgot Password?\") or in the User Portal:\n"
            . "$portalUrl\n\n"
            . "If you did not request a password reset, you can safely ignore this e-mail.\n"
            . "If you need help or do not have access to your account, please write an e-mail to $support.\n";

        return ['subject' => 'sinitPHONE Password Reset', 'body' => $body];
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
