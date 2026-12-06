<?php
require_once __DIR__ . '/../migrate/migrate-from-mbilling.php';

function migrate_fixture(array $opts = [])
{
    list($src, $dst) = fresh_test_dbs();
    $m = new MbillingMigration($src, $dst, $opts);
    return [$src, $dst, $m->run()];
}

function test_migration_copies_everything()
{
    list($src, $dst, $res) = migrate_fixture();
    $users = $dst->query('SELECT * FROM users ORDER BY mbilling_id')->fetchAll();
    assert_eq(4, count($users));
    assert_eq('root', $users[0]['username']);
    assert_eq('1', (string)$users[0]['is_admin']);
    assert_eq('0', (string)$users[1]['is_admin']);
    assert_eq('12.3457', $users[1]['credit'], 'credit rounded to 4 places');
    assert_eq('0', (string)$users[3]['active']);
    assert_true(SinitPasswords::verify('plainpw1', $users[1]['password_hash']));
    assert_true(SinitPasswords::verify('password', $users[2]['password_hash']));
    assert_eq('mbilling', $users[1]['password_source']);

    $sip = $dst->query('SELECT s.*, u.username FROM sip_accounts s JOIN users u ON u.id = s.user_id ORDER BY s.mbilling_id')->fetchAll();
    assert_eq(3, count($sip), 'orphan SIP account skipped');
    assert_eq('sipsecret1', $sip[0]['secret']);
    assert_eq('4917000001', $sip[0]['username']);
    assert_eq('g729', $sip[1]['codecs'], 'g711 is not a chan_sip codec');
    assert_eq('gsm,alaw,ulaw', $sip[2]['codecs'], '"all" replaced by default');
    assert_eq('0', (string)$sip[2]['active'], 'inactive user → inactive SIP');

    $trunks = $dst->query('SELECT * FROM trunks')->fetchAll();
    assert_eq(1, count($trunks), 'only the voicetrading trunk');
    assert_eq('voicetrading.com', $trunks[0]['name']);
    assert_eq('00000', $trunks[0]['dial_prefix']);
    assert_eq('vtuser', $trunks[0]['username']);
    assert_eq('1', (string)$trunks[0]['register']);

    $rates = $dst->query('SELECT prefix, price_per_min, min_seconds, increment_seconds FROM rates ORDER BY prefix')->fetchAll();
    assert_eq(5, count($rates), 'only StandardPlan rates');
    assert_eq(['prefix' => '251', 'price_per_min' => '0.2100', 'min_seconds' => 1, 'increment_seconds' => 1], $rates[0]);
    assert_eq('0.1000', $rates[4]['price_per_min']);

    $calls = $dst->query('SELECT * FROM calls ORDER BY mbilling_id')->fetchAll();
    assert_eq(3, count($calls), 'call of unknown user skipped');
    assert_eq('0.0350', $calls[0]['cost']);
    assert_eq('Germany Mobile', $calls[0]['destination']);
    assert_eq('ANSWER', $calls[0]['hangup_cause']);
    assert_eq(600, (int)$calls[1]['seconds']);

    $refills = $dst->query('SELECT status, amount FROM refills ORDER BY mbilling_id')->fetchAll();
    assert_eq([['status' => 'confirmed', 'amount' => '25.0000'], ['status' => 'pending', 'amount' => '30.0000']], $refills);

    assert_eq($res['report']['credit total mbilling'], $res['report']['credit total sinitphone']);
    assert_eq('61.4457', $res['report']['credit total sinitphone']);
}

