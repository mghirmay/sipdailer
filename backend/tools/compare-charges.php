<?php
/**
 * Phase 3 check: for calls billed by the new AGI, shows what MagnusBilling would have charged with its own
 * rates (mbilling.pkg_rate of the customer's plan, longest prefix, initblock/billingblock).
 *
 *   php compare-charges.php [--user=mghirmay] [--since="2026-12-10 00:00"]
 * Exit code 1 if any call differs.
 */
require_once __DIR__ . '/../lib/bootstrap.php';

$o = getopt('', ['user:', 'since:']);
$db = sinitphone_db();
$mb = sinitphone_db('mbilling_db');

$sql = 'SELECT c.*, u.username, u.mbilling_id FROM calls c JOIN users u ON u.id = c.user_id
        WHERE c.mbilling_id IS NULL AND c.started_at >= ?';
$args = [isset($o['since']) ? $o['since'] : date('Y-m-d', strtotime('-30 days'))];
if (isset($o['user'])) {
    $sql .= ' AND (u.username = ? OR c.sip_name = ?)';
    $args[] = $o['user'];
    $args[] = $o['user'];
}
$st = $db->prepare($sql . ' ORDER BY c.started_at');
$st->execute($args);

$rateSt = $mb->prepare('SELECT p.prefix, r.rateinitial AS price_per_min, r.initblock AS min_seconds,
        r.billingblock AS increment_seconds
    FROM pkg_rate r JOIN pkg_prefix p ON p.id = r.id_prefix JOIN pkg_user u ON u.id_plan = r.id_plan
    WHERE u.id = ? AND ? LIKE CONCAT(p.prefix, \'%\') ORDER BY LENGTH(p.prefix) DESC LIMIT 1');

$cfgMin = sinitphone_config('rate_min_seconds');
$cfgInc = sinitphone_config('rate_increment_seconds');
$diffs = 0;
printf("%-19s %-12s %-16s %6s %10s %10s  %s\n", 'started', 'user', 'number', 'sec', 'new', 'expected', '');
foreach ($st as $c) {
    $rateSt->execute([(int)$c['mbilling_id'], $c['called_number']]);
    $r = $rateSt->fetch();
    if ($r) {
        if ($cfgMin !== null) $r['min_seconds'] = max(1, (int)$cfgMin);
        if ($cfgInc !== null) $r['increment_seconds'] = max(1, (int)$cfgInc);
    }
    $expected = $r ? SinitBilling::cost((int)$c['seconds'], $r) : null;
    $ok = $expected !== null ? $expected === $c['cost'] : ((float)$c['cost'] == 0.0);
    if (!$ok) {
        $diffs++;
    }
    printf("%-19s %-12s %-16s %6d %10s %10s  %s %s\n", $c['started_at'], $c['username'], $c['called_number'],
        $c['seconds'], $c['cost'], $expected === null ? 'no rate' : $expected, $ok ? 'ok' : 'DIFFERENT', $c['hangup_cause']);
}
echo $diffs ? "\n$diffs call(s) differ\n" : "\nAll charges match MagnusBilling's rates\n";
exit($diffs ? 1 : 0);
