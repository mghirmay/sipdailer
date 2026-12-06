<?php
/**
 * Generates the chan_sip configuration from the database (replaces MagnusBilling's sip_magnus_user.conf,
 * sip_magnus.conf and sip_magnus_register.conf). Everything chan_sip-specific lives here, so the later move to
 * Asterisk 22 + PJSIP only needs a PJSIP version of this class.
 */
class SinitSipConfig
{
    /** @var PDO */ private $db;
    private $context;
    private $verifyTrunk;

    /** $verifyTrunk: name of the trunk whose incoming calls are phone-number verifications (or ''). */
    public function __construct(PDO $db, $userContext = 'sinitphone', $verifyTrunk = '')
    {
        $this->db = $db;
        $this->context = $userContext;
        $this->verifyTrunk = (string)$verifyTrunk;
    }

    /** Throws if a value could break out of its config line (newline, comment, section header). */
    public static function value($v, $what)
    {
        $v = (string)$v;
        if (preg_match('/[\r\n;\[\]]/', $v)) {
            throw new InvalidArgumentException("Invalid character in $what");
        }
        return $v;
    }

    public static function validPeerName($name)
    {
        return (bool)preg_match('/^[A-Za-z0-9_.+@-]{1,80}$/', (string)$name);
    }

    private static function allowLines($codecs)
    {
        $out = "disallow=all\n";
        foreach (preg_split('/[,\s]+/', (string)$codecs, -1, PREG_SPLIT_NO_EMPTY) as $c) {
            if (preg_match('/^[a-z0-9_]+$/i', $c)) {
                $out .= 'allow=' . strtolower($c) . "\n";
            }
        }
        return $out;
    }

    private static function header($what)
    {
        return "; $what — generated from the sinitphone database by SinitSipConfig. DO NOT EDIT:\n"
            . "; changes are overwritten. Edit in the admin page or run tools/generate-sip-config.php.\n\n";
    }

    /** Peers for all active SIP accounts of active customers (inactive ones simply don't exist for Asterisk). */
    public function usersConf()
    {
        $rows = $this->db->query('SELECT s.*, u.username FROM sip_accounts s JOIN users u ON u.id = s.user_id
            WHERE s.active = 1 AND u.active = 1 ORDER BY s.name')->fetchAll();
        $out = self::header('SIP accounts');
        foreach ($rows as $s) {
            if (!self::validPeerName($s['name'])) {
                throw new InvalidArgumentException("Invalid SIP name: {$s['name']}");
            }
            $out .= '[' . $s['name'] . "]\n"
                . "type=friend\n"
                . 'defaultuser=' . $s['name'] . "\n"
                . 'secret=' . self::value($s['secret'], 'secret') . "\n"
                . 'host=' . self::value($s['host'] ?: 'dynamic', 'host') . "\n"
                . 'context=' . self::value($this->context, 'context') . "\n"
                . 'nat=' . self::value($s['nat'] ?: 'force_rport,comedia', 'nat') . "\n"
                . ($s['callerid'] !== '' ? 'callerid=' . self::value($s['callerid'], 'callerid') . "\n" : '')
                . 'accountcode=' . self::value($s['username'], 'username') . "\n"
                . "directmedia=no\n"
                . "dtmfmode=rfc2833\n"
                . "qualify=yes\n"
                . self::allowLines($s['codecs'])
                . "\n";
        }
        return $out;
    }

    /** Outbound trunk peers. Inbound calls from the provider go to [sinitphone-from-trunk] (hang up; no DIDs). */
    public function trunksConf()
    {
        $out = self::header('Trunks');
        foreach ($this->db->query('SELECT * FROM trunks WHERE active = 1 AND define_peer = 1 ORDER BY name') as $t) {
            if (!self::validPeerName($t['name'])) {
                throw new InvalidArgumentException("Invalid trunk name: {$t['name']}");
            }
            $out .= '[' . $t['name'] . "]\n"
                . "type=peer\n"
                . 'host=' . self::value($t['host'], 'host') . "\n"
                . ($t['username'] !== '' ? 'defaultuser=' . self::value($t['username'], 'username') . "\n" : '')
                . (($t['fromuser'] !== '' || $t['username'] !== '')
                    ? 'fromuser=' . self::value($t['fromuser'] !== '' ? $t['fromuser'] : $t['username'], 'fromuser') . "\n" : '')
                . ($t['fromdomain'] !== '' ? 'fromdomain=' . self::value($t['fromdomain'], 'fromdomain') . "\n" : '')
                . ($t['secret'] !== '' ? 'secret=' . self::value($t['secret'], 'secret') . "\n" : '')
                . "insecure=port,invite\n"
                . 'context=' . ($this->verifyTrunk !== '' && $t['name'] === $this->verifyTrunk ? 'sinitphone-verify' : 'sinitphone-from-trunk') . "\n"
                . "directmedia=no\n"
                . "qualify=yes\n"
                . self::allowLines($t['codecs'])
                . "\n";
        }
        return $out;
    }

    /** "register =>" lines for trunks that need to register (voicetrading.com does). */
    public function registerConf()
    {
        $out = self::header('Trunk registrations');
        foreach ($this->db->query('SELECT * FROM trunks WHERE active = 1 AND define_peer = 1 AND register = 1 ORDER BY name') as $t) {
            $user = self::value($t['username'], 'username');
            $secret = self::value($t['secret'], 'secret');
            if (preg_match('/[:@\/]/', $user . $secret)) {
                throw new InvalidArgumentException("Trunk {$t['name']}: ':', '@' or '/' in username/secret can't be used in a register line");
            }
            $out .= 'register => ' . $user . ':' . $secret . '@' . self::value($t['host'], 'host') . '/' . $user . "\n";
        }
        return $out;
    }

    /**
     * Writes the three files (only those whose content changed). Returns the list of written paths.
     * Files are written in place (the web server may only have write access to the files, not /etc/asterisk).
     */
    public function write(array $paths)
    {
        $written = [];
        $files = [
            $paths['sip_users_conf'] => $this->usersConf(),
            $paths['sip_trunks_conf'] => $this->trunksConf(),
            $paths['sip_register_conf'] => $this->registerConf(),
        ];
        foreach ($files as $path => $content) {
            if (is_file($path) && file_get_contents($path) === $content) {
                continue;
            }
            if (file_put_contents($path, $content, LOCK_EX) === false) {
                throw new RuntimeException("Cannot write $path");
            }
            $written[] = $path;
        }
        return $written;
    }
}
