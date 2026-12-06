<?php
/**
 * sinitPHONE API on the sinitphone database (replaces the MagnusBilling proxy).
 * Same actions and JSON as before so installed apps keep working: login, user_info, call, balance,
 * manual_refill. Each needs username + password (POST; failed logins are rate-limited) or a portal session.
 * Passwordless sign-in / registration (app 2.2, portal): verify_methods, verify_start, verify_finish, logout.
 * magnusbillingApi.php includes this file, so the old URL keeps working.
 */
require_once __DIR__ . '/sinitphone_bootstrap.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function api_respond($status, array $payload = [])
{
    $payload['status'] = $status;
    echo json_encode($payload);
    exit;
}

function api_param($key)
{
    $v = $_POST[$key] ?? $_GET[$key] ?? '';
    return is_string($v) ? $v : '';
}

try {
    if (sinitphone_config('require_https') !== false && !sinitphone_is_https()) {
        api_respond('error', ['message' => 'HTTPS required']);
    }
    $action = trim(api_param('action')) ?: 'balance';
    if ($action === 'register') {
        // Password registration (app 2.1) is replaced by verify_start/verify_finish.
        api_respond('error', ['message' => 'Please update the sinitPHONE app to register.']);
    }
    if ($action === 'verify_methods') {
        $portal = new SinitPortal(sinitphone_db(), sinitphone_config());
        api_respond('success', ['data' => $portal->verifyMethods()]);
    }
    if ($action === 'verify_start') {
        $portal = new SinitPortal(sinitphone_db(), sinitphone_config());
        $in = [];
        foreach (['username', 'method', 'client', 'email', 'firstname', 'lastname'] as $k) {
            $in[$k] = is_string($_POST[$k] ?? null) ? $_POST[$k] : '';
        }
        try {
            $res = $portal->startVerification($in, $_SERVER['REMOTE_ADDR'] ?? '');
        } catch (InvalidArgumentException $e) {
            api_respond('error', ['message' => $e->getMessage()]);
        } catch (SinitTooManyAttempts $e) {
            api_respond('error', ['message' => $e->getMessage()]);
        } catch (SinitMailFailed $e) {
            api_respond('error', ['message' => $e->getMessage()]);
        }
        api_respond('success', ['data' => $res]);
    }
    if ($action === 'verify_finish') {
        $db = sinitphone_db();
        $cfg = sinitphone_config();
        $portal = new SinitPortal($db, $cfg);
        $token = is_string($_POST['token'] ?? null) ? $_POST['token'] : '';
        $code = is_string($_POST['code'] ?? null) ? $_POST['code'] : '';
        try {
            $res = $portal->finishVerification($token, $code, $_SERVER['REMOTE_ADDR'] ?? '');
        } catch (InvalidArgumentException $e) {
            api_respond('error', ['message' => $e->getMessage()]);
        } catch (SinitTooManyAttempts $e) {
            api_respond('error', ['message' => $e->getMessage()]);
        }
        if ($res['status'] !== 'verified') {
            api_respond('success', ['verify_status' => 'pending']);
        }
        if ($res['sip_changed']) {
            sinitphone_reload_sip($db, $cfg);
        }
        $payload = ['verify_status' => 'verified', 'purpose' => $res['purpose'], 'data' => $portal->userData($res['user'])];
        if ($res['session'] !== null) {
            // The portal never needs the SIP secret.
            unset($payload['data']['sip-password']);
            $payload['session'] = $res['session'];
            $payload['calls'] = $portal->calls($res['user']['id'], 10);
        }
        api_respond('success', $payload);
    }
    if ($action === 'logout') {
        $portal = new SinitPortal(sinitphone_db(), sinitphone_config());
        $portal->endPortalSession(is_string($_POST['session'] ?? null) ? $_POST['session'] : '');
        api_respond('success', []);
    }
    if (!in_array($action, ['login', 'user_info', 'call', 'balance', 'manual_refill'], true)) {
        api_respond('error', ['message' => 'Unknown action']);
    }
    $db = sinitphone_db();
    $portal = new SinitPortal($db, sinitphone_config());
    $session = is_string($_POST['session'] ?? null) ? $_POST['session'] : '';
    if ($session !== '') {
        // Web portal signed in by e-mail code / call.
        $user = $portal->sessionUser($session);
        if (!$user) {
            api_respond('error', ['message' => 'Session expired, please sign in again', 'session_expired' => true]);
        }
    } else {
        // Credentials only from the POST body, never from the URL (it ends up in access logs).
        $username = is_string($_POST['username'] ?? null) ? trim($_POST['username']) : '';
        $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
        if ($username === '' || $password === '') {
            api_respond('error', ['message' => 'Credentials required']);
        }
        try {
            $user = $portal->authenticate($username, $password, $_SERVER['REMOTE_ADDR'] ?? '');
        } catch (SinitTooManyAttempts $e) {
            api_respond('error', ['message' => $e->getMessage()]);
        }
        if (!$user) {
            api_respond('error', ['message' => 'Invalid credentials']);
        }
    }

    switch ($action) {
        case 'login':
        case 'user_info':
            $peer = null;
            $sip = $portal->sipAccount($user['id']);
            if ($sip && is_array(sinitphone_config('ami'))) {
                try {
                    $peer = (new SinitAmi(sinitphone_config('ami'), 1.0))->sipPeer($sip['name']);
                } catch (Exception $e) {
                    $peer = null; // status is cosmetic; never fail the login because of it
                }
            }
            $payload = ['data' => $portal->userData($user, $peer)];
            if ($session !== '') {
                unset($payload['data']['sip-password']);
            }
            if ($action === 'login') {
                $payload['calls'] = $portal->calls($user['id'], 10);
            }
            api_respond('success', $payload);
            break;

        case 'call':
            api_respond('success', ['data' => $portal->calls($user['id'], 20)]);
            break;

        case 'balance':
            api_respond('success', ['balance' => SinitBilling::fromUnits(SinitBilling::toUnits($user['credit']))]);
            break;

        case 'manual_refill':
            try {
                $portal->requestRefill($user['id'], api_param('amount'), 'PayPal');
            } catch (InvalidArgumentException $e) {
                api_respond('error', ['message' => $e->getMessage()]);
            }
            api_respond('success', ['message' => 'Notification sent.']);
            break;
    }
} catch (Exception $e) {
    error_log('sinitphone api: ' . $e->getMessage());
    api_respond('error', ['message' => 'Server error, please try again later']);
}
