<?php
require_once __DIR__ . '/../lib/Agi.php';
require_once __DIR__ . '/../lib/CallRouter.php';
require_once __DIR__ . '/../migrate/migrate-from-mbilling.php';

function memstream($s)
{
    $h = fopen('php://memory', 'w+');
    fwrite($h, $s);
    rewind($h);
    return $h;
}

function test_agi_parses_env_and_replies()
{
    $in = memstream("agi_request: sinitphone.php\nagi_extension: 00491701234567\n\n"
        . "200 result=1 (4917000001)\n200 result=0\n200 result=1 (a (b) c)\n");
    $out = fopen('php://memory', 'w+');
    $agi = new SinitAgi($in, $out);
    assert_eq('00491701234567', $agi->env['agi_extension']);
    assert_eq('4917000001', $agi->get('CHANNEL(peername)'));
    assert_eq(null, $agi->get('NOPE'));
    assert_eq('a (b) c', $agi->get('X'));
    rewind($out);
    assert_eq("GET VARIABLE CHANNEL(peername)\nGET VARIABLE NOPE\nGET VARIABLE X\n", stream_get_contents($out));
}

function test_agi_set_quotes_values()
{
    $out = fopen('php://memory', 'w+');
    $agi = new SinitAgi(memstream("\n200 result=1\n"), $out);
    $agi->set('SP_DEST', 'Eritrea "Mobile"');
    rewind($out);
    assert_eq("SET VARIABLE SP_DEST \"Eritrea \\\"Mobile\\\"\"\n", stream_get_contents($out));
}

/** Migrated fixture + router (customer 4917000001 has €12.3457, 4917000002 €0.10, 4917000003 inactive). */
function router_fixture(array $cfg = [])
{
    list($src, $dst) = fresh_test_dbs();
    (new MbillingMigration($src, $dst, []))->run();
    return [$dst, new SinitCallRouter($dst, $cfg + ['max_call_seconds' => 7200, 'min_call_seconds' => 10])];
}

function test_route_ok_german_mobile()
{
    list($db, $r) = router_fixture();
    $v = $r->route('4917000001', '00491701234567');
    assert_eq('ok', $v['SP_RESULT']);
    assert_eq('SIP/voicetrading.com/00000491701234567', $v['SP_DIAL']);
    assert_eq('491701234567', $v['SP_NUMBER']);
    assert_eq('0.1000', $v['SP_PRICE']);
    assert_eq('Germany Mobile', $v['SP_DEST']);
    assert_eq((string)(7200 * 1000), $v['SP_LIMIT_MS'], '€12.35 at €0.10/min is over the 2 h cap');
}

function test_route_limits_call_to_credit()
{
    list($db, $r) = router_fixture();
    $v = $r->route('4917000002', '+251911223344'); // €0.10 at €0.21/min
    assert_eq('ok', $v['SP_RESULT']);
    assert_eq('28000', $v['SP_LIMIT_MS']);
    assert_eq('SIP/voicetrading.com/00000251911223344', $v['SP_DIAL']);
}

function test_route_rejections()
{
    list($db, $r) = router_fixture(['min_call_seconds' => 30]);
    assert_eq('no_credit', $r->route('4917000002', '00251911223344')['SP_RESULT'], '28 s < 30 s minimum');
    assert_eq('no_rate', $r->route('4917000001', '0044201234567')['SP_RESULT']);
    assert_eq('no_rate', $r->route('4917000001', '*111')['SP_RESULT']);
    assert_eq('inactive', $r->route('4917000003', '00491701234567')['SP_RESULT']);
    assert_eq('unknown_peer', $r->route('nobody', '00491701234567')['SP_RESULT']);
    $db->exec("UPDATE rates SET active = 0 WHERE prefix = '491'");
    assert_eq('no_rate', $r->route('4917000001', '00491701234567')['SP_RESULT'], 'inactive rate');
    $db->exec("UPDATE users SET credit = 0 WHERE username = '4917000001'");
    assert_eq('no_credit', $r->route('4917000001', '002917123456')['SP_RESULT']);
}