function test_migration_is_idempotent_and_updates_balances()
{
    list($src, $dst) = migrate_fixture();
    $src->exec("UPDATE pkg_user SET credit = 5.5 WHERE username = '4917000001'");
    $src->exec("INSERT INTO pkg_cdr (id, id_user, id_trunk, id_prefix, src, calledstation, starttime, sessiontime, sessionbill, terminatecauseid)
        VALUES (105, 2, 1, 5, '4917000001', '491709999999', '2026-12-01 10:00:00', 60, 0.1, 1)");
    // Customer has already logged in to the new system and got a new hash: must survive a re-run.
    $dst->exec("UPDATE users SET password_hash = '" . SinitPasswords::hash('newpw') . "', password_source = 'local' WHERE username = '4917000002'");
    // Password changed in MagnusBilling for a customer who hasn't logged in to the new system yet.
    $src->exec("UPDATE pkg_user SET password = 'changedpw' WHERE username = '4917000003'");

    (new MbillingMigration($src, $dst, []))->run();
    assert_eq(4, (int)$dst->query('SELECT COUNT(*) FROM users')->fetchColumn());
    assert_eq(3, (int)$dst->query('SELECT COUNT(*) FROM sip_accounts')->fetchColumn());
    assert_eq(5, (int)$dst->query('SELECT COUNT(*) FROM rates')->fetchColumn());
    assert_eq(4, (int)$dst->query('SELECT COUNT(*) FROM calls')->fetchColumn());
    assert_eq('5.5000', $dst->query("SELECT credit FROM users WHERE username = '4917000001'")->fetchColumn());
    assert_true(SinitPasswords::verify('newpw', $dst->query("SELECT password_hash FROM users WHERE username = '4917000002'")->fetchColumn()));
    assert_true(SinitPasswords::verify('changedpw', $dst->query("SELECT password_hash FROM users WHERE username = '4917000003'")->fetchColumn()));
}

function test_migration_dry_run_writes_nothing()
{
    list($src, $dst) = fresh_test_dbs();
    $res = (new MbillingMigration($src, $dst, ['dry_run' => true]))->run();
    assert_eq(4, $res['report']['users inserted']);
    assert_eq(0, (int)$dst->query('SELECT COUNT(*) FROM users')->fetchColumn());
}

function test_migration_refuses_after_cutover()
{
    list($src, $dst) = fresh_test_dbs();
    $dst->exec("INSERT INTO meta (k, v) VALUES ('cutover_at', '2026-12-20 03:00:00')");
    try {
        (new MbillingMigration($src, $dst, []))->run();
        throw new Exception('should have refused');
    } catch (RuntimeException $e) {
        assert_true(strpos($e->getMessage(), 'Cutover already happened') !== false, $e->getMessage());
    }
}

function test_migration_imports_refill_log_once()
{
    list($src, $dst) = fresh_test_dbs();
    $log = tempnam(sys_get_temp_dir(), 'refill');
    file_put_contents($log, json_encode(['time' => '2026-12-06T10:00:00+01:00', 'user_id' => 2, 'username' => '4917000001', 'amount' => 30, 'method' => 'PayPal QR', 'status' => 'pending']) . "\n"
        . json_encode(['user_id' => 99, 'amount' => 25]) . "\nnot json\n");
    $res = (new MbillingMigration($src, $dst, ['refill_log' => $log]))->run();
    (new MbillingMigration($src, $dst, ['refill_log' => $log]))->run();
    unlink($log);
    assert_eq(1, (int)$dst->query("SELECT COUNT(*) FROM refills WHERE request_key IS NOT NULL")->fetchColumn());
    assert_eq(3, count($res['warnings']), implode('; ', $res['warnings']));
}

function test_migration_needs_plan_choice_when_customers_differ()
{
    list($src, $dst) = fresh_test_dbs();
    $src->exec("UPDATE pkg_user SET id_plan = 2 WHERE id = 3");
    try {
        (new MbillingMigration($src, $dst, []))->run();
        throw new Exception('should have refused');
    } catch (RuntimeException $e) {
        assert_true(strpos($e->getMessage(), '--plan-id') !== false, $e->getMessage());
    }
    $res = (new MbillingMigration($src, $dst, ['plan_id' => 1]))->run();
    assert_eq(5, $res['report']['rates upserted']);
}

function test_migration_overrides_billing_blocks_to_per_minute()
{
    list($src, $dst) = migrate_fixture(['rate_min_seconds' => 60, 'rate_increment_seconds' => 60]);
    $rates = $dst->query('SELECT min_seconds, increment_seconds FROM rates')->fetchAll();
    foreach ($rates as $r) {
        assert_eq(60, (int)$r['min_seconds']);
        assert_eq(60, (int)$r['increment_seconds']);
    }
}
