<?php
/**
 * Copies users, SIP accounts, the trunk, rates, call history and refills from MagnusBilling's `mbilling`
 * database into the new `sinitphone` database.
 *
 * Idempotent: every row is keyed by its MagnusBilling id (mbilling_id) and updated on re-run, so it can be
 * run any number of times before the cutover; the final run right before the cutover brings the balances
 * up to date. After the cutover (meta.cutover_at set) it refuses to run, because it would overwrite the
 * balances the new system has been charging since.
 *
 * Usage (on the server):
 *   php migrate-from-mbilling.php [--dry-run] [--trunk-id=1] [--plan-id=N] [--no-refill-log]
 *
 *   --dry-run        do everything inside a transaction and roll it back, print the report
 *   --trunk-id=N     the pkg_trunk row to migrate (default 1 = voicetrading.com); all rates use it
 *   --plan-id=N      the pkg_plan whose rates are migrated (default: the one plan all customers use)
 *   --no-refill-log  don't import pending requests from the Phase-0 refill_request_log
 *   --force-after-cutover  run even though meta.cutover_at is set (overwrites balances!)
 *
 * MagnusBilling's column names differ a bit between versions, so they are looked up in
 * information_schema; a missing required column stops the script with a clear message.
 */

require_once __DIR__ . '/../lib/bootstrap.php';

class MbillingMigration
{
    /** @var PDO */ private $src;
    /** @var PDO */ private $dst;
    private $opts;
    private $cols = [];
    private $report = [];
    private $warnings = [];
    private $userMap = [];   // mbilling user id => new user id
    private $trunkId;        // new trunk id

    public function __construct(PDO $src, PDO $dst, array $opts)
    {
        $this->src = $src;
        $this->dst = $dst;
        $this->opts = $opts + ['dry_run' => false, 'trunk_id' => 1, 'plan_id' => null,
            'refill_log' => null, 'force_after_cutover' => false,
            'rate_min_seconds' => null, 'rate_increment_seconds' => null];
    }

    public function run()
    {
        $cutover = $this->dst->query("SELECT v FROM meta WHERE k = 'cutover_at'")->fetchColumn();
        if ($cutover !== false && !$this->opts['force_after_cutover']) {
            throw new RuntimeException("Cutover already happened at $cutover; the migration would overwrite "
                . "current balances. Use --force-after-cutover only if you really mean it.");
        }

        $this->dst->beginTransaction();
        try {
            $this->migrateUsers();
            $this->migrateSipAccounts();
            $this->migrateTrunk();
            $this->migrateRates();
            $this->migrateCalls();
            $this->migrateRefills();
            if ($this->opts['refill_log']) {
                $this->importRefillLog($this->opts['refill_log']);
            }
            $this->compareBalances();
            $this->setMeta('last_migration_at', date('Y-m-d H:i:s'));
            if ($this->opts['dry_run']) {
                $this->dst->rollBack();
            } else {
                $this->dst->commit();
            }
        } catch (Exception $e) {
            if ($this->dst->inTransaction()) {
                $this->dst->rollBack();
            }
            throw $e;
        }
        return ['report' => $this->report, 'warnings' => $this->warnings];
    }

    // ---------------------------------------------------------------- schema helpers

    private function columns($table)
    {
        if (!isset($this->cols[$table])) {
            $st = $this->src->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
            $st->execute([$table]);
            $this->cols[$table] = array_map('strtolower', $st->fetchAll(PDO::FETCH_COLUMN));
        }
        return $this->cols[$table];
    }

    private function hasTable($table)
    {
        return count($this->columns($table)) > 0;
    }

    /** First of $candidates that exists in $table; null (or exception if $required) otherwise. */
    private function col($table, array $candidates, $required = true)
    {
        $have = $this->columns($table);
        foreach ($candidates as $c) {
            if (in_array(strtolower($c), $have, true)) {
                return $c;
            }
        }
        if ($required) {
            throw new RuntimeException("mbilling.$table has none of the columns: " . implode(', ', $candidates)
                . ' (found: ' . implode(', ', $have) . ')');
        }
        return null;
    }

