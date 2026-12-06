<?php
/**
 * sinitPHONE admin page: customers + SIP accounts, top-ups / pending PayPal requests, rates, calls.
 * Login with a user that has is_admin = 1 (MagnusBilling's root is migrated as admin).
 * Business logic lives in backend/lib/Admin.php; this file is only the UI.
 */
require_once __DIR__ . '/../sinitphone_bootstrap.php';

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');

if (sinitphone_config('require_https') !== false && !sinitphone_is_https()) {
    http_response_code(403);
    exit('HTTPS required');
}

session_name('sinitphone_admin');
session_set_cookie_params(['lifetime' => 0, 'path' => dirname($_SERVER['SCRIPT_NAME']) . '/', 'secure' => sinitphone_is_https(),
    'httponly' => true, 'samesite' => 'Strict']);
session_start();

function h($s)
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function csrf_token()
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'];
}

function csrf_field()
{
    return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
}

function redirect($query, $flash = null, $error = false)
{
    if ($flash !== null) {
        $_SESSION['flash'] = ['msg' => $flash, 'error' => $error];
    }
    header('Location: ?' . $query);
    exit;
}

function post($k, $default = '')
{
    $v = $_POST[$k] ?? $default;
    return is_string($v) ? $v : $default;
}

$db = sinitphone_db();
$cfg = sinitphone_config();

/** Rewrites the SIP config files and reloads chan_sip. Returns a status message. */
function regenerate_sip(PDO $db, array $cfg)
{
    return sinitphone_reload_sip($db, $cfg)['message'];
}

// ------------------------------------------------------------------ login / logout

