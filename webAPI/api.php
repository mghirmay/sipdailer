<?php
/**
 * sinitPHONE API on the sinitphone database (replaces the MagnusBilling proxy).
 * Same actions and JSON as before so installed apps keep working: login, user_info, call, balance,
 * manual_refill. Every action needs username + password (POST); failed logins are rate-limited.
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
        if (!sinitphone_config('allow_registration')) {
            api_respond('error', ['message' => 'Registration is not available. Please contact support.']);
        }
        $db = sinitphone_db();
        $cfg = sinitphone_config();
        $portal = new SinitPortal($db, $cfg);
        try {
            $user = $portal->register($_POST, $_SERVER['REMOTE_ADDR'] ?? '');
        } catch (SinitTooManyAttempts $e) {
            api_respond('error', ['message' => $e->getMessage()]);
        } catch (InvalidArgumentException $e) {
            api_respond('error', ['message' => $e->getMessage()]);
        }
        sinitphone_reload_sip($db, $cfg);
        api_respond('success', ['data' => $portal->userData($user)]);
    }
    if ($action === 'forgot_password') {
        $db = sinitphone_db();
        $cfg = sinitphone_config();
        $portal = new SinitPortal($db, $cfg);
        $email = is_string($_POST['email'] ?? null) ? $_POST['email'] : '';
        try {
            $res = $portal->requestPasswordReset($email, $_SERVER['REMOTE_ADDR'] ?? '');
        } catch (SinitTooManyAttempts $e) {
            api_respond('error', ['message' => $e->getMessage()]);
        } catch (InvalidArgumentException $e) {
            api_respond('error', ['message' => $e->getMessage()]);
        } catch (RuntimeException $e) {
            api_respond('error', ['message' => $e->getMessage()]);
        }
        api_respond('success', ['message' => $res['message']]);
    }
    if ($action === 'reset_password') {
        $db = sinitphone_db();
        $cfg = sinitphone_config();
        $portal = new SinitPortal($db, $cfg);
        $email = is_string($_POST['email'] ?? null) ? $_POST['email'] : '';
        $code = is_string($_POST['code'] ?? null) ? $_POST['code'] : '';
        $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
        try {
            $portal->resetPassword($email, $code, $password, $_SERVER['REMOTE_ADDR'] ?? '');
        } catch (SinitTooManyAttempts $e) {
            api_respond('error', ['message' => $e->getMessage()]);
        } catch (InvalidArgumentException $e) {
            api_respond('error', ['message' => $e->getMessage()]);
        }
        sinitphone_reload_sip($db, $cfg);
        api_respond('success', ['message' => 'Password updated. You can now sign in with your new password.']);
    }
    if (!in_array($action, ['login', 'user_info', 'call', 'balance', 'manual_refill'], true)) {
        api_respond('error', ['message' => 'Unknown action']);
    }
    // Credentials only from the POST body, never from the URL (it ends up in access logs).
    $username = is_string($_POST['username'] ?? null) ? trim($_POST['username']) : '';
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
    if ($username === '' || $password === '') {
        api_respond('error', ['message' => 'Credentials required']);
    }

    $db = sinitphone_db();
    $portal = new SinitPortal($db, sinitphone_config());
    try {
        $user = $portal->authenticate($username, $password, $_SERVER['REMOTE_ADDR'] ?? '');
    } catch (SinitTooManyAttempts $e) {
        api_respond('error', ['message' => $e->getMessage()]);
    }
    if (!$user) {
        api_respond('error', ['message' => 'Invalid credentials']);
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
