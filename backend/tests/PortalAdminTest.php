<?php
require_once __DIR__ . '/../migrate/migrate-from-mbilling.php';

function migrated_db()
{
    list($src, $dst) = fresh_test_dbs();
    (new MbillingMigration($src, $dst, []))->run();
    return $dst;
}

function test_portal_login_rehashes_md5_and_marks_local()
{
    $db = migrated_db();
    $p = new SinitPortal($db, []);
    $u = $p->authenticate('4917000002', 'password', '1.2.3.4');
    assert_true($u !== null, 'md5 login');
    $row = $db->query("SELECT password_hash, password_source FROM users WHERE username = '4917000002'")->fetch();
    assert_true(strpos($row['password_hash'], 'md5:') !== 0, 'rehashed');
    assert_eq('local', $row['password_source']);
    assert_true($p->authenticate('4917000002', 'password', '1.2.3.4') !== null, 'still works after rehash');
    assert_true($p->authenticate('bea@example.org', 'password', '1.2.3.4') !== null, 'login by e-mail');
}

function test_portal_rejects_wrong_inactive_and_non_admin()
{
    $db = migrated_db();
    $p = new SinitPortal($db, []);
    assert_eq(null, $p->authenticate('4917000001', 'wrong', '1.2.3.4'));
    assert_eq(null, $p->authenticate('4917000003', 'oldpw', '1.2.3.4'), 'inactive');
    assert_eq(null, $p->authenticate('4917000001', 'plainpw1', '1.2.3.4', true), 'not admin');
    assert_true($p->authenticate('root', 'adminpass', '1.2.3.4', true) !== null, 'admin');
    assert_eq(null, $p->authenticate('nobody', 'x', '1.2.3.4'));
}

function test_portal_rate_limits_failed_logins()
{
    $db = migrated_db();
    $p = new SinitPortal($db, ['login_max_attempts' => 3]);
    for ($i = 0; $i < 3; $i++) {
        assert_eq(null, $p->authenticate('4917000001', 'wrong', '9.9.9.9'));
    }
    try {
        $p->authenticate('4917000001', 'plainpw1', '9.9.9.9');
        throw new Exception('should be locked');
    } catch (SinitTooManyAttempts $e) {
    }
    assert_true($p->authenticate('4917000001', 'plainpw1', '8.8.8.8') !== null, 'other IP not affected');
    // one IP trying many usernames
    for ($i = 0; $i < 12; $i++) {
        try { $p->authenticate("49170999$i", 'x', '7.7.7.7'); } catch (SinitTooManyAttempts $e) {}
    }
    try {
        $p->authenticate('4917000002', 'password', '7.7.7.7');
        throw new Exception('IP should be locked');
    } catch (SinitTooManyAttempts $e) {
    }
}

function test_portal_user_data_and_calls_keep_old_json_shape()
{
    $db = migrated_db();
    $p = new SinitPortal($db, []);
    $u = $p->authenticate('4917000001', 'plainpw1', '1.2.3.4');
    $d = $p->userData($u, ['status' => 'OK (20 ms)', 'useragent' => 'Linphone', 'latency' => '20', 'registered' => true]);
    foreach (['firstname', 'lastname', 'email', 'credit', 'accountcode', 'sip-username', 'sip-password', 'auth-name', 'useragent', 'latency', 'sip-status', 'callerid'] as $k) {
        assert_true(array_key_exists($k, $d), "missing $k");
    }
    assert_eq('12.3457', $d['credit']);
    assert_eq('sipsecret1', $d['sip-password']);
    assert_eq('Registered', $d['sip-status']);
    assert_eq('Offline', $p->userData($u, null)['sip-status']);
    $calls = $p->calls($u['id']);
    assert_eq(2, count($calls));
    assert_eq('2917123456', $calls[0]['calledstation'], 'newest first');
    assert_eq(600, $calls[0]['sessiontime']);
    assert_eq('2.1000', $calls[0]['sessionbill']);
    assert_true(isset($calls[0]['starttime']));
}

function test_portal_refill_request_is_pending_and_deduplicated()
{
    $db = migrated_db();
    $p = new SinitPortal($db, []);
    $uid = (int)$db->query("SELECT id FROM users WHERE username = '4917000001'")->fetchColumn();
    $a = $p->requestRefill($uid, '30');
    $b = $p->requestRefill($uid, '30.00');
    assert_eq($a, $b);
    assert_eq('12.3457', $db->query("SELECT credit FROM users WHERE id = $uid")->fetchColumn(), 'no credit before confirmation');
    foreach (['10', 'abc', '501', ''] as $bad) {
        try { $p->requestRefill($uid, $bad); throw new Exception("accepted $bad"); } catch (InvalidArgumentException $e) {}
    }
}

