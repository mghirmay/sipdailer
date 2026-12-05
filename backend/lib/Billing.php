<?php
/**
 * Pure billing functions: number normalization, rate lookup, cost and call-length limit.
 * No I/O here so it can be unit-tested (tests/BillingTest.php).
 *
 * Money is computed in integer units of 1/10000 EUR (the precision of the DECIMAL(10,4) columns) so the
 * results don't depend on float rounding.
 */
class SinitBilling
{
    const UNITS = 10000;

    /**
     * Brings a dialed number into international format without prefix ("491701234567").
     * "+49…" and "0049…" lose the prefix, a single leading 0 is a national number of $countryCode.
     * Returns null for anything that isn't a plausible phone number.
     */
    public static function normalizeNumber($raw, $countryCode = '49')
    {
        $n = preg_replace('/[\s\-().\/]+/', '', (string)$raw);
        if ($n === '' || !preg_match('/^\+?[0-9]+$/', $n)) {
            return null;
        }
        if ($n[0] === '+') {
            $n = substr($n, 1);
        } elseif (strpos($n, '00') === 0) {
            $n = substr($n, 2);
        } elseif ($n[0] === '0') {
            $n = $countryCode . substr($n, 1);
        }
        // E.164 allows at most 15 digits; anything shorter than 6 can't be an international number.
        if (strlen($n) < 6 || strlen($n) > 15 || $n[0] === '0') {
            return null;
        }
        return $n;
    }

    /**
     * Longest-prefix match. $rates: list of ['prefix' => '491', ...] (active rates only).
     * Returns the matching rate array or null.
     */
    public static function findRate(array $rates, $number)
    {
        $best = null;
        foreach ($rates as $rate) {
            $p = (string)$rate['prefix'];
            if ($p !== '' && strpos($number, $p) === 0 && ($best === null || strlen($p) > strlen($best['prefix']))) {
                $best = $rate;
            }
        }
        return $best;
    }

    /** Converts a decimal amount ("0.2100", 0.21) to integer units of 1/10000 EUR. */
    public static function toUnits($amount)
    {
        return (int)round(((float)$amount) * self::UNITS);
    }

    public static function fromUnits($units)
    {
        return number_format($units / self::UNITS, 4, '.', '');
    }

    /**
     * Seconds that are charged for a call that was answered for $seconds:
     * at least $minSeconds, then rounded up to whole $incrementSeconds blocks
     * (MagnusBilling's initblock / billingblock).
     */
    public static function billableSeconds($seconds, $minSeconds = 1, $incrementSeconds = 1)
    {
        $seconds = (int)$seconds;
        $min = max(1, (int)$minSeconds);
        $inc = max(1, (int)$incrementSeconds);
        if ($seconds <= 0) {
            return 0;
        }
        if ($seconds <= $min) {
            return $min;
        }
        return $min + (int)(ceil(($seconds - $min) / $inc) * $inc);
    }

    /** Cost of a call in 1/10000 EUR. $rate needs price_per_min, min_seconds, increment_seconds. */
    public static function costUnits($seconds, array $rate)
    {
        $billable = self::billableSeconds($seconds, $rate['min_seconds'], $rate['increment_seconds']);
        $pricePerMinUnits = self::toUnits($rate['price_per_min']);
        // Round half up to the nearest unit.
        return intdiv($pricePerMinUnits * $billable * 2 + 60, 120);
    }

    /** Cost as a decimal string with 4 places ("0.0350"). */
    public static function cost($seconds, array $rate)
    {
        return self::fromUnits(self::costUnits($seconds, $rate));
    }

    /**
     * Longest call (answered seconds) the credit pays for, at most $capSeconds.
     * Returns 0 when not even the minimum block is affordable.
     */
    public static function maxSeconds($credit, array $rate, $capSeconds)
    {
        $capSeconds = (int)$capSeconds;
        $creditUnits = self::toUnits($credit);
        $priceUnits = self::toUnits($rate['price_per_min']);
        if ($creditUnits <= 0) {
            return 0;
        }
        if ($priceUnits <= 0) {
            return $capSeconds;
        }
        $min = max(1, (int)$rate['min_seconds']);
        $inc = max(1, (int)$rate['increment_seconds']);
        // Most billable seconds the credit covers (cost rounding never exceeds the credit).
        $affordable = intdiv($creditUnits * 60, $priceUnits);
        if ($affordable < $min) {
            return 0;
        }
        $seconds = $min + intdiv($affordable - $min, $inc) * $inc;
        return min($seconds, $capSeconds);
    }
}