$admin = null;
if (!empty($_SESSION['admin_id'])) {
    $st = $db->prepare('SELECT * FROM users WHERE id = ? AND is_admin = 1 AND active = 1');
    $st->execute([(int)$_SESSION['admin_id']]);
    $admin = $st->fetch() ?: null;
    if (!$admin) {
        $_SESSION = [];
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals(csrf_token(), post('csrf'))) {
        http_response_code(400);
        exit('Invalid form token, please reload the page.');
    }
    $action = post('action');

    if ($action === 'login') {
        $portal = new SinitPortal($db, $cfg);
        try {
            $user = $portal->authenticate(post('username'), post('password'), $_SERVER['REMOTE_ADDR'] ?? '', true);
        } catch (SinitTooManyAttempts $e) {
            redirect('', $e->getMessage(), true);
        }
        if (!$user) {
            redirect('', 'Invalid credentials', true);
        }
        session_regenerate_id(true);
        $_SESSION['admin_id'] = (int)$user['id'];
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
        redirect('');
    }
    if ($action === 'logout') {
        $_SESSION = [];
        session_destroy();
        redirect('');
    }
    if (!$admin) {
        redirect('', 'Please log in', true);
    }

    $a = new SinitAdmin($db, $admin['id']);
    $back = post('back', 'tab=users');
    if (!preg_match('/^[a-z_=&0-9]*$/', $back)) {
        $back = 'tab=users';
    }
    try {
        switch ($action) {
            case 'user_save':
                $id = $a->saveUser($_POST);
                // Deactivating a customer must also remove their SIP peer.
                $msg = 'Customer saved. ' . regenerate_sip($db, $cfg);
                redirect('tab=user&id=' . $id, $msg);
                break;
            case 'sip_save':
                $a->saveSip($_POST);
                redirect('tab=user&id=' . (int)post('user_id'), 'SIP account saved. ' . regenerate_sip($db, $cfg));
                break;
            case 'topup':
                $a->topUp((int)post('user_id'), post('amount'), post('note'), post('method', 'manual'));
                redirect($back, 'Credit booked.');
                break;
            case 'refill_confirm':
                $a->confirmRefill((int)post('id'));
                redirect($back, 'Refill confirmed, credit added.');
                break;
            case 'refill_reject':
                $a->rejectRefill((int)post('id'));
                redirect($back, 'Refill rejected.');
                break;
            case 'rate_save':
                $a->saveRate($_POST);
                redirect('tab=rates', 'Rate saved.');
                break;
            case 'sip_regenerate':
                redirect($back, regenerate_sip($db, $cfg));
                break;
            case 'settings_save':
                $changed = SinitSettings::save($db, $_POST, sinitphone_file_config(), $cfg);
                redirect('tab=settings', $changed ? 'Settings saved: ' . implode(', ', $changed) . '.' : 'No changes.');
                break;
            case 'settings_reset':
                SinitSettings::reset($db);
                redirect('tab=settings', 'All settings reset to the config file.');
                break;
        }
        redirect($back, 'Unknown action', true);
    } catch (InvalidArgumentException $e) {
        redirect($back, $e->getMessage(), true);
    }
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$tab = is_string($_GET['tab'] ?? null) ? $_GET['tab'] : 'users';

?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex">
<title>sinitPHONE Admin</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
<style>
  body { background: #f1f4f9; }
  .table td, .table th { vertical-align: middle; }
  .num { text-align: right; font-variant-numeric: tabular-nums; }
</style>
</head>
<body>
<?php if (!$admin): ?>
<div class="container py-5" style="max-width: 420px">
  <h3 class="mb-4 text-center">sinitPHONE Admin</h3>
  <?php if ($flash): ?><div class="alert alert-danger"><?= h($flash['msg']) ?></div><?php endif; ?>
  <form method="post" class="card card-body">
    <?= csrf_field() ?><input type="hidden" name="action" value="login">
    <label class="form-label">Username</label><input name="username" class="form-control mb-3" required autofocus>
    <label class="form-label">Password</label><input name="password" type="password" class="form-control mb-3" required>
    <button class="btn btn-primary">Sign in</button>
  </form>
</div>
</body></html>
<?php exit; endif; ?>

<nav class="navbar navbar-expand bg-white border-bottom mb-4">
  <div class="container">
    <span class="navbar-brand fw-bold">sinitPHONE Admin</span>
    <ul class="navbar-nav me-auto">
      <?php
      $pending = (int)$db->query("SELECT COUNT(*) FROM refills WHERE status = 'pending'")->fetchColumn();
      foreach (['users' => 'Customers', 'refills' => 'Top-ups' . ($pending ? " ($pending)" : ''), 'rates' => 'Rates', 'calls' => 'Calls', 'settings' => 'Settings'] as $t => $label): ?>
        <li class="nav-item"><a class="nav-link <?= ($tab === $t || ($tab === 'user' && $t === 'users')) ? 'active fw-semibold' : '' ?>" href="?tab=<?= $t ?>"><?= h($label) ?></a></li>
      <?php endforeach; ?>
    </ul>
    <form method="post" class="d-flex gap-2 align-items-center"><?= csrf_field() ?>
      <span class="text-secondary small"><?= h($admin['username']) ?></span>
      <button name="action" value="logout" class="btn btn-sm btn-outline-secondary">Log out</button>
    </form>
  </div>
</nav>

<div class="container pb-5">
<?php if ($flash): ?>
  <div class="alert <?= $flash['error'] ? 'alert-danger' : 'alert-success' ?>"><?= h($flash['msg']) ?></div>
<?php endif; ?>

<?php if ($tab === 'users'):
    $users = $db->query('SELECT u.*, (SELECT GROUP_CONCAT(name) FROM sip_accounts s WHERE s.user_id = u.id) AS sip_names,
        (SELECT MAX(started_at) FROM calls c WHERE c.user_id = u.id) AS last_call
        FROM users u ORDER BY u.is_admin DESC, u.username')->fetchAll(); ?>
  <div class="d-flex justify-content-between mb-3">
    <h4>Customers</h4>
    <div class="d-flex gap-2">
      <form method="post"><?= csrf_field() ?><input type="hidden" name="back" value="tab=users">
        <button name="action" value="sip_regenerate" class="btn btn-outline-secondary">Rewrite SIP config</button></form>
      <a href="?tab=user" class="btn btn-primary">New customer</a>
    </div>
  </div>
  <div class="card"><table class="table table-hover mb-0">
    <thead><tr><th>Username</th><th>Name</th><th>SIP</th><th class="num">Credit €</th><th>Last call</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($users as $u): ?>
      <tr class="<?= $u['active'] ? '' : 'text-secondary' ?>">
        <td><a href="?tab=user&id=<?= (int)$u['id'] ?>"><?= h($u['username']) ?></a>
          <?= $u['is_admin'] ? '<span class="badge bg-dark">admin</span>' : '' ?>
          <?= $u['active'] ? '' : '<span class="badge bg-secondary">inactive</span>' ?>
          <?= $u['phone_verified'] ? '' : '<span class="badge bg-warning text-dark" title="Phone number not confirmed">unconfirmed number</span>' ?></td>
        <td><?= h(trim($u['firstname'] . ' ' . $u['lastname'])) ?></td>
        <td><?= h($u['sip_names']) ?></td>
        <td class="num"><?= h(number_format((float)$u['credit'], 2)) ?></td>
        <td><?= h($u['last_call']) ?></td>
        <td><a href="?tab=calls&user_id=<?= (int)$u['id'] ?>" class="small">calls</a></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>

<?php elseif ($tab === 'user'):
    $id = (int)($_GET['id'] ?? 0);
    $u = ['id' => 0, 'username' => '', 'firstname' => '', 'lastname' => '', 'email' => '', 'active' => 1, 'is_admin' => 0, 'phone_verified' => 1, 'credit' => '0'];
    if ($id) {
        $st = $db->prepare('SELECT * FROM users WHERE id = ?');
        $st->execute([$id]);
        $u = $st->fetch() ?: $u;
    }
    $sips = [];
    $refills = [];
    if ($u['id']) {
        $st = $db->prepare('SELECT * FROM sip_accounts WHERE user_id = ? ORDER BY id');
        $st->execute([$u['id']]);
        $sips = $st->fetchAll();
        $st = $db->prepare('SELECT * FROM refills WHERE user_id = ? ORDER BY created_at DESC LIMIT 20');
        $st->execute([$u['id']]);
        $refills = $st->fetchAll();
    } ?>
  <h4 class="mb-3"><?= $u['id'] ? 'Customer ' . h($u['username']) : 'New customer' ?></h4>
  <div class="row g-4">
    <div class="col-lg-6">
      <form method="post" class="card card-body"><?= csrf_field() ?>
        <input type="hidden" name="action" value="user_save"><input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
        <input type="hidden" name="back" value="tab=user&id=<?= (int)$u['id'] ?>">
        <div class="row g-2">
          <div class="col-12"><label class="form-label small">Username (phone number)</label>
            <input name="username" class="form-control" value="<?= h($u['username']) ?>" required></div>
          <div class="col-6"><label class="form-label small">First name</label><input name="firstname" class="form-control" value="<?= h($u['firstname']) ?>"></div>
          <div class="col-6"><label class="form-label small">Last name</label><input name="lastname" class="form-control" value="<?= h($u['lastname']) ?>"></div>
          <div class="col-12"><label class="form-label small">E-mail</label><input name="email" type="email" class="form-control" value="<?= h($u['email']) ?>"></div>
          <div class="col-12"><label class="form-label small"><?= $u['id'] ? 'New password (leave empty to keep)' : 'Password' ?></label>
            <input name="password" type="password" class="form-control" autocomplete="new-password" minlength="8"></div>
          <div class="col-12">
            <label class="form-check-label me-3"><input type="checkbox" class="form-check-input" name="active" value="1" <?= $u['active'] ? 'checked' : '' ?>> active</label>
            <label class="form-check-label me-3"><input type="checkbox" class="form-check-input" name="is_admin" value="1" <?= $u['is_admin'] ? 'checked' : '' ?>> admin</label>
            <label class="form-check-label" title="Only confirmed numbers are shown as caller ID (if 'Hide caller ID of unconfirmed numbers' is on)"><input type="checkbox" class="form-check-input" name="phone_verified" value="1" <?= $u['phone_verified'] ? 'checked' : '' ?>> phone number confirmed</label>
          </div>
          <?php if (!$u['phone_verified']): ?>
          <div class="col-12"><div class="form-text text-warning-emphasis">The customer entered this number but it was not confirmed.
            <?= !empty($cfg['hide_unverified_caller_id']) ? 'Calls go out with the caller ID hidden.' : 'Its caller ID is shown anyway (setting off).' ?>
            Tick "phone number confirmed" once you are sure the number belongs to the customer.</div></div>
          <?php endif; ?>
        </div>
        <button class="btn btn-primary mt-3">Save</button>
      </form>
    </div>

    <?php if ($u['id']): ?>
    <div class="col-lg-6">
      <div class="card card-body mb-4">
        <h6>Credit: € <?= h(number_format((float)$u['credit'], 4)) ?></h6>
        <form method="post" class="row g-2 align-items-end"><?= csrf_field() ?>
          <input type="hidden" name="action" value="topup"><input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
          <input type="hidden" name="back" value="tab=user&id=<?= (int)$u['id'] ?>">
          <div class="col-3"><label class="form-label small">Amount €</label><input name="amount" class="form-control" required placeholder="25.00"></div>
          <div class="col-3"><label class="form-label small">Method</label>
            <select name="method" class="form-select"><option>cash</option><option>bank</option><option>PayPal</option><option>correction</option></select></div>
          <div class="col-4"><label class="form-label small">Note</label><input name="note" class="form-control"></div>
          <div class="col-2"><button class="btn btn-success w-100">Book</button></div>
        </form>
        <div class="form-text">Negative amounts correct the balance.</div>
      </div>

      <?php foreach (array_merge($sips, [['id' => 0, 'name' => $u['username'], 'secret' => '', 'callerid' => $u['username'], 'codecs' => 'gsm,alaw,ulaw', 'active' => 1]]) as $s):
          if (!$s['id'] && $sips) continue; ?>
      <form method="post" class="card card-body mb-3"><?= csrf_field() ?>
        <input type="hidden" name="action" value="sip_save"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
        <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
        <input type="hidden" name="back" value="tab=user&id=<?= (int)$u['id'] ?>">
        <h6><?= $s['id'] ? 'SIP account' : 'New SIP account' ?></h6>
        <div class="row g-2">
          <div class="col-6"><label class="form-label small">SIP name (username)</label><input name="name" class="form-control" value="<?= h($s['name']) ?>" required></div>
          <div class="col-6"><label class="form-label small">Secret <?= $s['id'] ? '(empty = keep)' : '(empty = random)' ?></label>
            <input name="secret" class="form-control" autocomplete="off" placeholder="<?= $s['id'] ? '••••••••' : '' ?>"></div>
          <div class="col-6"><label class="form-label small">Caller ID</label><input name="callerid" class="form-control" value="<?= h($s['callerid']) ?>"></div>
          <div class="col-6"><label class="form-label small">Codecs</label><input name="codecs" class="form-control" value="<?= h($s['codecs']) ?>"></div>
          <div class="col-12"><label class="form-check-label"><input type="checkbox" class="form-check-input" name="active" value="1" <?= $s['active'] ? 'checked' : '' ?>> active</label></div>
        </div>
        <button class="btn btn-outline-primary mt-2">Save SIP account (reloads Asterisk)</button>
      </form>
      <?php endforeach; ?>

      <?php if ($refills): ?>
      <div class="card"><table class="table table-sm mb-0">
        <thead><tr><th>Date</th><th class="num">€</th><th>Method</th><th>Status</th></tr></thead>
        <?php foreach ($refills as $r): ?>
          <tr><td><?= h($r['created_at']) ?></td><td class="num"><?= h(number_format((float)$r['amount'], 2)) ?></td>
            <td><?= h($r['method']) ?></td><td><?= h($r['status']) ?></td></tr>
        <?php endforeach; ?>
      </table></div>
      <?php endif; ?>
    </div>
    <?php endif; ?>
  </div>

<?php elseif ($tab === 'refills'):
    $rows = $db->query('SELECT r.*, u.username, a.username AS by_name FROM refills r JOIN users u ON u.id = r.user_id
        LEFT JOIN users a ON a.id = COALESCE(r.confirmed_by, r.created_by)
        ORDER BY r.status = \'pending\' DESC, r.created_at DESC LIMIT 200')->fetchAll(); ?>
  <h4 class="mb-3">Top-ups</h4>
  <p class="text-secondary small">Pending requests come from the PayPal form in the portal/app. Check that the money arrived
    in PayPal (<?= h($cfg['paypal_name'] ?? '') ?>) before confirming — confirming adds the credit.</p>
  <div class="card"><table class="table mb-0">
    <thead><tr><th>Date</th><th>Customer</th><th class="num">€</th><th>Method</th><th>Note</th><th>Status</th><th></th></tr></thead>
    <?php foreach ($rows as $r): ?>
      <tr class="<?= $r['status'] === 'pending' ? 'table-warning' : '' ?>">
        <td><?= h($r['created_at']) ?></td>
        <td><a href="?tab=user&id=<?= (int)$r['user_id'] ?>"><?= h($r['username']) ?></a></td>
        <td class="num"><?= h(number_format((float)$r['amount'], 2)) ?></td>
        <td><?= h($r['method']) ?></td><td><?= h($r['note']) ?></td>
        <td><?= h($r['status']) ?><?= $r['by_name'] ? ' <span class="text-secondary small">(' . h($r['by_name']) . ')</span>' : '' ?></td>
        <td><?php if ($r['status'] === 'pending'): ?>
          <form method="post" class="d-flex gap-1"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
            <input type="hidden" name="back" value="tab=refills">
            <button name="action" value="refill_confirm" class="btn btn-sm btn-success">Confirm</button>
            <button name="action" value="refill_reject" class="btn btn-sm btn-outline-danger">Reject</button>
          </form>
        <?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
  </table></div>

<?php elseif ($tab === 'rates'):
    $rates = $db->query('SELECT r.*, t.name AS trunk FROM rates r JOIN trunks t ON t.id = r.trunk_id ORDER BY r.prefix')->fetchAll();
    $trunks = $db->query('SELECT id, name FROM trunks ORDER BY name')->fetchAll(); ?>
  <h4 class="mb-3">Rates</h4>
  <p class="text-secondary small">Prefix in international format without 00. The longest matching prefix wins.
    Numbers without a rate can't be called.</p>
  <div class="card"><table class="table mb-0">
    <thead><tr><th>Prefix</th><th>Destination</th><th>€/min</th><th>Min s</th><th>Step s</th><th>Trunk</th><th>Active</th><th></th></tr></thead>
    <?php foreach (array_merge($rates, [['id' => 0, 'prefix' => '', 'destination' => '', 'price_per_min' => '', 'min_seconds' => 60, 'increment_seconds' => 60, 'trunk_id' => $trunks[0]['id'] ?? 0, 'active' => 1]]) as $r):
        $f = 'rate' . (int)$r['id']; ?>
      <tr>
        <td><input form="<?= $f ?>" name="prefix" class="form-control form-control-sm" value="<?= h($r['prefix']) ?>" size="8" <?= $r['id'] ? '' : 'placeholder="new"' ?>></td>
        <td><input form="<?= $f ?>" name="destination" class="form-control form-control-sm" value="<?= h($r['destination']) ?>"></td>
        <td><input form="<?= $f ?>" name="price_per_min" class="form-control form-control-sm" value="<?= h($r['price_per_min']) ?>" size="6"></td>
        <td><input form="<?= $f ?>" name="min_seconds" type="number" min="1" class="form-control form-control-sm" value="<?= (int)$r['min_seconds'] ?>" style="width:5em"></td>
        <td><input form="<?= $f ?>" name="increment_seconds" type="number" min="1" class="form-control form-control-sm" value="<?= (int)$r['increment_seconds'] ?>" style="width:5em"></td>
        <td><select form="<?= $f ?>" name="trunk_id" class="form-select form-select-sm">
          <?php foreach ($trunks as $t): ?><option value="<?= (int)$t['id'] ?>" <?= (int)$t['id'] === (int)$r['trunk_id'] ? 'selected' : '' ?>><?= h($t['name']) ?></option><?php endforeach; ?>
        </select></td>
        <td><input form="<?= $f ?>" type="checkbox" class="form-check-input" name="active" value="1" <?= $r['active'] ? 'checked' : '' ?>></td>
        <td><form method="post" id="<?= $f ?>"><?= csrf_field() ?><input type="hidden" name="action" value="rate_save">
          <input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="back" value="tab=rates">
          <button class="btn btn-sm btn-outline-primary"><?= $r['id'] ? 'Save' : 'Add' ?></button></form></td>
      </tr>
    <?php endforeach; ?>
  </table></div>

<?php elseif ($tab === 'settings'):
    $fileCfg = sinitphone_file_config();
    $stored = SinitSettings::stored($db); ?>
  <h4 class="mb-3">Settings</h4>
  <p class="text-secondary small">Changes apply immediately to the app, the portal and new calls. Values you change here override
    <code>/etc/sinitphone/config.php</code>; a value equal to the config file is not stored, so the file applies again.</p>
  <form method="post" class="card card-body mb-3"><?= csrf_field() ?>
    <input type="hidden" name="action" value="settings_save"><input type="hidden" name="back" value="tab=settings">
    <?php foreach (SinitSettings::definitions() as $name => $d):
        $key = str_replace('.', '__', $name);
        $val = SinitSettings::effective($cfg, $name);
        $def = SinitSettings::effective($fileCfg, $name);
        $defText = is_bool($def) ? ($def ? 'on' : 'off') : (($def === null || $def === '') ? 'empty' : (string)$def); ?>
      <div class="row g-2 align-items-center py-2 border-bottom">
        <div class="col-md-5">
          <label class="fw-semibold" for="s_<?= h($key) ?>"><?= h($d[1]) ?></label>
          <?= array_key_exists($name, $stored) ? '<span class="badge bg-info text-dark ms-1">changed</span>' : '' ?>
          <div class="form-text"><?= h($d[2]) ?> Default (config file): <?= h($defText) ?>.</div>
        </div>
        <div class="col-md-4">
          <?php if ($d[0] === 'bool'): ?>
            <div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="s_<?= h($key) ?>"
              name="<?= h($key) ?>" value="1" <?= $val ? 'checked' : '' ?>></div>
          <?php elseif ($d[0] === 'int'): ?>
            <input class="form-control" type="number" id="s_<?= h($key) ?>" name="<?= h($key) ?>" value="<?= h($val) ?>"
              min="<?= (int)$d[3] ?>" max="<?= (int)$d[4] ?>" required>
          <?php else: ?>
            <input class="form-control" type="<?= $d[0] === 'email' ? 'email' : 'text' ?>" id="s_<?= h($key) ?>" name="<?= h($key) ?>"
              value="<?= h($val) ?>" <?= $d[0] === 'email' ? 'required' : '' ?>>
          <?php endif; ?>
        </div>
      </div>
    <?php endforeach; ?>
    <div class="mt-3"><button class="btn btn-primary">Save settings</button></div>
  </form>
  <?php if ($stored): ?>
  <form method="post" onsubmit="return confirm('Reset all settings to the config file?')"><?= csrf_field() ?>
    <input type="hidden" name="back" value="tab=settings">
    <button name="action" value="settings_reset" class="btn btn-outline-danger btn-sm">Reset all to config file</button>
  </form>
  <?php endif; ?>

<?php elseif ($tab === 'calls'):
    $userId = (int)($_GET['user_id'] ?? 0);
    $sql = 'SELECT c.*, u.username FROM calls c JOIN users u ON u.id = c.user_id' . ($userId ? ' WHERE c.user_id = ?' : '')
        . ' ORDER BY c.started_at DESC, c.id DESC LIMIT 300';
    $st = $db->prepare($sql);
    $st->execute($userId ? [$userId] : []);
    $calls = $st->fetchAll(); ?>
  <h4 class="mb-3">Calls <?= $userId && $calls ? 'of ' . h($calls[0]['username']) : '' ?></h4>
  <div class="card"><table class="table table-sm mb-0">
    <thead><tr><th>Start</th><th>Customer</th><th>Number</th><th>Destination</th><th class="num">Sec</th><th class="num">€</th><th>Result</th></tr></thead>
    <?php foreach ($calls as $c): ?>
      <tr><td><?= h($c['started_at']) ?></td>
        <td><a href="?tab=calls&user_id=<?= (int)$c['user_id'] ?>"><?= h($c['username']) ?></a></td>
        <td><?= h($c['called_number']) ?></td><td><?= h($c['destination']) ?></td>
        <td class="num"><?= (int)$c['seconds'] ?></td><td class="num"><?= h($c['cost']) ?></td>
        <td><?= h($c['hangup_cause']) ?><?= $c['mbilling_id'] ? ' <span class="badge bg-light text-secondary">MB</span>' : '' ?></td></tr>
    <?php endforeach; ?>
  </table></div>
<?php endif; ?>
</div>
</body>
</html>
