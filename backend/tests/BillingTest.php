<?php

function rate($price, $min = 1, $inc = 1, $prefix = '491')
{
    return ['prefix' => $prefix, 'price_per_min' => $price, 'min_seconds' => $min, 'increment_seconds' => $inc];
}

function test_normalize_number()
{
    assert_eq('491701234567', SinitBilling::normalizeNumber('00491701234567'));
    assert_eq('491701234567', SinitBilling::normalizeNumber('+49 170 1234-567'));
    assert_eq('491701234567', SinitBilling::normalizeNumber('01701234567', '49'));
    assert_eq('2917123456', SinitBilling::normalizeNumber('002917123456'));
    assert_eq('2917123456', SinitBilling::normalizeNumber('2917123456'));
    assert_eq(null, SinitBilling::normalizeNumber('*111'));
    assert_eq(null, SinitBilling::normalizeNumber('000491701234567'), 'triple zero');
    assert_eq(null, SinitBilling::normalizeNumber('12345'), 'too short');
    assert_eq(null, SinitBilling::normalizeNumber('1234567890123456'), 'too long');
    assert_eq(null, SinitBilling::normalizeNumber('49abc'));
    assert_eq(null, SinitBilling::normalizeNumber(''));
}

function test_longest_prefix_wins()
{
    $rates = [rate('0.21', 1, 1, '2917'), rate('0.21', 1, 1, '2918805'), rate('0.25', 1, 1, '291'), rate('0.10', 1, 1, '491')];
    assert_eq('2918805', SinitBilling::findRate($rates, '29188051234')['prefix']);
    assert_eq('291', SinitBilling::findRate($rates, '29188071234')['prefix']);
    assert_eq('2917', SinitBilling::findRate($rates, '2917123456')['prefix']);
    assert_eq(null, SinitBilling::findRate($rates, '441234567890'));
}

function test_billable_seconds()
{
    assert_eq(0, SinitBilling::billableSeconds(0, 1, 1));
    assert_eq(1, SinitBilling::billableSeconds(1, 1, 1));
    assert_eq(37, SinitBilling::billableSeconds(37, 1, 1));
    assert_eq(30, SinitBilling::billableSeconds(5, 30, 6));
    assert_eq(36, SinitBilling::billableSeconds(31, 30, 6));
    assert_eq(60, SinitBilling::billableSeconds(61, 60, 60) - 60);
    assert_eq(60, SinitBilling::billableSeconds(5, 60, 60), '5s -> 1 min');
    assert_eq(60, SinitBilling::billableSeconds(60, 60, 60), '60s -> 1 min');
    assert_eq(120, SinitBilling::billableSeconds(61, 60, 60), '61s -> 2 min');
}

function test_per_minute_billing_and_credit_limits()
{
    $de = rate('0.10', 60, 60);
    assert_eq('0.0000', SinitBilling::cost(0, $de));
    assert_eq('0.1000', SinitBilling::cost(5, $de), '5s -> 1 min');
    assert_eq('0.1000', SinitBilling::cost(60, $de), '60s -> 1 min');
    assert_eq('0.2000', SinitBilling::cost(61, $de), '61s -> 2 min');
    assert_eq(0, SinitBilling::maxSeconds('0.0900', $de, 7200), 'cannot afford first full minute');
    assert_eq(60, SinitBilling::maxSeconds('0.1000', $de, 7200), 'exact 1 min');
    assert_eq(60, SinitBilling::maxSeconds('0.1900', $de, 7200), '1 min, cannot afford 2nd min');
    assert_eq(120, SinitBilling::maxSeconds('0.2000', $de, 7200), 'exact 2 min');
}

/** Same calls as the MagnusBilling records in the fixture (per-second billing, no connect charge). */
function test_cost_matches_magnusbilling_records()
{
    assert_eq('0.0350', SinitBilling::cost(21, rate('0.10')), 'Germany mobile 21 s');
    assert_eq('2.1000', SinitBilling::cost(600, rate('0.21')), 'Eritrea 10 min');
    assert_eq('0.0035', SinitBilling::cost(1, rate('0.21')), 'Ethiopia 1 s');
    assert_eq('0.0000', SinitBilling::cost(0, rate('0.21')), 'unanswered');
    // 0.21/60 = 0.0035 per second exactly; 0.10/60 = 0.001666… → rounded half up per call
    assert_eq('0.0017', SinitBilling::cost(1, rate('0.10')));
    assert_eq('0.0050', SinitBilling::cost(3, rate('0.10')));
}

function test_max_seconds()
{
    // €0.10 at €0.21/min → 28.57 s → 28 s
    assert_eq(28, SinitBilling::maxSeconds('0.1000', rate('0.21'), 7200));
    // never more than the credit pays for
    foreach (['0.1000', '1.2345', '49.0000', '0.0035'] as $credit) {
        $s = SinitBilling::maxSeconds($credit, rate('0.21'), 1000000);
        assert_true(SinitBilling::costUnits($s, rate('0.21')) <= SinitBilling::toUnits($credit), "cost($s) > $credit");
        assert_true(SinitBilling::costUnits($s + 1, rate('0.21')) > SinitBilling::toUnits($credit) || $s === 1000000, "could call longer than $s");
    }
    assert_eq(7200, SinitBilling::maxSeconds('49.0000', rate('0.10'), 7200), 'cap');
    assert_eq(0, SinitBilling::maxSeconds('0', rate('0.10'), 7200));
    assert_eq(0, SinitBilling::maxSeconds('-1.5', rate('0.10'), 7200));
    assert_eq(0, SinitBilling::maxSeconds('0.0100', rate('0.21', 30, 6), 7200), 'min block unaffordable');
    assert_eq(36, SinitBilling::maxSeconds('0.1300', rate('0.21', 30, 6), 7200), 'blocks');
    assert_eq(7200, SinitBilling::maxSeconds('1', rate('0'), 7200), 'free destination');
}
