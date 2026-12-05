<?php
/**
 * Rollback helper: copies balances that changed in sinitphone since the cutover back into
 * mbilling.pkg_user.credit, so customers keep what they paid/used when MagnusBilling takes over again.
 * Calls and top-ups made after the cutover stay in sinitphone (they are listed for reference).
 *
 *   php rollback-balances.php            show what would change
 *   php rollback-balances.php --apply    write the balances to mbilling
 */
require_once __DIR__ . '/../lib/bootstrap.php';

$apply = in_array('--apply', $argv, true);
$db = sinitphone_db();
$mb = sinitphone_db('mbilling_db');

$cutover = $db->query("SELECT v FROM meta WHERE k = 'cutover_at'")->fetchColumn();
if ($cutover === false) {
    fwrite(STDERR, "No cutover_at in sinitphone.meta — nothing to roll back.\n");
    exit(1);
}
echo "Cutover was at $cutover\n";

$users = $db->query('SELECT id, mbilling_id, username, credit FROM users WHERE mbilling_id IS NOT NULL')->fetchAll();
$get = $mb->prepare('SELECT credit FROM pkg_user WHERE id = ?');
$set = $mb->prepare('UPDATE pkg_user SET credit = ? WHERE id = ?');
$changes = 0;
if ($apply) {
    $mb->beginTransaction();
}
foreach ($users as $u) {
    $get->execute([$u['mbilling_id']]);
    $old = $get->fetchColumn();
    if ($old === false) {
        echo "  {$u['username']}: not in mbilling any more, skipped\n";
        continue;
    }
    if (SinitBilling::toUnits($old) === SinitBilling::toUnits($u['credit'])) {
        continue;
    }
    $changes++;
    printf("  %-14s mbilling %10s -> %10s\n", $u['username'], SinitBilling::fromUnits(SinitBilling::toUnits($old)), $u['credit']);
    if ($apply) {
        $set->execute([$u['credit'], $u['mbilling_id']]);
    }
}
if ($apply) {
    $mb->commit();
}
$new = $db->prepare('SELECT u.username, u.mbilling_id IS NULL AS new_user FROM users u WHERE u.created_at >= ? AND u.mbilling_id IS NULL');
$new->execute([$cutover]);
foreach ($new as $n) {
    echo "  NOTE: customer {$n['username']} was created after the cutover and does not exist in MagnusBilling\n";
}
$calls = $db->prepare('SELECT COUNT(*) FROM calls WHERE mbilling_id IS NULL AND started_at >= ?');
$calls->execute([$cutover]);
echo "  {$calls->fetchColumn()} call(s) since the cutover stay in sinitphone.calls only\n";
echo $apply ? "$changes balance(s) written to mbilling\n" : "$changes balance(s) would change — run with --apply\n";
