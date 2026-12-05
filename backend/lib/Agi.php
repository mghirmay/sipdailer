<?php
/**
 * Minimal Asterisk Gateway Interface client (only what sinitphone.php needs).
 * Streams are injectable so it can be tested without Asterisk.
 */
class SinitAgi
{
    private $in;
    private $out;
    public $env = [];

    public function __construct($in = null, $out = null)
    {
        $this->in = $in ?: STDIN;
        $this->out = $out ?: STDOUT;
        // Asterisk first sends "agi_xxx: value" lines, terminated by an empty line.
        while (($line = fgets($this->in)) !== false) {
            $line = rtrim($line, "\r\n");
            if ($line === '') {
                break;
            }
            $pos = strpos($line, ':');
            if ($pos !== false) {
                $this->env[substr($line, 0, $pos)] = ltrim(substr($line, $pos + 1));
            }
        }
    }

    /** Sends a command, returns ['code' => 200, 'result' => '1', 'data' => '…'] */
    public function command($cmd)
    {
        fwrite($this->out, $cmd . "\n");
        fflush($this->out);
        $line = fgets($this->in);
        if ($line === false) {
            // Channel gone (HANGUP) – callers treat this like "no value".
            return ['code' => 0, 'result' => '-1', 'data' => ''];
        }
        $line = rtrim($line, "\r\n");
        if (strpos($line, 'HANGUP') === 0) {
            // Asynchronous hangup notification; the real reply follows.
            return $this->readReplyAfterHangup();
        }
        return self::parse($line);
    }

    private function readReplyAfterHangup()
    {
        $line = fgets($this->in);
        return $line === false ? ['code' => 0, 'result' => '-1', 'data' => ''] : self::parse(rtrim($line, "\r\n"));
    }

    public static function parse($line)
    {
        $r = ['code' => (int)substr($line, 0, 3), 'result' => '', 'data' => ''];
        if (preg_match('/result=(-?\S*)/', $line, $m)) {
            $r['result'] = $m[1];
        }
        $open = strpos($line, '(');
        $close = strrpos($line, ')');
        if ($open !== false && $close !== false && $close > $open) {
            $r['data'] = substr($line, $open + 1, $close - $open - 1);
        }
        return $r;
    }

    /** Returns the variable's value, or null if it isn't set. Works for functions too: CHANNEL(peername). */
    public function get($name)
    {
        $r = $this->command('GET VARIABLE ' . $name);
        return ($r['code'] === 200 && $r['result'] === '1') ? $r['data'] : null;
    }

    public function set($name, $value)
    {
        $value = str_replace(['\\', '"', "\n", "\r"], ['\\\\', '\\"', ' ', ' '], (string)$value);
        return $this->command('SET VARIABLE ' . $name . ' "' . $value . '"');
    }

    public function verbose($msg, $level = 1)
    {
        $msg = str_replace(['\\', '"', "\n"], ['\\\\', '\\"', ' '], (string)$msg);
        return $this->command('VERBOSE "' . $msg . '" ' . (int)$level);
    }
}