    /** "`col` AS alias" or "default AS alias" when the column is optional and missing. */
    private function sel($table, $alias, array $candidates, $default = null)
    {
        $c = $this->col($table, $candidates, $default === null);
        return $c !== null ? "`$c` AS `$alias`" : $this->src->quote((string)$default) . " AS `$alias`";
    }

    private function count($what, $n = 1)
    {
        $this->report[$what] = ($this->report[$what] ?? 0) + $n;
    }

    private function setMeta($k, $v)
    {
        $this->dst->prepare('INSERT INTO meta (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)')
            ->execute([$k, $v]);
    }

    // ---------------------------------------------------------------- tables

    private function adminUserIds()
    {
        // MagnusBilling: pkg_group_user.id_user_type 1 = administrator.
        if ($this->hasTable('pkg_group_user') && in_array('id_user_type', $this->columns('pkg_group_user'), true)) {
            return $this->src->query('SELECT u.id FROM pkg_user u JOIN pkg_group_user g ON g.id = u.id_group
                WHERE g.id_user_type = 1')->fetchAll(PDO::FETCH_COLUMN);
        }
        return $this->src->query('SELECT id FROM pkg_user WHERE id_group = 1')->fetchAll(PDO::FETCH_COLUMN);
    }

    private function migrateUsers()
    {
        $t = 'pkg_user';
        $sql = 'SELECT ' . implode(', ', [
            '`id` AS id', '`username` AS username', '`password` AS password',
            $this->sel($t, 'firstname', ['firstname'], ''),
            $this->sel($t, 'lastname', ['lastname'], ''),
            $this->sel($t, 'email', ['email'], ''),
            '`credit` AS credit',
            $this->sel($t, 'active', ['active'], '1'),
            $this->sel($t, 'created', ['creationdate', 'created_at'], '1970-01-01 00:00:00'),
        ]) . " FROM $t ORDER BY id";
        $admins = array_map('intval', $this->adminUserIds());

        $find = $this->dst->prepare('SELECT id, password_source FROM users WHERE mbilling_id = ?');
        $insert = $this->dst->prepare('INSERT INTO users (mbilling_id, username, firstname, lastname, email,
            password_hash, password_source, credit, active, is_admin, created_at)
            VALUES (?, ?, ?, ?, ?, ?, \'mbilling\', ?, ?, ?, ?)');
        $update = $this->dst->prepare('UPDATE users SET username = ?, firstname = ?, lastname = ?, email = ?,
            credit = ?, active = ?, is_admin = ? WHERE id = ?');
        $updatePw = $this->dst->prepare('UPDATE users SET password_hash = ? WHERE id = ? AND password_source = \'mbilling\'');

        foreach ($this->src->query($sql) as $u) {
            $mid = (int)$u['id'];
            $isAdmin = in_array($mid, $admins, true) ? 1 : 0;
            $active = ((int)$u['active'] === 1) ? 1 : 0;
            $credit = SinitBilling::fromUnits(SinitBilling::toUnits($u['credit']));
            $created = ($u['created'] && $u['created'] !== '0000-00-00 00:00:00') ? $u['created'] : date('Y-m-d H:i:s');

            $find->execute([$mid]);
            $existing = $find->fetch();
            if ($existing) {
                $update->execute([$u['username'], (string)$u['firstname'], (string)$u['lastname'],
                    (string)$u['email'], $credit, $active, $isAdmin, $existing['id']]);
                // Keep a hash the customer has already replaced by logging in to the new system.
                $current = $this->dst->prepare('SELECT password_hash FROM users WHERE id = ?');
                $current->execute([$existing['id']]);
                if (!SinitPasswords::verifyMagnusUnchanged($current->fetchColumn(), $u['password'])) {
                    $updatePw->execute([SinitPasswords::fromMagnus($u['password']), $existing['id']]);
                }
                $this->userMap[$mid] = (int)$existing['id'];
                $this->count('users updated');
            } else {
                $insert->execute([$mid, $u['username'], (string)$u['firstname'], (string)$u['lastname'],
                    (string)$u['email'], SinitPasswords::fromMagnus($u['password']), $credit, $active, $isAdmin, $created]);
                $this->userMap[$mid] = (int)$this->dst->lastInsertId();
                $this->count('users inserted');
            }
            if ((string)$u['password'] === '') {
                $this->warnings[] = "user {$u['username']} has no password in mbilling (cannot log in)";
            }
        }
    }

    private function migrateSipAccounts()
    {
        $t = 'pkg_sip';
        $sql = 'SELECT ' . implode(', ', [
            '`id` AS id', '`id_user` AS id_user', '`name` AS name',
            $this->sel($t, 'secret', ['secret', 'sippasswd']),
            $this->sel($t, 'callerid', ['callerid'], ''),
            $this->sel($t, 'allow', ['allow'], 'gsm,alaw,ulaw'),
            $this->sel($t, 'host', ['host'], 'dynamic'),
            $this->sel($t, 'nat', ['nat'], 'force_rport,comedia'),
        ]) . " FROM $t ORDER BY id";
        $upsert = $this->dst->prepare('INSERT INTO sip_accounts (mbilling_id, user_id, name, secret, callerid, codecs, host, nat, active)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), name = VALUES(name), secret = VALUES(secret),
              callerid = VALUES(callerid), codecs = VALUES(codecs), host = VALUES(host), nat = VALUES(nat),
              active = VALUES(active)');
        foreach ($this->src->query($sql) as $s) {
            $mUser = (int)$s['id_user'];
            if (!isset($this->userMap[$mUser])) {
                $this->warnings[] = "SIP account {$s['name']} belongs to unknown mbilling user $mUser, skipped";
                $this->count('sip accounts skipped');
                continue;
            }
            $codecs = SinitCodecs::clean($s['allow']);
            $active = $this->userActive($this->userMap[$mUser]);
            $upsert->execute([(int)$s['id'], $this->userMap[$mUser], $s['name'], $s['secret'],
                (string)$s['callerid'], $codecs, $s['host'] ?: 'dynamic', $s['nat'] ?: 'force_rport,comedia', $active]);
            $this->count('sip accounts upserted');
        }
    }

    private function userActive($userId)
    {
        $st = $this->dst->prepare('SELECT active FROM users WHERE id = ?');
        $st->execute([$userId]);
        return (int)$st->fetchColumn();
    }

    private function migrateTrunk()
    {
        $t = 'pkg_trunk';
        $sql = 'SELECT ' . implode(', ', [
            '`id` AS id',
            $this->sel($t, 'name', ['trunkcode']),
            $this->sel($t, 'host', ['host', 'providerip']),
            $this->sel($t, 'username', ['user', 'username'], ''),
            $this->sel($t, 'fromuser', ['fromuser'], ''),
            $this->sel($t, 'fromdomain', ['fromdomain'], ''),
            $this->sel($t, 'secret', ['secret'], ''),
            $this->sel($t, 'register', ['register'], '0'),
            $this->sel($t, 'prefix', ['trunkprefix'], ''),
            $this->sel($t, 'allow', ['allow'], 'alaw,ulaw,gsm,g729'),
            $this->sel($t, 'status', ['status'], '1'),
        ]) . " FROM $t WHERE id = ?";
        $st = $this->src->prepare($sql);
        $st->execute([(int)$this->opts['trunk_id']]);
        $tr = $st->fetch();
        if (!$tr) {
            throw new RuntimeException("pkg_trunk id {$this->opts['trunk_id']} not found");
        }
        $this->dst->prepare('INSERT INTO trunks (mbilling_id, name, host, username, secret, fromuser, fromdomain, register, dial_prefix, codecs, active)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE name = VALUES(name), host = VALUES(host), username = VALUES(username),
              secret = VALUES(secret), fromuser = VALUES(fromuser), fromdomain = VALUES(fromdomain), register = VALUES(register), dial_prefix = VALUES(dial_prefix),
              codecs = VALUES(codecs), active = VALUES(active)')
            ->execute([(int)$tr['id'], $tr['name'], $tr['host'], (string)$tr['username'], (string)$tr['secret'],
                (string)$tr['fromuser'], (string)$tr['fromdomain'],
                ((int)$tr['register'] === 1) ? 1 : 0, (string)$tr['prefix'], SinitCodecs::clean($tr['allow']),
                ((int)$tr['status'] === 1) ? 1 : 0]);
        $find = $this->dst->prepare('SELECT id FROM trunks WHERE mbilling_id = ?');
        $find->execute([(int)$tr['id']]);
        $this->trunkId = (int)$find->fetchColumn();
        $this->count('trunks upserted');
    }

    private function planId()
    {
        if ($this->opts['plan_id']) {
            return (int)$this->opts['plan_id'];
        }
        $admins = array_map('intval', $this->adminUserIds());
        $plans = [];
        foreach ($this->src->query('SELECT id, id_plan FROM pkg_user') as $u) {
            if (!in_array((int)$u['id'], $admins, true) && $u['id_plan']) {
                $plans[(int)$u['id_plan']] = true;
            }
        }
        if (count($plans) !== 1) {
            throw new RuntimeException('Customers use ' . count($plans) . ' plans (' . implode(', ', array_keys($plans))
                . '); pass --plan-id=N to choose the one whose rates are migrated.');
        }
        return (int)key($plans);
    }

    private function migrateRates()
    {
        $t = 'pkg_rate';
        $planId = $this->planId();
        $this->report['plan id'] = $planId;
        $sql = 'SELECT ' . implode(', ', [
            'r.`id` AS id', 'p.`prefix` AS prefix',
            'p.`' . $this->col('pkg_prefix', ['destination']) . '` AS destination',
            'r.`' . $this->col($t, ['rateinitial']) . '` AS price',
            'r.`' . $this->col($t, ['initblock']) . '` AS initblock',
            'r.`' . $this->col($t, ['billingblock']) . '` AS billingblock',
            ($c = $this->col($t, ['status'], false)) ? "r.`$c` AS status" : "'1' AS status",
            ($c = $this->col($t, ['connectcharge'], false)) ? "r.`$c` AS connectcharge" : "'0' AS connectcharge",
        ]) . " FROM $t r JOIN pkg_prefix p ON p.id = r.id_prefix WHERE r.id_plan = ? ORDER BY r.id";
        $st = $this->src->prepare($sql);
        $st->execute([$planId]);
        $upsert = $this->dst->prepare('INSERT INTO rates (mbilling_id, prefix, destination, price_per_min, min_seconds,
              increment_seconds, trunk_id, active)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE prefix = VALUES(prefix), destination = VALUES(destination),
              price_per_min = VALUES(price_per_min), min_seconds = VALUES(min_seconds),
              increment_seconds = VALUES(increment_seconds), trunk_id = VALUES(trunk_id), active = VALUES(active)');
        foreach ($st as $r) {
            if ((float)$r['connectcharge'] != 0) {
                $this->warnings[] = "rate {$r['prefix']} has a connect charge ({$r['connectcharge']}) that is NOT migrated";
            }
            $minSec = $this->opts['rate_min_seconds'] !== null ? max(1, (int)$this->opts['rate_min_seconds']) : max(1, (int)$r['initblock']);
            $incSec = $this->opts['rate_increment_seconds'] !== null ? max(1, (int)$this->opts['rate_increment_seconds']) : max(1, (int)$r['billingblock']);
            $upsert->execute([(int)$r['id'], (string)$r['prefix'], (string)$r['destination'],
                SinitBilling::fromUnits(SinitBilling::toUnits($r['price'])),
                $minSec, $incSec, $this->trunkId,
                ((int)$r['status'] === 1) ? 1 : 0]);
            $this->count('rates upserted');
        }
    }

    private function migrateCalls()
    {
        $t = 'pkg_cdr';
        $sql = 'SELECT ' . implode(', ', [
            'c.`id` AS id', 'c.`id_user` AS id_user',
            'c.`' . $this->col($t, ['src', 'callerid']) . '` AS src',
            'c.`calledstation` AS calledstation',
            'c.`starttime` AS starttime',
            'c.`' . $this->col($t, ['sessiontime']) . '` AS sessiontime',
            'c.`' . $this->col($t, ['sessionbill']) . '` AS sessionbill',
            ($c = $this->col($t, ['id_trunk'], false)) ? "c.`$c` AS id_trunk" : 'NULL AS id_trunk',
            ($c = $this->col($t, ['terminatecauseid'], false)) ? "c.`$c` AS cause" : "'1' AS cause",
            ($c = $this->col($t, ['id_prefix'], false)) ? 'p.`destination` AS destination' : "'' AS destination",
        ]) . " FROM $t c" . ($this->col($t, ['id_prefix'], false) ? ' LEFT JOIN pkg_prefix p ON p.id = c.id_prefix' : '')
            . ' ORDER BY c.id';
        $upsert = $this->dst->prepare('INSERT INTO calls (mbilling_id, user_id, sip_name, called_number, destination,
              started_at, answered_at, seconds, cost, trunk_id, hangup_cause)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), sip_name = VALUES(sip_name),
              called_number = VALUES(called_number), destination = VALUES(destination), started_at = VALUES(started_at),
              answered_at = VALUES(answered_at), seconds = VALUES(seconds), cost = VALUES(cost),
              trunk_id = VALUES(trunk_id), hangup_cause = VALUES(hangup_cause)');
        foreach ($this->src->query($sql) as $c) {
            $mUser = (int)$c['id_user'];
            if (!isset($this->userMap[$mUser])) {
                $this->count('calls skipped (unknown user)');
                continue;
            }
            $seconds = max(0, (int)$c['sessiontime']);
            // MagnusBilling's terminatecauseid: 1 = answered; other values are failure causes.
            $cause = ((int)$c['cause'] === 1) ? 'ANSWER' : ('MB_CAUSE_' . (int)$c['cause']);
            $trunk = ((int)$c['id_trunk'] === (int)$this->opts['trunk_id']) ? $this->trunkId : null;
            $upsert->execute([(int)$c['id'], $this->userMap[$mUser], (string)$c['src'], (string)$c['calledstation'],
                (string)$c['destination'], $c['starttime'], $seconds > 0 ? $c['starttime'] : null, $seconds,
                SinitBilling::fromUnits(SinitBilling::toUnits($c['sessionbill'])), $trunk, $cause]);
            $this->count('calls upserted');
        }
    }

    private function migrateRefills()
    {
        $t = 'pkg_refill';
        $sql = 'SELECT ' . implode(', ', [
            '`id` AS id', '`id_user` AS id_user', '`credit` AS amount',
            $this->sel($t, 'created', ['date', 'creationdate'], '1970-01-01 00:00:00'),
            $this->sel($t, 'note', ['description'], ''),
            $this->sel($t, 'payment', ['payment'], '1'),
            $this->sel($t, 'method', ['refill_type'], ''),
        ]) . " FROM $t ORDER BY id";
        $upsert = $this->dst->prepare('INSERT INTO refills (mbilling_id, user_id, amount, note, method, status, created_at, confirmed_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), amount = VALUES(amount), note = VALUES(note),
              method = VALUES(method), status = VALUES(status), created_at = VALUES(created_at),
              confirmed_at = VALUES(confirmed_at)');
        foreach ($this->src->query($sql) as $r) {
            $mUser = (int)$r['id_user'];
            if (!isset($this->userMap[$mUser])) {
                $this->count('refills skipped (unknown user)');
                continue;
            }
            // pkg_refill.payment: 1 = paid (credit was added), 0 = not paid yet.
            $confirmed = ((string)$r['payment'] === '1' || strtolower((string)$r['payment']) === 'yes');
            $method = 'mbilling' . ($r['method'] !== '' ? ':' . $r['method'] : '');
            $upsert->execute([(int)$r['id'], $this->userMap[$mUser], SinitBilling::fromUnits(SinitBilling::toUnits($r['amount'])),
                substr((string)$r['note'], 0, 255), $method, $confirmed ? 'confirmed' : 'pending',
                $r['created'], $confirmed ? $r['created'] : null]);
            $this->count('refills upserted');
        }
    }

    /** Pending PayPal requests the Phase-0 API wrote as JSON lines. */
    private function importRefillLog($path)
    {
        if (!is_readable($path)) {
            $this->report['refill log'] = "not found ($path)";
            return;
        }
        $insert = $this->dst->prepare('INSERT IGNORE INTO refills (request_key, user_id, amount, note, method, status, created_at)
            VALUES (?, ?, ?, ?, ?, \'pending\', ?)');
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $e = json_decode($line, true);
            if (!is_array($e) || !isset($e['user_id'], $e['amount'])) {
                $this->warnings[] = 'unreadable refill log line: ' . substr($line, 0, 80);
                continue;
            }
            $mUser = (int)$e['user_id'];
            if (!isset($this->userMap[$mUser])) {
                $this->warnings[] = "refill request for unknown user {$e['user_id']} skipped";
                continue;
            }
            $created = isset($e['time']) ? date('Y-m-d H:i:s', strtotime($e['time'])) : date('Y-m-d H:i:s');
            $insert->execute([sha1($line), $this->userMap[$mUser], SinitBilling::fromUnits(SinitBilling::toUnits($e['amount'])),
                'PayPal request from portal/app', (string)($e['method'] ?? 'PayPal'), $created]);
            $this->count('refill requests imported', $insert->rowCount());
        }
    }

    private function compareBalances()
    {
        $src = SinitBilling::toUnits($this->src->query('SELECT COALESCE(SUM(credit), 0) FROM pkg_user')->fetchColumn());
        $ids = array_values($this->userMap);
        $dst = 0;
        if ($ids) {
            $st = $this->dst->query('SELECT COALESCE(SUM(credit), 0) FROM users WHERE id IN (' . implode(',', array_map('intval', $ids)) . ')');
            $dst = SinitBilling::toUnits($st->fetchColumn());
        }
        $this->report['credit total mbilling'] = SinitBilling::fromUnits($src);
        $this->report['credit total sinitphone'] = SinitBilling::fromUnits($dst);
        if ($src !== $dst) {
            $this->warnings[] = 'credit totals differ!';
        }
    }
}

// ------------------------------------------------------------------- CLI

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $o = getopt('', ['dry-run', 'trunk-id:', 'plan-id:', 'no-refill-log', 'force-after-cutover', 'min-seconds:', 'increment-seconds:', 'help']);
    if (isset($o['help'])) {
        echo "Usage: php migrate-from-mbilling.php [--dry-run] [--trunk-id=1] [--plan-id=N] [--no-refill-log] [--force-after-cutover] [--min-seconds=N] [--increment-seconds=N]\n";
        exit(0);
    }
    try {
        $cfgMin = sinitphone_config('rate_min_seconds');
        $cfgInc = sinitphone_config('rate_increment_seconds');
        $m = new MbillingMigration(sinitphone_db('mbilling_db'), sinitphone_db('db'), [
            'dry_run' => isset($o['dry-run']),
            'trunk_id' => isset($o['trunk-id']) ? (int)$o['trunk-id'] : 1,
            'plan_id' => isset($o['plan-id']) ? (int)$o['plan-id'] : null,
            'refill_log' => isset($o['no-refill-log']) ? null : sinitphone_config('refill_request_log'),
            'force_after_cutover' => isset($o['force-after-cutover']),
            'rate_min_seconds' => isset($o['min-seconds']) ? (int)$o['min-seconds'] : $cfgMin,
            'rate_increment_seconds' => isset($o['increment-seconds']) ? (int)$o['increment-seconds'] : $cfgInc,
        ]);
        $result = $m->run();
        echo isset($o['dry-run']) ? "DRY RUN (rolled back)\n" : "Migration committed\n";
        foreach ($result['report'] as $k => $v) {
            printf("  %-30s %s\n", $k, $v);
        }
        foreach ($result['warnings'] as $w) {
            echo "  WARNING: $w\n";
        }
        exit(0);
    } catch (Exception $e) {
        fwrite(STDERR, 'ERROR: ' . $e->getMessage() . "\n");
        exit(1);
    }
}
