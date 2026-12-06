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

/** mail_fn that records messages instead of sending them. */
function capture_mail(array &$sent)
{
    return static function ($to, $subject, $body, $headers) use (&$sent) {
        $sent[] = ['to' => $to, 'subject' => $subject, 'body' => $body, 'headers' => $headers];
        return true;
    };
}

function code_from(array $mail)
{
    if (!preg_match('/code: (\d{6})/', $mail['body'], $m)) {
        throw new Exception('no code in mail');
    }
    return $m[1];
}

function verify_portal(PDO $db, array &$sent, array $extra = [])
{
    return new SinitPortal($db, $extra + [
        'allow_registration' => true,
        'verify' => ['number' => '+49 711 9999999', 'trunk' => 'sipgate'],
        'mail_fn' => capture_mail($sent),
    ]);
}

function expect_invalid(callable $fn, $what)
{
    try {
        $fn();
    } catch (InvalidArgumentException $e) {
        return $e->getMessage();
    }
    throw new Exception("not rejected: $what");
}

function test_registration_by_call_creates_verified_account_with_random_secret()
{
    $db = migrated_db();
    $sent = [];
    $p = verify_portal($db, $sent);
    assert_eq(['call' => true, 'verify_number' => '+49 711 9999999', 'email' => true, 'registration' => true], $p->verifyMethods());

    $r = $p->startVerification(['username' => '+49 178 095678123', 'method' => 'call', 'client' => 'app',
        'email' => 'max@example.org', 'firstname' => 'Max', 'lastname' => 'Mustermann'], '5.5.5.5');
    assert_eq('register', $r['purpose']);
    assert_eq('+49 711 9999999', $r['verify_number']);
    assert_true(preg_match('/^[0-9a-f]{32}$/', $r['token']) === 1, 'token');
    assert_eq(['status' => 'pending'], $p->finishVerification($r['token'], '', '5.5.5.5'), 'waiting for call');
    assert_eq(0, (int)$db->query("SELECT COUNT(*) FROM users WHERE username = '49178095678123'")->fetchColumn(), 'no account yet');

    // The call from another number does nothing; the call from the number confirms.
    assert_eq('none', $p->confirmCallVerification('+491709999999'));
    assert_eq('invalid', $p->confirmCallVerification('anonymous'));
    assert_eq('verified', $p->confirmCallVerification('0178095678123'));

    $f = $p->finishVerification($r['token'], '', '5.5.5.5');
    assert_eq('verified', $f['status']);
    assert_true($f['sip_changed'], 'SIP config must be reloaded');
    assert_eq(null, $f['session'], 'app gets no portal session');
    $u = $f['user'];
    assert_eq('49178095678123', $u['username']);
    assert_eq('0.0000', $u['credit']);
    assert_eq(1, (int)$u['phone_verified']);
    $sip = $p->sipAccount($u['id']);
    assert_true(preg_match('/^[0-9a-f]{24}$/', $sip['secret']) === 1, 'random SIP secret');
    assert_eq('Max Mustermann', $sip['callerid']);
    // The app logs in to the API with the SIP secret.
    assert_true($p->authenticate('49178095678123', $sip['secret'], '5.5.5.5') !== null, 'API login with secret');
    assert_eq($sip['secret'], $p->userData($u)['sip-password']);

    // Welcome mail.
    assert_eq(1, count($sent));
    assert_eq('max@example.org', $sent[0]['to']);
    assert_eq('Welcome to sinitPHONE', $sent[0]['subject']);
    assert_true(strpos($sent[0]['body'], 'Hello Max,') === 0);
    assert_true(strpos($sent[0]['body'], 'https://synitlabs.de/webAPI/login.php') !== false, 'portal link');
    assert_true(strpos($sent[0]['body'], 'synitlab@gmail.com') !== false, 'support address');
    assert_true(strpos($sent[0]['headers'], 'Reply-To: synitlab@gmail.com') !== false);
    assert_true(strpos($sent[0]['body'], $sip['secret']) === false, 'secret never mailed');

    // Token is single use.
    expect_invalid(function () use ($p, $r) { $p->finishVerification($r['token'], '', '5.5.5.5'); }, 'reused token');
    // Unknown token.
    expect_invalid(function () use ($p) { $p->finishVerification(str_repeat('a', 32), '', '5.5.5.5'); }, 'unknown token');
}

