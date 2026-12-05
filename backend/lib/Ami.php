<?php
/**
 * Minimal Asterisk Manager Interface client: peer status and "sip reload".
 * Needs an AMI user with read=system,call and write=system,command (see README, Phase 6 replaces the
 * MagnusBilling "magnus" user with one for us).
 */
class SinitAmi
{
    private $sock;

    /** @throws RuntimeException */
    public function __construct(array $cfg, $timeout = 2.0)
    {
        $errno = 0;
        $errstr = '';
        $this->sock = @fsockopen($cfg['host'] ?? '127.0.0.1', (int)($cfg['port'] ?? 5038), $errno, $errstr, $timeout);
        if (!$this->sock) {
            throw new RuntimeException("AMI connect failed: $errstr");
        }
        stream_set_timeout($this->sock, (int)ceil($timeout));
        fgets($this->sock); // "Asterisk Call Manager/x.y"
        $r = $this->action(['Action' => 'Login', 'Username' => $cfg['user'] ?? '', 'Secret' => $cfg['secret'] ?? '', 'Events' => 'off']);
        if (strcasecmp($r['Response'] ?? '', 'Success') !== 0) {
            throw new RuntimeException('AMI login failed: ' . ($r['Message'] ?? 'no response'));
        }
    }

    public function __destruct()
    {
        if ($this->sock) {
            @fwrite($this->sock, "Action: Logoff\r\n\r\n");
            @fclose($this->sock);
        }
    }

    /** Sends one action and returns the first response block as key => value (Output lines joined). */
    public function action(array $fields)
    {
        $msg = '';
        foreach ($fields as $k => $v) {
            $msg .= $k . ': ' . str_replace(["\r", "\n"], '', (string)$v) . "\r\n";
        }
        fwrite($this->sock, $msg . "\r\n");
        $resp = [];
        while (($line = fgets($this->sock)) !== false) {
            $line = rtrim($line, "\r\n");
            if ($line === '') {
                if ($resp) {
                    break;
                }
                continue;
            }
            $pos = strpos($line, ':');
            if ($pos === false) {
                $resp['Output'] = (isset($resp['Output']) ? $resp['Output'] . "\n" : '') . $line;
                continue;
            }
            $key = substr($line, 0, $pos);
            $val = ltrim(substr($line, $pos + 1));
            if ($key === 'Output') {
                $resp['Output'] = (isset($resp['Output']) ? $resp['Output'] . "\n" : '') . $val;
            } else {
                $resp[$key] = $val;
            }
        }
        return $resp;
    }

    /** chan_sip peer status, e.g. ['status' => 'OK (23 ms)', 'useragent' => 'Linphone…', 'registered' => true]. */
    public function sipPeer($name)
    {
        $r = $this->action(['Action' => 'SIPshowpeer', 'Peer' => $name]);
        $status = (string)($r['Status'] ?? '');
        $addr = (string)($r['Address-IP'] ?? '');
        return [
            'status' => $status,
            'useragent' => (string)($r['SIP-Useragent'] ?? ''),
            'latency' => preg_match('/\((\d+) ms\)/', $status, $m) ? $m[1] : '0',
            'registered' => (stripos($status, 'OK') === 0 || stripos($status, 'LAGGED') === 0
                || ($addr !== '' && $addr !== '(null)' && $addr !== '0.0.0.0')),
        ];
    }

    public function command($cmd)
    {
        return $this->action(['Action' => 'Command', 'Command' => $cmd]);
    }
}