function test_route_longest_prefix_in_sql()
{
    list($db, $r) = router_fixture();
    $t = $db->query('SELECT id FROM trunks')->fetchColumn();
    $db->exec("INSERT INTO rates (prefix, destination, price_per_min, trunk_id) VALUES ('29188', 'Eritrea other', 0.30, $t)");
    assert_eq('Eritrea Mobile 2', $r->route('4917000001', '0029188051234')['SP_DEST']);
    assert_eq('Eritrea other', $r->route('4917000001', '0029188991234')['SP_DEST']);
}

function test_bill_answered_call_once()
{
    list($db, $r) = router_fixture();
    $v = $r->route('4917000001', '002917123456') + ['UNIQUEID' => '1765000000.42', 'DIALSTATUS' => 'ANSWER', 'ANSWEREDTIME' => '600'];
    $res = $r->bill($v);
    assert_eq(true, $res['billed']);
    assert_eq('2.1000', $res['cost']);
    assert_eq('10.2457', $db->query("SELECT credit FROM users WHERE username = '4917000001'")->fetchColumn());
    $again = $r->bill($v);
    assert_eq(false, $again['billed'], 'second hangup handler run');
    assert_eq('10.2457', $db->query("SELECT credit FROM users WHERE username = '4917000001'")->fetchColumn());
    $call = $db->query("SELECT * FROM calls WHERE uniqueid = '1765000000.42'")->fetch();
    assert_eq('2917123456', $call['called_number']);
    assert_eq('ANSWER', $call['hangup_cause']);
    assert_eq(600, (int)$call['seconds']);
    assert_eq('0.2100', $call['price_per_min']);
    assert_true($call['answered_at'] !== null);
}

function test_bill_unanswered_and_rejected_calls_cost_nothing()
{
    list($db, $r) = router_fixture();
    $r->bill($r->route('4917000001', '00491701234567') + ['UNIQUEID' => 'u1', 'DIALSTATUS' => 'BUSY', 'ANSWEREDTIME' => '']);
    $r->bill($r->route('4917000001', '0044201234567') + ['UNIQUEID' => 'u2', 'ANSWEREDTIME' => '50']);
    $r->bill($r->route('nobody', '00491701234567') + ['UNIQUEID' => 'u3']);
    $rows = $db->query("SELECT uniqueid, hangup_cause, cost, seconds FROM calls WHERE uniqueid IN ('u1','u2','u3') ORDER BY uniqueid")->fetchAll();
    assert_eq([
        ['uniqueid' => 'u1', 'hangup_cause' => 'BUSY', 'cost' => '0.0000', 'seconds' => 0],
        ['uniqueid' => 'u2', 'hangup_cause' => 'NO_RATE', 'cost' => '0.0000', 'seconds' => 0],
    ], $rows, 'unknown peer is not recorded (no user)');
    assert_eq('12.3457', $db->query("SELECT credit FROM users WHERE username = '4917000001'")->fetchColumn());
}

