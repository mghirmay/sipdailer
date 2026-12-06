#!/usr/bin/env php
<?php
/**
 * sinitPHONE call AGI (replaces MagnusBilling's mbilling.php). Install on the server:
 *   install -m 755 sinitphone.php /var/lib/asterisk/agi-bin/sinitphone.php
 * and set SINITPHONE_LIB below if the backend lib/ lives elsewhere than /opt/sinitphone/lib.
 *
 * Called twice per call from asterisk/extensions_sinitphone.conf:
 *   AGI(sinitphone.php,route)  – before Dial: checks account, rate and credit, sets SP_* variables
 *   AGI(sinitphone.php,bill)   – in the hangup handler: records the call and deducts the cost
 *   AGI(sinitphone.php,verify) – [sinitphone-verify]: a customer called the verification number; confirms the
 *                                open phone-number verification for the caller ID (the call is never answered)
 */

$lib = getenv('SINITPHONE_LIB') ?: '/opt/sinitphone/lib';
require_once $lib . '/bootstrap.php';
require_once $lib . '/Agi.php';
require_once $lib . '/CallRouter.php';

const SP_BILL_VARS = ['SP_RESULT', 'SP_USER_ID', 'SP_SIP', 'SP_DIALED', 'SP_NUMBER', 'SP_STARTED', 'SP_RATE_ID',
    'SP_TRUNK_ID', 'SP_PRICE', 'SP_MIN_SEC', 'SP_INC_SEC', 'SP_DEST', 'UNIQUEID', 'DIALSTATUS', 'ANSWEREDTIME'];

$agi = new SinitAgi();
$mode = $argv[1] ?? 'route';

try {
    if ($mode === 'verify') {
        $cfg = sinitphone_config();
        $trunk = (string)($cfg['verify']['trunk'] ?? '');
        $peer = (string)$agi->get('CHANNEL(peername)');
        $caller = (string)$agi->get('CALLERID(num)');
        // Only calls that really came in over the verification trunk count (caller ID from the phone network).
        if ($trunk === '' || $peer !== $trunk) {
            $agi->verbose("sinitphone verify: ignored call from peer '$peer'", 1);
            $agi->set('SP_VERIFY', 'wrong_peer');
        } else {
            $result = (new SinitPortal(sinitphone_db(), $cfg))->confirmCallVerification($caller);
            $agi->verbose("sinitphone verify $caller: $result", 2);
            $agi->set('SP_VERIFY', $result);
        }
        exit(0);
    }
    $router = new SinitCallRouter(sinitphone_db(), sinitphone_config());
    if ($mode === 'route') {
        $peer = $agi->get('CHANNEL(peername)');
        $vars = $router->route((string)$peer, (string)($agi->env['agi_extension'] ?? ''));
        $sounds = (array)sinitphone_config('sounds');
        $soundFor = ['no_rate' => 'no_rate', 'no_credit' => 'no_credit', 'inactive' => 'inactive', 'unknown_peer' => 'inactive'];
        if ($vars['SP_RESULT'] !== 'ok') {
            $key = $soundFor[$vars['SP_RESULT']] ?? 'no_rate';
            $vars['SP_SOUND'] = $sounds[$key] ?? 'ss-noservice';
            $vars['SP_SOUND_BUSY'] = $sounds['busy_limit'] ?? 'all-circuits-busy-now';
        } else {
            $vars['SP_SOUND_BUSY'] = $sounds['busy_limit'] ?? 'all-circuits-busy-now';
        }
        foreach ($vars as $k => $v) {
            $agi->set($k, $v);
        }
        $agi->verbose("sinitphone route $peer -> {$vars['SP_DIALED']}: {$vars['SP_RESULT']}"
            . (isset($vars['SP_LIMIT_MS']) ? ' limit ' . ($vars['SP_LIMIT_MS'] / 1000) . 's' : ''), 2);
    } elseif ($mode === 'bill') {
        $v = [];
        foreach (SP_BILL_VARS as $name) {
            $val = $agi->get($name);
            if ($val !== null) {
                $v[$name] = $val;
            }
        }
        if (!isset($v['ANSWEREDTIME']) || $v['ANSWEREDTIME'] === '') {
            $billsec = $agi->get('CDR(billsec)');
            if ($billsec !== null) {
                $v['ANSWEREDTIME'] = $billsec;
            }
        }
        try {
            $r = $router->bill($v);
            $agi->verbose("sinitphone bill {$v['UNIQUEID']}: {$r['seconds']}s cost {$r['cost']}" . ($r['billed'] ? '' : ' (not billed)'), 2);
        } catch (Exception $e) {
            // Never lose a call: keep everything needed to bill it by hand.
            @file_put_contents('/var/log/asterisk/sinitphone-billing-errors.log',
                json_encode(['time' => date('c'), 'error' => $e->getMessage(), 'vars' => $v]) . "\n", FILE_APPEND | LOCK_EX);
            throw $e;
        }
    }
} catch (Exception $e) {
    error_log('sinitphone AGI ' . $mode . ': ' . $e->getMessage());
    if ($mode === 'route') {
        $agi->set('SP_RESULT', 'error');
        $agi->set('SP_SOUND', 'ss-noservice');
    }
    $agi->verbose('sinitphone AGI error: ' . $e->getMessage(), 1);
}