function test_registration_validation()
{
    $db = migrated_db();
    $sent = [];
    $p = verify_portal($db, $sent, ['verify' => ['number' => '+49 711 9999999', 'max_attempts' => 50]]);
    $base = ['username' => '4917099904', 'method' => 'call', 'client' => 'app', 'email' => 'new@example.org'];
    foreach (['', 'not-an-email', "a@b.org\nBcc: x@y.org", 'BEA@example.org'] as $bad) {
        expect_invalid(function () use ($p, $base, $bad) { $p->startVerification(['email' => $bad] + $base, '6.6.6.6'); }, "e-mail '$bad'");
    }
    expect_invalid(function () use ($p, $base) { $p->startVerification(['username' => 'not-a-phone'] + $base, '6.6.6.6'); }, 'non-phone');
    expect_invalid(function () use ($p, $base) { $p->startVerification(['firstname' => "Ma\nx"] + $base, '6.6.6.6'); }, 'control char in name');
    expect_invalid(function () use ($p, $base) { $p->startVerification(['firstname' => 'Max;evil'] + $base, '6.6.6.6'); }, 'config char in name');
    expect_invalid(function () use ($p, $base) { $p->startVerification(['method' => 'sms'] + $base, '6.6.6.6'); }, 'unknown method');
    // With call verification set up, new accounts can't use e-mail.
    expect_invalid(function () use ($p, $base) { $p->startVerification(['method' => 'email'] + $base, '6.6.6.6'); }, 'register by e-mail');
    // Registration switched off.
    $off = verify_portal($db, $sent, ['allow_registration' => false, 'verify' => ['number' => '+49 711 9999999', 'max_attempts' => 50]]);
    expect_invalid(function () use ($off, $base) { $off->startVerification($base, '6.6.6.7'); }, 'registration off');
    // Call verification not configured.
    $nocall = verify_portal($db, $sent, ['verify' => ['number' => '', 'max_attempts' => 50]]);
    expect_invalid(function () use ($nocall, $base) { $nocall->startVerification($base, '6.6.6.8'); }, 'call off');
    assert_eq(0, count($sent), 'nothing mailed');
}

function test_registration_by_email_when_no_call_number_hides_caller_id()
{
    $db = migrated_db();
    $sent = [];
    $p = verify_portal($db, $sent, ['verify' => ['number' => '']]);
    $r = $p->startVerification(['username' => '4917099905', 'method' => 'email', 'client' => 'app', 'email' => 'Eve@Example.org'], '6.6.6.6');
    assert_eq('Ev*@Example.org', $r['email_hint']);
    assert_eq(1, count($sent));
    assert_eq('Eve@Example.org', $sent[0]['to']);
    $code = code_from($sent[0]);
    assert_eq(['status' => 'pending'], $p->finishVerification($r['token'], '', '6.6.6.6'));
    $wrong = $code === '000000' ? '111111' : '000000';
    expect_invalid(function () use ($p, $r, $wrong) { $p->finishVerification($r['token'], $wrong, '6.6.6.6'); }, 'wrong code');
    $f = $p->finishVerification($r['token'], $code, '6.6.6.6');
    assert_eq('verified', $f['status']);
    assert_eq(0, (int)$f['user']['phone_verified'], 'number not confirmed');
    $stored = $db->query('SELECT code_hash FROM verifications')->fetchColumn();
    assert_eq(false, $stored, 'verification deleted');

    // Outgoing calls of this account hide the caller ID; confirmed accounts don't.
    $db->exec("UPDATE users SET credit = 5 WHERE username = '4917099905'");
    $router = new SinitCallRouter($db, []);
    assert_eq('1', $router->route('4917099905', '00491701234567')['SP_HIDE_CID']);
    assert_eq('0', $router->route('4917000001', '00491701234567')['SP_HIDE_CID']);
    $show = new SinitCallRouter($db, ['hide_unverified_caller_id' => false]);
    assert_eq('0', $show->route('4917099905', '00491701234567')['SP_HIDE_CID'], 'switched off');
    // Signing in later by call confirms the number.
    $p2 = verify_portal($db, $sent);
    $r2 = $p2->startVerification(['username' => '4917099905', 'method' => 'call', 'client' => 'app'], '6.6.6.6');
    assert_eq('login', $r2['purpose']);
    $p2->confirmCallVerification('+4917099905');
    $f2 = $p2->finishVerification($r2['token'], '', '6.6.6.6');
    assert_eq(1, (int)$f2['user']['phone_verified']);
    assert_eq('0', $router->route('4917099905', '00491701234567')['SP_HIDE_CID']);
}

