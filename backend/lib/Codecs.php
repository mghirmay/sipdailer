<?php
/** chan_sip codec list cleanup, shared by the migration, the admin page and the SIP config generator. */
class SinitCodecs
{
    /** "gsm,alaw;ulaw" / "all" / "" → "gsm,alaw,ulaw" */
    public static function clean($allow)
    {
        $parts = preg_split('/[,;\s]+/', strtolower((string)$allow), -1, PREG_SPLIT_NO_EMPTY);
        $parts = array_values(array_unique(array_filter($parts, function ($c) {
            return preg_match('/^[a-z0-9_]+$/', $c) && $c !== 'all';
        })));
        return $parts ? implode(',', $parts) : 'gsm,alaw,ulaw';
    }
}