function test_admin_confirm_refill_adds_credit_once()
{
    $db = migrated_db();
    $uid = (int)$db->query("SELECT id FROM users WHERE username = '4917000001'")->fetchColumn();
    $rid = (new SinitPortal($db, []))->requestRefill($uid, 25);
    $a = new SinitAdmin($db, 1);
    $a->confirmRefill($rid);
    assert_eq('37.3457', $db->query("SELECT credit FROM users WHERE id = $uid")->fetchColumn());
    try { $a->confirmRefill($rid); throw new Exception('confirmed twice'); } catch (InvalidArgumentException $e) {}
    assert_eq('37.3457', $db->query("SELECT credit FROM users WHERE id = $uid")->fetchColumn());
    $rid2 = (new SinitPortal($db, []))->requestRefill($uid, 40);
    $a->rejectRefill($rid2);
    assert_eq('rejected', $db->query("SELECT status FROM refills WHERE id = $rid2")->fetchColumn());
    assert_eq('37.3457', $db->query("SELECT credit FROM users WHERE id = $uid")->fetchColumn());
}

function test_admin_topup_and_correction()
{
    $db = migrated_db();
    $uid = (int)$db->query("SELECT id FROM users WHERE username = '4917000002'")->fetchColumn();
    $a = new SinitAdmin($db, 1);
    $a->topUp($uid, '25,50', 'cash in shop', 'cash');
    $a->topUp($uid, '-0.6', 'correction', 'correction');
    assert_eq('25.0000', $db->query("SELECT credit FROM users WHERE id = $uid")->fetchColumn());
    assert_eq(2, (int)$db->query("SELECT COUNT(*) FROM refills WHERE user_id = $uid AND status = 'confirmed' AND created_by = 1")->fetchColumn());
    foreach (['0', 'x', '1e3'] as $bad) {
        try { $a->topUp($uid, $bad, ''); throw new Exception("accepted $bad"); } catch (InvalidArgumentException $e) {}
    }
    try { $a->topUp(9999, '5', ''); throw new Exception('unknown user'); } catch (InvalidArgumentException $e) {}
}

function test_admin_users_and_sip_accounts()
{
    $db = migrated_db();
    $a = new SinitAdmin($db, 1);
    $id = $a->saveUser(['username' => '4917011111', 'firstname' => 'New', 'email' => 'new@example.org', 'password' => 'longenough', 'active' => '1']);
    assert_true((new SinitPortal($db, []))->authenticate('4917011111', 'longenough', '1.1.1.1') !== null);
    $sid = $a->saveSip(['user_id' => $id, 'name' => '4917011111', 'callerid' => '4917011111', 'codecs' => 'alaw;ULAW all', 'active' => '1']);
    $sip = $db->query("SELECT * FROM sip_accounts WHERE id = $sid")->fetch();
    assert_eq('alaw,ulaw', $sip['codecs']);
    assert_eq(20, strlen($sip['secret']), 'random secret');
    $a->saveSip(['id' => $sid, 'user_id' => $id, 'name' => '4917011111', 'secret' => '', 'callerid' => 'X', 'codecs' => 'gsm', 'active' => '1']);
    assert_eq($sip['secret'], $db->query("SELECT secret FROM sip_accounts WHERE id = $sid")->fetchColumn(), 'empty secret keeps the old one');

    $bad = [
        [['username' => '4917000001', 'password' => 'longenough'], 'duplicate username'],
        [['username' => 'a b', 'password' => 'longenough'], 'space in username'],
        [['username' => 'x1', 'password' => 'short'], 'short password'],
        [['username' => 'x2'], 'new user without password'],
        [['id' => 1, 'username' => 'root', 'active' => '1'], 'admin demotes self'],
    ];
    foreach ($bad as $case) {
        try { $a->saveUser($case[0]); throw new Exception('accepted: ' . $case[1]); } catch (InvalidArgumentException $e) {}
    }
    $badSip = [
        ['user_id' => $id, 'name' => '4917000001'],                            // duplicate name
        ['user_id' => $id, 'name' => "evil]\n[x"],
        ['user_id' => $id, 'name' => 'ok1', 'secret' => "abc;defgh"],
        ['user_id' => $id, 'name' => 'ok2', 'callerid' => "x\ny"],
        ['user_id' => 9999, 'name' => 'ok3'],
    ];
    foreach ($badSip as $case) {
        try { $a->saveSip($case); throw new Exception('accepted SIP ' . json_encode($case)); } catch (InvalidArgumentException $e) {}
    }
}

function test_admin_rates()
{
    $db = migrated_db();
    $a = new SinitAdmin($db, 1);
    $t = (int)$db->query('SELECT id FROM trunks')->fetchColumn();
    $id = $a->saveRate(['prefix' => '44', 'destination' => 'UK', 'price_per_min' => '0.05', 'trunk_id' => $t, 'active' => '1']);
    assert_eq('0.0500', $db->query("SELECT price_per_min FROM rates WHERE id = $id")->fetchColumn());
    foreach ([['prefix' => '0044'], ['prefix' => '491'], ['prefix' => '45', 'price_per_min' => '-1'], ['prefix' => '46', 'trunk_id' => 999]] as $case) {
        try {
            $a->saveRate($case + ['destination' => 'x', 'price_per_min' => '0.1', 'trunk_id' => $t]);
            throw new Exception('accepted rate ' . json_encode($case));
        } catch (InvalidArgumentException $e) {}
    }
}