function test_app_sign_in_rotates_secret()
{
    $db = migrated_db();
    $sent = [];
    $p = verify_portal($db, $sent);
    $old = $p->sipAccount($db->query("SELECT id FROM users WHERE username = '4917000001'")->fetchColumn())['secret'];

    // By call (existing phone-number account, password from MagnusBilling).
    $r = $p->startVerification(['username' => '0170 00001', 'method' => 'call', 'client' => 'app'], '7.7.7.1');
    assert_eq('login', $r['purpose']);
    assert_eq('verified', $p->confirmCallVerification('4917000001'));
    $f = $p->finishVerification($r['token'], '', '7.7.7.1');
    assert_true($f['sip_changed']);
    $new = $p->sipAccount($f['user']['id'])['secret'];
    assert_true($new !== $old, 'new secret');
    assert_eq(null, $p->authenticate('4917000001', 'plainpw1', '7.7.7.9'), 'old password no longer works');
    assert_true($p->authenticate('4917000001', $new, '7.7.7.9') !== null);

    // By e-mail code (sign in with the e-mail address).
    $sent = [];
    $r = $p->startVerification(['username' => 'BEA@example.org', 'method' => 'email', 'client' => 'app'], '7.7.7.2');
    assert_eq('login', $r['purpose']);
    assert_eq('bea@example.org', $sent[0]['to'], 'code goes to the stored address');
    $f = $p->finishVerification($r['token'], code_from($sent[0]), '7.7.7.2');
    assert_eq('4917000002', $f['user']['username']);
    assert_true($p->authenticate('4917000002', $p->sipAccount($f['user']['id'])['secret'], '7.7.7.9') !== null);

    // Call sign-in needs the phone number; e-mail sign-in needs an address on the account.
    expect_invalid(function () use ($p) { $p->startVerification(['username' => 'bea@example.org', 'method' => 'call', 'client' => 'app'], '7.7.7.3'); }, 'call with e-mail');
    $db->exec("UPDATE users SET email = '' WHERE username = '4917000001'");
    $msg = expect_invalid(function () use ($p) { $p->startVerification(['username' => '4917000001', 'method' => 'email', 'client' => 'app'], '7.7.7.3'); }, 'no e-mail');
    assert_true(strpos($msg, 'synitlab@gmail.com') !== false, 'points to support');
    // Disabled account.
    expect_invalid(function () use ($p) { $p->startVerification(['username' => '4917000003', 'method' => 'call', 'client' => 'app'], '7.7.7.3'); }, 'inactive');
}

