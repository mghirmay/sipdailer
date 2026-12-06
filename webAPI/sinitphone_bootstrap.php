<?php
/**
 * Loads the sinitPHONE backend library for the web API and the admin page.
 * On the server it lives in /opt/sinitphone/lib (outside the web root, see backend/tools/install.sh);
 * in a checkout of this repo ../backend/lib is used. SINITPHONE_LIB overrides both.
 */
$sinitLibCandidates = array_filter([getenv('SINITPHONE_LIB') ?: null, '/opt/sinitphone/lib', __DIR__ . '/../backend/lib']);
foreach ($sinitLibCandidates as $sinitLibDir) {
    if (is_file($sinitLibDir . '/bootstrap.php')) {
        require_once $sinitLibDir . '/bootstrap.php';
        break;
    }
}
if (!function_exists('sinitphone_config')) {
    http_response_code(500);
    exit('sinitPHONE backend library not found');
}
unset($sinitLibCandidates, $sinitLibDir);

/** True when the request came in over HTTPS (directly or via a local reverse proxy). */
function sinitphone_is_https()
{
    if (!empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    $proxy = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
    return $proxy && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
}

/** Rewrites the chan_sip config files and reloads Asterisk when anything changed. */
function sinitphone_reload_sip(PDO $db, array $cfg)
{
    try {
        $gen = new SinitSipConfig($db, $cfg['asterisk']['user_context'] ?? 'sinitphone', $cfg['verify']['trunk'] ?? '');
        $written = $gen->write($cfg['asterisk']);
    } catch (Exception $e) {
        error_log('sinitphone SIP config: ' . $e->getMessage());
        return ['ok' => false, 'message' => 'Could NOT write the SIP config: ' . $e->getMessage()];
    }
    if (!$written) {
        return ['ok' => true, 'message' => 'SIP config unchanged.'];
    }
    try {
        (new SinitAmi($cfg['ami']))->command('sip reload');
        return ['ok' => true, 'message' => 'SIP config written and reloaded.'];
    } catch (Exception $e) {
        error_log('sinitphone SIP reload: ' . $e->getMessage());
        return ['ok' => false, 'message' => 'SIP config written, but "sip reload" failed: ' . $e->getMessage() . ' — run it by hand.'];
    }
}
