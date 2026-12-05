<?php
/** chan_sip codec list cleanup, shared by the migration, the admin page and the SIP config generator. */
class SinitCodecs
{
    /** Codec names chan_sip (Asterisk 13) understands; anything else (e.g. MagnusBilling's "g711") is dropped. */
    const KNOWN = ['ulaw', 'alaw', 'gsm', 'g729', 'g723', 'g726', 'g726aal2', 'g722', 'g719', 'ilbc', 'speex',
        'speex16', 'speex32', 'opus', 'silk', 'slin', 'slin16', 'lpc10', 'adpcm', 'h261', 'h263', 'h263p', 'h264', 'vp8', 'mpeg4'];

    /** "gsm,alaw;ulaw" / "all" / "" → "gsm,alaw,ulaw" */
    public static function clean($allow)
    {
        $parts = preg_split('/[,;\s]+/', strtolower((string)$allow), -1, PREG_SPLIT_NO_EMPTY);
        $parts = array_values(array_unique(array_filter($parts, function ($c) {
            return in_array($c, self::KNOWN, true);
        })));
        return $parts ? implode(',', $parts) : 'gsm,alaw,ulaw';
    }
}