function test_portal_sign_in_gives_session_and_keeps_secret()
{
    $db = migrated_db();
    $sent = [];
    $p = verify_portal($db, $sent);
    $uid = $db->query("SELECT id FROM users WHERE username = '4917000002'")->fetchColumn();
    $secret = $p->sipAccount($uid)['secret'];
    $r = $p->startVerification(['username' => '4917000002', 'method' => 'email', 'client' => 'portal'], '8.8.8.1');
    $f = $p->finishVerification($r['token'], code_from($sent[0]), '8.8.8.1');
    assert_eq(false, $f['sip_changed'], 'portal sign-in must not log the phone out');
    assert_eq($secret, $p->sipAccount($uid)['secret']);
    assert_true(preg_match('/^[0-9a-f]{48}$/', $f['session']) === 1, 'session token');
    assert_eq('4917000002', $p->sessionUser($f['session'])['username']);
    assert_eq(null, $p->sessionUser('garbage'));
    assert_eq(null, $p->sessionUser(str_repeat('0', 48)));
    $p->endPortalSession($f['session']);
    assert_eq(null, $p->sessionUser($f['session']), 'logged out');

    // Expired session.
    $s2 = $p->createPortalSession($uid);
    $db->exec('UPDATE portal_sessions SET expires_at = NOW() - INTERVAL 1 SECOND');
    assert_eq(null, $p->sessionUser($s2));
    // Disabled user.
    $s3 = $p->createPortalSession($uid);
    $db->exec("UPDATE users SET active = 0 WHERE id = $uid");
    assert_eq(null, $p->sessionUser($s3));
}

function test_call_verification_is_never_ambiguous()
{
    $db = migrated_db();
    $sent = [];
    $p = verify_portal($db, $sent);
    $victim = $p->startVerification(['username' => '4917000001', 'method' => 'call', 'client' => 'app'], '9.9.9.1');
    $attacker = $p->startVerification(['username' => '4917000001', 'method' => 'call', 'client' => 'app'], '9.9.9.2');
    assert_eq('ambiguous', $p->confirmCallVerification('4917000001'), 'two open: confirm none');
    assert_eq(['status' => 'pending'], $p->finishVerification($attacker['token'], '', '9.9.9.2'));
    assert_eq(['status' => 'pending'], $p->finishVerification($victim['token'], '', '9.9.9.1'));
    // Expired verifications don't count and can't be finished.
    $db->exec('UPDATE verifications SET expires_at = NOW() - INTERVAL 1 SECOND');
    assert_eq('none', $p->confirmCallVerification('4917000001'));
    expect_invalid(function () use ($p, $victim) { $p->finishVerification($victim['token'], '', '9.9.9.1'); }, 'expired');
}

function test_email_code_guessing_and_send_failure()
{
    $db = migrated_db();
    $sent = [];
    $p = verify_portal($db, $sent);
    $r = $p->startVerification(['username' => '4917000002', 'method' => 'email', 'client' => 'app'], '4.4.4.1');
    $code = code_from($sent[0]);
    $wrong = $code === '000000' ? '111111' : '000000';
    for ($i = 0; $i < 5; $i++) {
        try { $p->finishVerification($r['token'], $wrong, '4.4.4.1'); } catch (InvalidArgumentException $e) {}
    }
    expect_invalid(function () use ($p, $r, $code) { $p->finishVerification($r['token'], $code, '4.4.4.1'); }, 'code after 5 wrong guesses');
    assert_true(strpos($db->query("SELECT code_hash FROM verifications")->fetchColumn() ?: '', $code) === false);

    $failing = new SinitPortal($db, ['mail_fn' => static function () { return false; }]);
    try {
        $failing->startVerification(['username' => '4917000002', 'method' => 'email', 'client' => 'app'], '4.4.4.2');
        throw new Exception('send failure hidden');
    } catch (SinitMailFailed $e) {
        assert_true(strpos($e->getMessage(), 'synitlab@gmail.com') !== false);
    }
    assert_eq(0, (int)$db->query('SELECT COUNT(*) FROM verifications')->fetchColumn(), 'nothing left after failed send');
}

