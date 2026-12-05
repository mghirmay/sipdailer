<?php
/**
 * MagnusBilling API Gateway - Enhanced for Android & Web
 */

ob_start();
error_reporting(E_ALL);
ini_set('display_errors', 0);

header('Content-Type: application/json');

// ROLLBACK COPY: the MagnusBilling-backed API (Phase 0 version). tools/rollback.sh copies it back to
// /var/www/html/webAPI/magnusbillingApi.php; it needs that directory's config.php and vendor/.
$configFile = __DIR__ . '/config.php';
$libFile = __DIR__ . '/vendor/magnussolution/magnusbilling-api/src/magnusBilling.php';

if (!file_exists($configFile)) {
    ob_end_clean();
    die(json_encode(['status' => 'error', 'message' => 'Missing config.php']));
}

require_once $configFile;
require_once $libFile;

use magnusbilling\api\MagnusBilling;

function sendResponse($status, $payload = []) {
    $payload['status'] = $status;
    if (ob_get_length()) ob_end_clean();
    echo json_encode($payload);
    exit;
}

function requestString($key, $default = '') {
    $v = $_REQUEST[$key] ?? $default;
    return is_string($v) ? trim($v) : $default;
}

$action = requestString('action', 'balance');
$username = requestString('username');
$password = $_REQUEST['password'] ?? '';
if (!is_string($password)) $password = '';

