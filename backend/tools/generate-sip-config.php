<?php
/**
 * Writes the chan_sip files from the sinitphone database (paths from config 'asterisk').
 *   php generate-sip-config.php            write changed files (does NOT reload Asterisk)
 *   php generate-sip-config.php --print    print all three files instead
 */
require_once __DIR__ . '/../lib/bootstrap.php';

$cfg = sinitphone_config('asterisk');
$gen = new SinitSipConfig(sinitphone_db(), $cfg['user_context'] ?? 'sinitphone', (sinitphone_config('verify') ?? [])['trunk'] ?? '');
try {
    if (in_array('--print', $argv, true)) {
        echo "### {$cfg['sip_users_conf']}\n", $gen->usersConf(), "\n### {$cfg['sip_trunks_conf']}\n", $gen->trunksConf(),
            "\n### {$cfg['sip_register_conf']}\n", $gen->registerConf();
        exit(0);
    }
    $written = $gen->write($cfg);
    echo $written ? 'Written: ' . implode(', ', $written) . "\n" : "Unchanged\n";
} catch (Exception $e) {
    fwrite(STDERR, 'ERROR: ' . $e->getMessage() . "\n");
    exit(1);
}