function test_verification_rate_limits()
{
    $db = migrated_db();
    $sent = [];
    $p = verify_portal($db, $sent, ['verify' => ['number' => '+49 711 9999999', 'max_attempts' => 2]]);
    // Per number, whatever the IP.
    $p->startVerification(['username' => '4917000001', 'method' => 'call', 'client' => 'app'], '3.3.3.1');
    $p->startVerification(['username' => '4917000001', 'method' => 'call', 'client' => 'app'], '3.3.3.2');
    try { $p->startVerification(['username' => '+4917000001', 'method' => 'call', 'client' => 'app'], '3.3.3.3'); throw new Exception('number not limited'); }
    catch (SinitTooManyAttempts $e) {}
    // Per IP (2 x max_attempts), whatever the number.
    $p->startVerification(['username' => '4917000002', 'method' => 'call', 'client' => 'app'], '3.3.3.9');
    for ($i = 0; $i < 3; $i++) {
        try { $p->startVerification(['username' => '491700009' . $i, 'method' => 'call', 'client' => 'app', 'email' => "x$i@example.org"], '3.3.3.9'); }
        catch (InvalidArgumentException $e) {}
    }
    try { $p->startVerification(['username' => '4917000099', 'method' => 'call', 'client' => 'app', 'email' => 'y@example.org'], '3.3.3.9'); throw new Exception('IP not limited'); }
    catch (SinitTooManyAttempts $e) {}
    // Doesn't lock normal logins.
    assert_true($p->authenticate('4917000001', 'plainpw1', '3.3.3.9') !== null);
}

function test_verify_trunk_lands_in_verify_context()
{
    $db = migrated_db();
    $db->exec("INSERT INTO trunks (name, host, username, secret, register, define_peer) VALUES ('sipgate', 'sipgate.de', '1234567e0', 'pw', 1, 1)");
    $conf = (new SinitSipConfig($db, 'sinitphone', 'sipgate'))->trunksConf();
    assert_true(strpos($conf, "[sipgate]\ntype=peer\nhost=sipgate.de") !== false);
    assert_true(preg_match('/\[sipgate\][^\[]*context=sinitphone-verify/s', $conf) === 1, 'sipgate -> verify');
    $other = (new SinitSipConfig($db, 'sinitphone', ''))->trunksConf();
    assert_true(strpos($other, 'sinitphone-verify') === false, 'off without verify trunk');
}

function settings_form(array $over = [])
{
    return $over + [
        'allow_registration' => '1', 'hide_unverified_caller_id' => '1', 'verify__number' => '',
        'verify__max_attempts' => '5', 'verify__ttl_seconds' => '600', 'login_max_attempts' => '8',
        'portal_session_seconds' => '43200', 'max_concurrent_calls' => '1', 'max_call_seconds' => '7200',
        'min_refill' => '25', 'max_refill' => '500', 'support_email' => 'synitlab@gmail.com',
    ];
}