try {
    $magnus = new MagnusBilling(MAGNUS_API_KEY, MAGNUS_API_SECRET);
    $magnus->public_url = MAGNUS_BASE_URL;

    // Common function to fetch user and SIP details
    function getFullUserData($magnus, $username) {
        $magnus->clearFilter();
        $magnus->setFilter('username', $username, 'eq');
        $result = $magnus->read('user');

        if (!isset($result['rows']) || empty($result['rows'])) {
            $magnus->clearFilter();
            $magnus->setFilter('email', $username, 'eq');
            $result = $magnus->read('user');
        }

        if (isset($result['rows']) && !empty($result['rows'])) {
            $user = $result['rows'][0];
            
            // Try to find SIP account using multiple strategies
            $sipResult = null;
            
            // 1. By id_user
            $magnus->clearFilter();
            $magnus->setFilter('id_user', $user['id'], 'eq');
            $res = $magnus->read('sip');
            if (isset($res['rows']) && !empty($res['rows'])) {
                $sipResult = $res;
            } else {
                // 2. By name matching username
                $magnus->clearFilter();
                $magnus->setFilter('name', $user['username'], 'eq');
                $res = $magnus->read('sip');
                if (isset($res['rows']) && !empty($res['rows'])) {
                    $sipResult = $res;
                } else {
                    // 3. By accountcode matching username
                    $magnus->clearFilter();
                    $magnus->setFilter('accountcode', $user['username'], 'eq');
                    $res = $magnus->read('sip');
                    if (isset($res['rows']) && !empty($res['rows'])) {
                        $sipResult = $res;
                    }
                }
            }
            
            $sipDetails = [
                'name' => $user['username'],
                'callerid' => ($user['firstname'] ?? '') . ' ' . ($user['lastname'] ?? ''),
                'accountcode' => $user['accountcode'] ?? 'N/A',
                'useragent' => 'None',
                'lastms' => '0',
                'fullcontact' => '',
                'ipaddr' => '',
                'lineStatus' => 'UNKNOWN',
                'regseconds' => 0,
                'secret' => '',
                'isRegistered' => false
            ];
            
            if ($sipResult && isset($sipResult['rows']) && !empty($sipResult['rows'])) {
                $bestSip = null;
                $isRegistered = false;

                foreach ($sipResult['rows'] as $s) {
                    $statusStr = strtoupper($s['lineStatus'] ?? '');
                    $regSecs = (int)($s['regseconds'] ?? 0);
                    $ip = $s['ipaddr'] ?? '';
                    $ms = (int)($s['lastms'] ?? 0);
                    
                    $registered = (
                        strpos($statusStr, 'OK') !== false || 
                        strpos($statusStr, 'LAGGED') !== false ||
                        !empty($s['fullcontact']) || 
                        (!empty($ip) && $ip !== '0.0.0.0') ||
                        $ms > 0 ||
                        $regSecs > time()
                    );
                    
                    if ($registered || $bestSip === null) {
                        $bestSip = $s;
                        $isRegistered = $registered;
                        if ($isRegistered) break; // Use the first registered one found
                    }
                }

                if ($bestSip) {
                    $sipDetails['name'] = $bestSip['name'] ?? $sipDetails['name'];
                    $sipDetails['callerid'] = $bestSip['callerid'] ?? $sipDetails['callerid'];
                    $sipDetails['accountcode'] = $bestSip['accountcode'] ?? $sipDetails['accountcode'];
                    $sipDetails['useragent'] = $bestSip['useragent'] ?? 'Inactive';
                    $sipDetails['lastms'] = $bestSip['lastms'] ?? '0';
                    $sipDetails['fullcontact'] = $bestSip['fullcontact'] ?? '';
                    $sipDetails['ipaddr'] = $bestSip['ipaddr'] ?? '';
                    $sipDetails['lineStatus'] = $bestSip['lineStatus'] ?? 'UNKNOWN';
                    $sipDetails['regseconds'] = $bestSip['regseconds'] ?? 0;
                    $sipDetails['secret'] = $bestSip['secret'] ?? $bestSip['sippasswd'] ?? '';
                    $sipDetails['isRegistered'] = $isRegistered;
                }
            }

            return [
                'user' => $user,
                'sip' => $sipDetails
            ];
        }
        return null;
    }

    /**
     * Every action needs a valid username + password. Returns the user/SIP data or ends the request.
     * (Before 2026-12 only `login` checked the password; `user_info` leaked the SIP secret to anyone
     * who knew a customer's phone number.)
     */
    function requireAuth($magnus, $username, $password) {
        if ($username === '' || $password === '') {
            sendResponse('error', ['message' => 'Credentials required']);
        }
        $fullData = getFullUserData($magnus, $username);
        if ($fullData) {
            $stored = (string)($fullData['user']['password'] ?? '');
            if ($stored !== '' && (hash_equals($stored, $password) || hash_equals(strtolower($stored), md5($password)))) {
                return $fullData;
            }
        }
        sendResponse('error', ['message' => 'Invalid credentials']);
    }

    switch ($action) {
        case 'login':
            $fullData = requireAuth($magnus, $username, $password);
            $user = $fullData['user'];
            $sipDetails = $fullData['sip'];

            // Fetch Call History
            $calls = [];
            try {
                $magnus->clearFilter();
                $magnus->setFilter('id_user', $user['id'], 'eq');
                $callRes = $magnus->read('call');
                $calls = $callRes['rows'] ?? [];
                usort($calls, function($a, $b) {
                    return strtotime($b['starttime'] ?? 0) - strtotime($a['starttime'] ?? 0);
                });
                $calls = array_slice($calls, 0, 10);
            } catch (Exception $e) {}

            sendResponse('success', [
                'data' => [
                    'firstname' => $user['firstname'] ?? 'User',
                    'lastname' => $user['lastname'] ?? '',
                    'email' => $user['email'] ?? '',
                    'credit' => $user['credit'] ?? '0.00',
                    'accountcode' => $sipDetails['accountcode'],
                    'sip-username' => $sipDetails['name'],
                    'sip-password' => $sipDetails['secret'],
                    'auth-name' => $sipDetails['name'],
                    'useragent' => $sipDetails['useragent'],
                    'latency' => $sipDetails['lastms'],
                    'sip-status' => $sipDetails['isRegistered'] ? 'Registered' : 'Offline',
                    'callerid' => $sipDetails['callerid']
                ],
                'calls' => $calls
            ]);
            break;

        case 'user_info':
            $fullData = requireAuth($magnus, $username, $password);
            $user = $fullData['user'];
            $sipDetails = $fullData['sip'];
            sendResponse('success', [
                'data' => [
                    'firstname' => $user['firstname'],
                    'lastname' => $user['lastname'],
                    'email' => $user['email'],
                    'credit' => $user['credit'],
                    'accountcode' => $sipDetails['accountcode'],
                    'sip-username' => $sipDetails['name'],
                    'sip-password' => $sipDetails['secret'],
                    'callerid' => $sipDetails['callerid'],
                    'sip-status' => $sipDetails['isRegistered'] ? 'Registered' : 'Offline'
                ]
            ]);
            break;

        case 'call': // Specific for Android history refresh
            $fullData = requireAuth($magnus, $username, $password);
            $magnus->clearFilter();
            $magnus->setFilter('id_user', $fullData['user']['id'], 'eq');
            $callRes = $magnus->read('call');
            $calls = $callRes['rows'] ?? [];
            usort($calls, function($a, $b) {
                return strtotime($b['starttime'] ?? 0) - strtotime($a['starttime'] ?? 0);
            });
            sendResponse('success', ['data' => array_slice($calls, 0, 20)]);
            break;

        case 'balance':
            $fullData = requireAuth($magnus, $username, $password);
            sendResponse('success', ['balance' => $fullData['user']['credit']]);
            break;

        case 'manual_refill':
            // Only records a *pending* request. Creating a MagnusBilling refill here would add credit
            // immediately, before anyone has checked that the PayPal payment arrived.
            $fullData = requireAuth($magnus, $username, $password);
            $amount = filter_var($_REQUEST['amount'] ?? '', FILTER_VALIDATE_FLOAT);
            if ($amount === false || $amount < 25 || $amount > 500) {
                sendResponse('error', ['message' => 'Minimum refill is 25 Euro']);
            }
            $entry = [
                'time' => date('c'),
                'user_id' => $fullData['user']['id'],
                'username' => $fullData['user']['username'],
                'amount' => round($amount, 2),
                'method' => 'PayPal QR',
                'status' => 'pending',
                'ip' => $_SERVER['REMOTE_ADDR'] ?? '',
            ];
            $logFile = defined('REFILL_REQUEST_LOG') ? REFILL_REQUEST_LOG : '/var/lib/sinitphone/refill-requests.log';
            $saved = @file_put_contents($logFile, json_encode($entry) . "\n", FILE_APPEND | LOCK_EX) !== false;
            if (defined('ADMIN_EMAIL') && ADMIN_EMAIL) {
                @mail(ADMIN_EMAIL, 'sinitPHONE refill request: ' . $entry['username'],
                    "Pending refill request (check PayPal, then add the credit manually):\n\n" . print_r($entry, true));
                $saved = true;
            }
            if (!$saved) {
                error_log('sinitphone refill request could not be stored: ' . json_encode($entry));
                sendResponse('error', ['message' => 'Could not store the request, please contact support.']);
            }
            sendResponse('success', ['message' => 'Notification sent.']);
            break;

        default:
            sendResponse('error', ['message' => 'Unknown action']);
    }
} catch (Exception $e) {
    sendResponse('error', ['message' => $e->getMessage()]);
}
