<?php
/**
 * Admin operations behind webAPI/admin/. Every method validates its input and throws
 * InvalidArgumentException with a message that can be shown to the admin.
 */
class SinitAdmin
{
    /** @var PDO */ private $db;
    private $adminId;

    public function __construct(PDO $db, $adminId)
    {
        $this->db = $db;
        $this->adminId = (int)$adminId;
    }

    private static function money($v, $what, $allowNegative = false)
    {
        $v = str_replace(',', '.', trim((string)$v));
        if (!preg_match('/^-?\d{1,6}(\.\d{1,4})?$/', $v) || (!$allowNegative && $v[0] === '-')) {
            throw new InvalidArgumentException("Invalid $what");
        }
        return SinitBilling::fromUnits(SinitBilling::toUnits($v));
    }

    private static function text($v, $max, $what, $required = false)
    {
        $v = trim((string)$v);
        if ($required && $v === '') {
            throw new InvalidArgumentException("$what is required");
        }
        if (strlen($v) > $max || preg_match('/[\x00-\x1f]/', $v)) {
            throw new InvalidArgumentException("Invalid $what");
        }
        return $v;
    }

    /** Creates (no id) or updates a customer. Returns the user id. */
    public function saveUser(array $in)
    {
        $id = (int)($in['id'] ?? 0);
        $username = self::text($in['username'] ?? '', 64, 'username', true);
        if (!preg_match('/^[A-Za-z0-9_.@+-]+$/', $username)) {
            throw new InvalidArgumentException('Username may only contain letters, digits and _ . @ + -');
        }
        $email = self::text($in['email'] ?? '', 190, 'e-mail');
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Invalid e-mail');
        }
        $fields = [
            'username' => $username,
            'firstname' => self::text($in['firstname'] ?? '', 100, 'first name'),
            'lastname' => self::text($in['lastname'] ?? '', 100, 'last name'),
            'email' => $email,
            'active' => empty($in['active']) ? 0 : 1,
            'is_admin' => empty($in['is_admin']) ? 0 : 1,
            // Phone number confirmed (by call, or by the admin): only then is it shown as caller ID.
            'phone_verified' => empty($in['phone_verified']) ? 0 : 1,
        ];
        if ($id === $this->adminId && (!$fields['active'] || !$fields['is_admin'])) {
            throw new InvalidArgumentException('You cannot deactivate or demote yourself');
        }
        $password = (string)($in['password'] ?? '');
        if ($password !== '' && strlen($password) < 8) {
            throw new InvalidArgumentException('Password must have at least 8 characters');
        }
        if ($id === 0 && $password === '') {
            throw new InvalidArgumentException('A new customer needs a password');
        }
        $dupe = $this->db->prepare('SELECT id FROM users WHERE username = ? AND id <> ?');
        $dupe->execute([$username, $id]);
        if ($dupe->fetchColumn()) {
            throw new InvalidArgumentException('Username already exists');
        }
        if ($id === 0) {
            $this->db->prepare('INSERT INTO users (username, firstname, lastname, email, active, is_admin, phone_verified, password_hash, password_source)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, \'local\')')
                ->execute(array_merge(array_values($fields), [SinitPasswords::hash($password)]));
            return (int)$this->db->lastInsertId();
        }
        $this->db->prepare('UPDATE users SET username = ?, firstname = ?, lastname = ?, email = ?, active = ?, is_admin = ?, phone_verified = ? WHERE id = ?')
            ->execute(array_merge(array_values($fields), [$id]));
        if ($password !== '') {
            $this->db->prepare('UPDATE users SET password_hash = ?, password_source = \'local\' WHERE id = ?')
                ->execute([SinitPasswords::hash($password), $id]);
        }
        return $id;
    }

    /** Creates or updates a SIP account. The caller regenerates the SIP config afterwards. Returns the id. */
    public function saveSip(array $in)
    {
        $id = (int)($in['id'] ?? 0);
        $userId = (int)($in['user_id'] ?? 0);
        $name = trim((string)($in['name'] ?? ''));
        if (!SinitSipConfig::validPeerName($name)) {
            throw new InvalidArgumentException('SIP name may only contain letters, digits and _ . @ + -');
        }
        $secret = (string)($in['secret'] ?? '');
        if ($id === 0 && $secret === '') {
            $secret = self::randomSecret();
        }
        if ($secret !== '' && (strlen($secret) < 8 || strlen($secret) > 80 || preg_match('/[\s;\[\]:@\/]/', $secret))) {
            throw new InvalidArgumentException('SIP secret: 8-80 characters, no spaces or ; [ ] : @ /');
        }
        $callerid = self::text($in['callerid'] ?? '', 80, 'caller ID');
        SinitSipConfig::value($callerid, 'caller ID');
        $codecs = SinitCodecs::clean($in['codecs'] ?? '');
        $active = empty($in['active']) ? 0 : 1;

        $u = $this->db->prepare('SELECT id FROM users WHERE id = ?');
        $u->execute([$userId]);
        if (!$u->fetchColumn()) {
            throw new InvalidArgumentException('Unknown customer');
        }
        $dupe = $this->db->prepare('SELECT id FROM sip_accounts WHERE name = ? AND id <> ?');
        $dupe->execute([$name, $id]);
        if ($dupe->fetchColumn()) {
            throw new InvalidArgumentException('SIP name already exists');
        }
        if ($id === 0) {
            $this->db->prepare('INSERT INTO sip_accounts (user_id, name, secret, callerid, codecs, active) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([$userId, $name, $secret, $callerid, $codecs, $active]);
            return (int)$this->db->lastInsertId();
        }
        $this->db->prepare('UPDATE sip_accounts SET user_id = ?, name = ?, callerid = ?, codecs = ?, active = ? WHERE id = ?')
            ->execute([$userId, $name, $callerid, $codecs, $active, $id]);
        if ($secret !== '') {
            $this->db->prepare('UPDATE sip_accounts SET secret = ? WHERE id = ?')->execute([$secret, $id]);
        }
        return $id;
    }

    public static function randomSecret()
    {
        return substr(strtr(base64_encode(random_bytes(18)), '+/', 'xy'), 0, 20);
    }

    /** Admin top-up (cash, bank transfer, …): confirmed refill + credit in one transaction. Negative = correction. */
    public function topUp($userId, $amount, $note, $method = 'manual')
    {
        $amount = self::money($amount, 'amount', true);
        if (SinitBilling::toUnits($amount) === 0) {
            throw new InvalidArgumentException('Amount must not be 0');
        }
        $this->db->beginTransaction();
        try {
            $upd = $this->db->prepare('UPDATE users SET credit = credit + ? WHERE id = ?');
            $upd->execute([$amount, (int)$userId]);
            if ($upd->rowCount() !== 1) {
                throw new InvalidArgumentException('Unknown customer');
            }
            $this->db->prepare('INSERT INTO refills (user_id, amount, note, method, status, created_by, confirmed_at, confirmed_by)
                VALUES (?, ?, ?, ?, \'confirmed\', ?, NOW(), ?)')
                ->execute([(int)$userId, $amount, self::text($note, 255, 'note'), self::text($method, 40, 'method'), $this->adminId, $this->adminId]);
            $id = (int)$this->db->lastInsertId();
            $this->db->commit();
            return $id;
        } catch (Exception $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** Confirms a pending (PayPal) request: adds the credit exactly once. */
    public function confirmRefill($refillId)
    {
        $this->db->beginTransaction();
        try {
            $st = $this->db->prepare('SELECT * FROM refills WHERE id = ? FOR UPDATE');
            $st->execute([(int)$refillId]);
            $r = $st->fetch();
            if (!$r || $r['status'] !== 'pending') {
                throw new InvalidArgumentException('Refill is not pending');
            }
            $this->db->prepare('UPDATE users SET credit = credit + ? WHERE id = ?')->execute([$r['amount'], $r['user_id']]);
            $this->db->prepare('UPDATE refills SET status = \'confirmed\', confirmed_at = NOW(), confirmed_by = ? WHERE id = ?')
                ->execute([$this->adminId, (int)$refillId]);
            $this->db->commit();
        } catch (Exception $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function rejectRefill($refillId)
    {
        $st = $this->db->prepare('UPDATE refills SET status = \'rejected\', confirmed_at = NOW(), confirmed_by = ? WHERE id = ? AND status = \'pending\'');
        $st->execute([$this->adminId, (int)$refillId]);
        if ($st->rowCount() !== 1) {
            throw new InvalidArgumentException('Refill is not pending');
        }
    }

    public function saveRate(array $in)
    {
        $id = (int)($in['id'] ?? 0);
        $prefix = trim((string)($in['prefix'] ?? ''));
        if (!preg_match('/^[1-9][0-9]{0,14}$/', $prefix)) {
            throw new InvalidArgumentException('Prefix: digits in international format without 00, e.g. 491');
        }
        $fields = [
            $prefix,
            self::text($in['destination'] ?? '', 100, 'destination', true),
            self::money($in['price_per_min'] ?? '', 'price'),
            max(1, (int)($in['min_seconds'] ?? 60)),
            max(1, (int)($in['increment_seconds'] ?? 60)),
            (int)($in['trunk_id'] ?? 0),
            empty($in['active']) ? 0 : 1,
        ];
        $t = $this->db->prepare('SELECT id FROM trunks WHERE id = ?');
        $t->execute([$fields[5]]);
        if (!$t->fetchColumn()) {
            throw new InvalidArgumentException('Unknown trunk');
        }
        $dupe = $this->db->prepare('SELECT id FROM rates WHERE prefix = ? AND id <> ?');
        $dupe->execute([$prefix, $id]);
        if ($dupe->fetchColumn()) {
            throw new InvalidArgumentException('A rate for this prefix already exists');
        }
        if ($id === 0) {
            $this->db->prepare('INSERT INTO rates (prefix, destination, price_per_min, min_seconds, increment_seconds, trunk_id, active)
                VALUES (?, ?, ?, ?, ?, ?, ?)')->execute($fields);
            return (int)$this->db->lastInsertId();
        }
        $fields[] = $id;
        $this->db->prepare('UPDATE rates SET prefix = ?, destination = ?, price_per_min = ?, min_seconds = ?, increment_seconds = ?,
            trunk_id = ?, active = ? WHERE id = ?')->execute($fields);
        return $id;
    }
}