function test_sip_config_generation()
{
    $db = migrated_db();
    $g = new SinitSipConfig($db, 'sinitphone');
    $users = $g->usersConf();
    assert_true(strpos($users, "[4917000001]\ntype=friend\n") !== false, $users);
    assert_true(strpos($users, "secret=sipsecret1\n") !== false);
    assert_true(strpos($users, "context=sinitphone\n") !== false);
    assert_true(strpos($users, "disallow=all\nallow=gsm\nallow=alaw\nallow=ulaw\n") !== false);
    assert_true(strpos($users, '[4917000003]') === false, 'inactive customer has no peer');
    $trunks = $g->trunksConf();
    assert_true(strpos($trunks, "[voicetrading.com]\ntype=peer\nhost=sip.voicetrading.com\n") !== false, $trunks);
    assert_true(strpos($trunks, "insecure=port,invite\n") !== false);
    assert_true(strpos($trunks, "defaultuser=vtuser\nfromuser=sinitphone\nfromdomain=voicetrading.com\n") !== false, $trunks);
    assert_eq(1, substr_count($g->registerConf(), 'register =>'));
    assert_true(strpos($g->registerConf(), "register => vtuser:vtsecret@sip.voicetrading.com/vtuser\n") !== false);

    $dir = sys_get_temp_dir() . '/spsip' . getmypid();
    @mkdir($dir);
    $paths = ['sip_users_conf' => "$dir/u.conf", 'sip_trunks_conf' => "$dir/t.conf", 'sip_register_conf' => "$dir/r.conf"];
    assert_eq(3, count($g->write($paths)));
    assert_eq(0, count($g->write($paths)), 'unchanged files are not rewritten');
    array_map('unlink', glob("$dir/*"));
    rmdir($dir);

    // A trunk reached by host name only (how MagnusBilling uses voicetrading.com): no peer, no register line.
    $db->exec("UPDATE trunks SET define_peer = 0");
    assert_true(strpos($g->trunksConf(), '[voicetrading.com]') === false);
    assert_eq(0, substr_count($g->registerConf(), 'register =>'));
    $migrated = (new MbillingMigration(db_pdo('sp_test_mbilling'), $db, []))->run();
    assert_eq('0', (string)$db->query('SELECT define_peer FROM trunks')->fetchColumn(), 're-migration keeps define_peer');

    $db->exec("UPDATE sip_accounts SET secret = 'a\nb' WHERE name = '4917000001'");
    try { $g->usersConf(); throw new Exception('newline accepted'); } catch (InvalidArgumentException $e) {}
}

function test_portal_registration_respects_switch_and_rate_limit()
{
    $db = migrated_db();
    // Disabled by default.
    $off = new SinitPortal($db, []);
    try {
        $off->register(['username' => '4917099901', 'password' => 'validpass1'], '5.5.5.5');
        throw new Exception('accepted when disabled');
    } catch (InvalidArgumentException $e) {
    }

    $p = new SinitPortal($db, ['allow_registration' => true, 'register_max_attempts' => 2, 'register_window_seconds' => 3600]);
    $u = $p->register([
        'username' => '+49 178 095678123',
        'password' => 'validpass1',
        'firstname' => 'Max',
        'lastname' => 'Mustermann',
        'email' => 'max@example.org',
    ], '5.5.5.5');
    assert_eq('49178095678123', $u['username']);
    assert_eq('0.0000', $u['credit']);
    assert_eq(0, (int)$u['is_admin']);
    $sip = $p->sipAccount($u['id']);
    assert_eq('49178095678123', $sip['name']);
    assert_eq('validpass1', $sip['secret']);
    assert_true($p->authenticate('49178095678123', 'validpass1', '5.5.5.5') !== null, 'new user can log in');
    assert_true($p->authenticate('0178 095678123', 'validpass1', '5.5.5.5') !== null, 'login with national phone format');

    // Duplicate phone number in different formatting fails (and consumes 2nd attempt on 5.5.5.5).
    try {
        $p->register(['username' => '0178095678123', 'password' => 'validpass1'], '5.5.5.5');
        throw new Exception('accepted duplicate');
    } catch (InvalidArgumentException $e) {
    }
    // 3rd attempt from same IP is rate-limited.
    try {
        $p->register(['username' => '4917099902', 'password' => 'validpass1'], '5.5.5.5');
        throw new Exception('not rate-limited');
    } catch (SinitTooManyAttempts $e) {
    }
    // Login on same IP is still allowed (separate bucket).
    assert_true($p->authenticate('49178095678123', 'validpass1', '5.5.5.5') !== null);
    // Invalid phone number or weak / SIP-unsafe passwords rejected on another IP.
    try {
        $p->register(['username' => 'not-a-phone', 'password' => 'validpass1'], '6.6.6.6');
        throw new Exception('accepted non-phone');
    } catch (InvalidArgumentException $e) {
    }
    foreach (['short', 'has space1', 'bad;semi1'] as $badPw) {
        try {
            $p->register(['username' => '4917099903', 'password' => $badPw], '6.6.6.6');
            throw new Exception("accepted password $badPw");
        } catch (InvalidArgumentException $e) {
        }
    }
}