function test_admin_settings_override_config_file()
{
    $db = migrated_db();
    $file = ['db' => ['dsn' => 'secret'], 'allow_registration' => true, 'hide_unverified_caller_id' => true,
        'verify' => ['number' => '', 'trunk' => 'sipgate', 'max_attempts' => 5, 'ttl_seconds' => 600],
        'login_max_attempts' => 8, 'portal_session_seconds' => 43200, 'max_concurrent_calls' => 1,
        'max_call_seconds' => 7200, 'min_refill' => 25, 'max_refill' => 500, 'support_email' => 'synitlab@gmail.com'];
    assert_eq($file, SinitSettings::apply($file, $db), 'nothing stored: file applies');

    // Same values as the file: nothing stored.
    assert_eq([], SinitSettings::save($db, settings_form(), $file, $file));
    assert_eq([], SinitSettings::stored($db));

    // Change two settings, one nested.
    $changed = SinitSettings::save($db, settings_form(['hide_unverified_caller_id' => null, 'verify__number' => '+49 711 1234567']), $file, $file);
    assert_eq(['hide_unverified_caller_id', 'verify.number'], $changed);
    assert_eq(['hide_unverified_caller_id' => false, 'verify.number' => '+49 711 1234567'], SinitSettings::stored($db));
    $cfg = SinitSettings::apply($file, $db);
    assert_eq(false, $cfg['hide_unverified_caller_id']);
    assert_eq('+49 711 1234567', $cfg['verify']['number']);
    assert_eq('sipgate', $cfg['verify']['trunk'], 'other nested keys kept');
    assert_eq(['dsn' => 'secret'], $cfg['db']);

    // The override really changes call routing and the portal.
    $db->exec("UPDATE users SET phone_verified = 0 WHERE username = '4917000001'");
    assert_eq('0', (new SinitCallRouter($db, $cfg))->route('4917000001', '00491701234567')['SP_HIDE_CID']);
    assert_eq('1', (new SinitCallRouter($db, $file))->route('4917000001', '00491701234567')['SP_HIDE_CID']);
    assert_eq(true, (new SinitPortal($db, $cfg))->verifyMethods()['call']);

    // Back to the file value: the override is deleted.
    SinitSettings::save($db, settings_form(['verify__number' => '+49 711 1234567']), $file, $cfg);
    assert_eq(['verify.number' => '+49 711 1234567'], SinitSettings::stored($db));
    SinitSettings::reset($db);
    assert_eq([], SinitSettings::stored($db));

    // Validation: all or nothing; unknown keys (e.g. db) can't be set.
    foreach ([['max_concurrent_calls' => '0'], ['max_call_seconds' => 'abc'], ['verify__number' => '0711; drop'],
              ['support_email' => 'nope'], ['min_refill' => '600']] as $bad) {
        try {
            SinitSettings::save($db, settings_form($bad), $file, $file);
            throw new Exception('accepted ' . json_encode($bad));
        } catch (InvalidArgumentException $e) {
        }
    }
    SinitSettings::save($db, settings_form(['db' => 'evil', 'login_max_attempts' => '9']), $file, $file);
    assert_eq(['login_max_attempts' => 9], SinitSettings::stored($db));
    try { SinitSettings::validate('db', 'x'); throw new Exception('db settable'); } catch (InvalidArgumentException $e) {}
    // A stored row for an unknown name is ignored.
    $db->exec("INSERT INTO meta (k, v) VALUES ('setting.db', '\"evil\"')");
    assert_eq(['dsn' => 'secret'], SinitSettings::apply($file, $db)['db']);
}

function test_admin_sets_phone_verified()
{
    $db = migrated_db();
    $admin = (int)$db->query("SELECT id FROM users WHERE username = 'root'")->fetchColumn();
    $a = new SinitAdmin($db, $admin);
    $uid = (int)$db->query("SELECT id FROM users WHERE username = '4917000001'")->fetchColumn();
    $a->saveUser(['id' => $uid, 'username' => '4917000001', 'active' => '1']);
    assert_eq('0', (string)$db->query("SELECT phone_verified FROM users WHERE id = $uid")->fetchColumn());
    $a->saveUser(['id' => $uid, 'username' => '4917000001', 'active' => '1', 'phone_verified' => '1']);
    assert_eq('1', (string)$db->query("SELECT phone_verified FROM users WHERE id = $uid")->fetchColumn());
}

function test_admin_settings_missing_file_keys_use_builtin_defaults()
{
    $db = migrated_db();
    $file = ['db' => []]; // a config file that sets none of the settings
    assert_eq(true, SinitSettings::effective($file, 'hide_unverified_caller_id'));
    assert_eq(5, SinitSettings::effective($file, 'verify.max_attempts'));
    // Saving the defaults unchanged stores nothing and changes nothing.
    $form = settings_form(['allow_registration' => null]);
    assert_eq([], SinitSettings::save($db, $form, $file, $file));
    assert_eq([], SinitSettings::stored($db));
}