/** Runs the real agi/sinitphone.php with a fake Asterisk on the other end of the pipes. */
function run_agi_script($mode, array $env, array $vars)
{
    $cfgFile = tempnam(sys_get_temp_dir(), 'spcfg');
    $dsn = getenv('SINITPHONE_TEST_DSN') . ';dbname=sp_test_sinitphone;charset=utf8mb4';
    file_put_contents($cfgFile, '<?php return ' . var_export([
        'db' => ['dsn' => $dsn, 'user' => getenv('SINITPHONE_TEST_USER') ?: 'root', 'pass' => getenv('SINITPHONE_TEST_PASS') ?: ''],
        'default_country_code' => '49', 'max_call_seconds' => 7200, 'min_call_seconds' => 10, 'max_concurrent_calls' => 1,
        'sounds' => ['no_rate' => 'snd-no-rate', 'no_credit' => 'snd-no-credit', 'inactive' => 'snd-inactive', 'busy_limit' => 'snd-busy'],
        'verify' => ['number' => '+49 711 9999999', 'trunk' => 'sipgate'],
    ], true) . ';');
    $proc = proc_open([PHP_BINARY, __DIR__ . '/../agi/sinitphone.php', $mode], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes,
        null, ['SINITPHONE_CONFIG' => $cfgFile, 'SINITPHONE_LIB' => realpath(__DIR__ . '/../lib')]);
    foreach ($env as $k => $v) {
        fwrite($pipes[0], "$k: $v\n");
    }
    fwrite($pipes[0], "\n");
    $set = [];
    while (($line = fgets($pipes[1])) !== false) {
        $line = rtrim($line, "\n");
        if (preg_match('/^GET VARIABLE (.+)$/', $line, $m)) {
            fwrite($pipes[0], isset($vars[$m[1]]) ? "200 result=1 ({$vars[$m[1]]})\n" : "200 result=0\n");
        } elseif (preg_match('/^SET VARIABLE (\S+) "(.*)"$/', $line, $m)) {
            $set[$m[1]] = stripslashes($m[2]);
            fwrite($pipes[0], "200 result=1\n");
        } else {
            fwrite($pipes[0], "200 result=1\n");
        }
    }
    $stderr = stream_get_contents($pipes[2]);
    proc_close($proc);
    unlink($cfgFile);
    if (trim($stderr) !== '') {
        throw new Exception("AGI stderr: $stderr");
    }
    return $set;
}

function test_agi_script_end_to_end()
{
    list($db) = router_fixture();
    $set = run_agi_script('route', ['agi_extension' => '00491701234567'], ['CHANNEL(peername)' => '4917000001']);
    assert_eq('ok', $set['SP_RESULT']);
    assert_eq('SIP/voicetrading.com/00000491701234567', $set['SP_DIAL']);

    run_agi_script('bill', [], $set + ['UNIQUEID' => 'e2e.1', 'DIALSTATUS' => 'ANSWER', 'ANSWEREDTIME' => '21']);
    assert_eq('0.0350', $db->query("SELECT cost FROM calls WHERE uniqueid = 'e2e.1'")->fetchColumn());
    assert_eq('12.3107', $db->query("SELECT credit FROM users WHERE username = '4917000001'")->fetchColumn());

    $rej = run_agi_script('route', ['agi_extension' => '0044201234567'], ['CHANNEL(peername)' => '4917000001']);
    assert_eq('no_rate', $rej['SP_RESULT']);
    assert_eq('snd-no-rate', $rej['SP_SOUND']);

    // ANSWEREDTIME missing → falls back to CDR(billsec)
    run_agi_script('bill', [], $set + ['UNIQUEID' => 'e2e.2', 'DIALSTATUS' => 'ANSWER', 'CDR(billsec)' => '60']);
    assert_eq('0.1000', $db->query("SELECT cost FROM calls WHERE uniqueid = 'e2e.2'")->fetchColumn());
    assert_eq('0', $set['SP_HIDE_CID'], 'migrated customer shows caller ID');
}

function test_agi_verify_call()
{
    list($db) = router_fixture();
    $p = new SinitPortal($db, ['verify' => ['number' => '+49 711 9999999', 'trunk' => 'sipgate']]);
    $r = $p->startVerification(['username' => '4917000001', 'method' => 'call', 'client' => 'app'], '1.1.1.1');
    // A call that didn't come in over the verification trunk (e.g. a customer's own SIP peer) is ignored.
    $set = run_agi_script('verify', ['agi_extension' => 's'], ['CHANNEL(peername)' => '4917000002', 'CALLERID(num)' => '+4917000001']);
    assert_eq('wrong_peer', $set['SP_VERIFY']);
    assert_eq(['status' => 'pending'], $p->finishVerification($r['token'], '', '1.1.1.1'));
    $set = run_agi_script('verify', ['agi_extension' => '1234567e0'], ['CHANNEL(peername)' => 'sipgate', 'CALLERID(num)' => '017000001']);
    assert_eq('verified', $set['SP_VERIFY']);
    assert_eq('verified', $p->finishVerification($r['token'], '', '1.1.1.1')['status']);
}
