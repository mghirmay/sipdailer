<?php
/**
 * Call authorization (route) and billing (bill) on the sinitphone database.
 * Used by agi/sinitphone.php; kept free of AGI so it can be tested against a database.
 */
class SinitCallRouter
{
    /** @var PDO */ private $db;
    private $cfg;

    public function __construct(PDO $db, array $config)
    {
        $this->db = $db;
        $this->cfg = $config + [
            'default_country_code' => '49',
            'max_call_seconds' => 7200,
            'min_call_seconds' => 10,
            'max_concurrent_calls' => 1,
            'hide_unverified_caller_id' => true,
        ];
    }

    /**
     * Decides whether $peer may call $dialed.
     * Returns channel variables to set; SP_RESULT is "ok" or a reason
     * (unknown_peer, inactive, no_rate, no_credit).
     */
    public function route($peer, $dialed)
    {
        $vars = ['SP_RESULT' => '', 'SP_SIP' => (string)$peer, 'SP_DIALED' => (string)$dialed,
            'SP_STARTED' => (string)time(), 'SP_MAX_CONCURRENT' => (string)(int)$this->cfg['max_concurrent_calls']];

        $st = $this->db->prepare('SELECT s.user_id, s.active AS sip_active, u.active AS user_active, u.credit, u.phone_verified
            FROM sip_accounts s JOIN users u ON u.id = s.user_id WHERE s.name = ?');
        $st->execute([(string)$peer]);
        $acct = $st->fetch();
        if (!$acct) {
            $vars['SP_RESULT'] = 'unknown_peer';
            return $vars;
        }
        $vars['SP_USER_ID'] = (string)$acct['user_id'];
        // Number not confirmed by call: don't present it as caller ID (unless switched off in the config).
        $vars['SP_HIDE_CID'] = (!(int)$acct['phone_verified'] && $this->cfg['hide_unverified_caller_id']) ? '1' : '0';
        if (!(int)$acct['sip_active'] || !(int)$acct['user_active']) {
            $vars['SP_RESULT'] = 'inactive';
            return $vars;
        }

        $number = SinitBilling::normalizeNumber($dialed, $this->cfg['default_country_code']);
        $rate = $number === null ? null : $this->findRate($number);
        $vars['SP_NUMBER'] = (string)$number;
        if (!$rate) {
            $vars['SP_RESULT'] = 'no_rate';
            return $vars;
        }
        $vars += [
            'SP_RATE_ID' => (string)$rate['id'],
            'SP_TRUNK_ID' => (string)$rate['trunk_id'],
            'SP_PRICE' => (string)$rate['price_per_min'],
            'SP_MIN_SEC' => (string)$rate['min_seconds'],
            'SP_INC_SEC' => (string)$rate['increment_seconds'],
            'SP_DEST' => (string)$rate['destination'],
        ];

        $maxSeconds = SinitBilling::maxSeconds($acct['credit'], $rate, $this->cfg['max_call_seconds']);
        if ($maxSeconds < max(1, (int)$this->cfg['min_call_seconds'])) {
            $vars['SP_RESULT'] = 'no_credit';
            return $vars;
        }
        $vars['SP_LIMIT_MS'] = (string)($maxSeconds * 1000);
        $vars['SP_DIAL'] = 'SIP/' . $rate['trunk_name'] . '/' . $rate['dial_prefix'] . $number;
        $vars['SP_RESULT'] = 'ok';
        return $vars;
    }

    /** Longest-prefix match among active rates on active trunks. */
    public function findRate($number)
    {
        $st = $this->db->prepare('SELECT r.*, t.name AS trunk_name, t.dial_prefix
            FROM rates r JOIN trunks t ON t.id = r.trunk_id
            WHERE r.active = 1 AND t.active = 1 AND ? LIKE CONCAT(r.prefix, \'%\')
            ORDER BY LENGTH(r.prefix) DESC LIMIT 1');
        $st->execute([$number]);
        $rate = $st->fetch();
        return $rate ?: null;
    }

    /**
     * Records the call and deducts its cost. Runs in the hangup handler, so also when the caller hangs up.
     * $v: the SP_* variables set by route() plus UNIQUEID, DIALSTATUS, ANSWEREDTIME.
     * Safe to call twice for the same UNIQUEID (the second call changes nothing).
     * Returns ['billed' => bool, 'cost' => '0.0000', 'seconds' => int].
     */
    public function bill(array $v)
    {
        $userId = (int)($v['SP_USER_ID'] ?? 0);
        $uniqueid = (string)($v['UNIQUEID'] ?? '');
        if ($userId <= 0 || $uniqueid === '') {
            return ['billed' => false, 'cost' => '0.0000', 'seconds' => 0, 'reason' => 'no user/uniqueid'];
        }
        $result = (string)($v['SP_RESULT'] ?? '');
        $answered = ($result === 'ok') ? max(0, (int)($v['ANSWEREDTIME'] ?? 0)) : 0;
        $costUnits = 0;
        if ($answered > 0 && isset($v['SP_PRICE'])) {
            $costUnits = SinitBilling::costUnits($answered, [
                'price_per_min' => $v['SP_PRICE'],
                'min_seconds' => (int)($v['SP_MIN_SEC'] ?? 1),
                'increment_seconds' => (int)($v['SP_INC_SEC'] ?? 1),
            ]);
        }
        $cost = SinitBilling::fromUnits($costUnits);
        $cause = ($result === 'ok') ? strtoupper((string)($v['DIALSTATUS'] ?? '')) : strtoupper($result);
        $started = (int)($v['SP_STARTED'] ?? time());
        $hangupAt = time();

        $this->db->beginTransaction();
        try {
            $ins = $this->db->prepare('INSERT IGNORE INTO calls (user_id, sip_name, called_number, destination, started_at,
                  answered_at, seconds, price_per_min, cost, trunk_id, hangup_cause, uniqueid)
                VALUES (?, ?, ?, ?, FROM_UNIXTIME(?), ?, ?, ?, ?, ?, ?, ?)');
            $ins->execute([
                $userId, (string)($v['SP_SIP'] ?? ''),
                substr((string)(($v['SP_NUMBER'] ?? '') !== '' ? $v['SP_NUMBER'] : ($v['SP_DIALED'] ?? '')), 0, 40),
                (string)($v['SP_DEST'] ?? ''), $started,
                $answered > 0 ? date('Y-m-d H:i:s', max($started, $hangupAt - $answered)) : null,
                $answered, isset($v['SP_PRICE']) ? $v['SP_PRICE'] : null, $cost,
                !empty($v['SP_TRUNK_ID']) ? (int)$v['SP_TRUNK_ID'] : null, substr($cause, 0, 40), $uniqueid,
            ]);
            $billed = $ins->rowCount() === 1;
            if ($billed && $costUnits > 0) {
                $this->db->prepare('UPDATE users SET credit = credit - ? WHERE id = ?')->execute([$cost, $userId]);
            }
            $this->db->commit();
        } catch (Exception $e) {
            $this->db->rollBack();
            throw $e;
        }
        return ['billed' => $billed, 'cost' => $cost, 'seconds' => $answered];
    }
}
