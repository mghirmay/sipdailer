<?php
/**
 * sinitPHONE Web Portal - Sign In, Registration & Billing Dashboard
 */

$allow_registration = false;
$paypal_id = 'synitlab@gmail.com';
$support_email = 'synitlab@gmail.com';
$verify_number = '';
$bootstrapFile = __DIR__ . '/sinitphone_bootstrap.php';
if (is_file($bootstrapFile)) {
    try {
        require_once $bootstrapFile;
        $allow_registration = (bool)sinitphone_config('allow_registration');
        $cfgPaypal = sinitphone_config('paypal_name');
        if (is_string($cfgPaypal) && $cfgPaypal !== '') {
            $paypal_id = $cfgPaypal;
        }
        $cfgVerify = sinitphone_config('verify');
        if (is_array($cfgVerify) && is_string($cfgVerify['number'] ?? null)) {
            $verify_number = trim($cfgVerify['number']);
        }
        $cfgSupport = sinitphone_config('support_email');
        if (is_string($cfgSupport) && $cfgSupport !== '') {
            $support_email = $cfgSupport;
        }
    } catch (Throwable $e) {
        // Fallback to Phase-0 config.php before sinitphone config is present.
    }
}
$configFile = __DIR__ . '/config.php';
if (file_exists($configFile)) {
    require_once $configFile;
    if ($paypal_id === 'synitlab@gmail.com' && defined('PAYPAL_NAME')) {
        $paypal_id = PAYPAL_NAME;
    }
}
$is_email = strpos($paypal_id, '@') !== false;
$h = static function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>SynitLabs - User Portal</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css">
    <style>
        body { background-color: #f1f4f9; font-family: 'Inter', system-ui, sans-serif; }
        .card { border: none; border-radius: 16px; box-shadow: 0 4px 24px rgba(0,0,0,0.06); height: 100%; }
        .hidden { display: none; }
        .credential-box { background-color: #f8f9fa; border-radius: 12px; padding: 1.5rem; }
        .label-muted { color: #8e9aaf; font-size: 0.7rem; text-transform: uppercase; font-weight: 700; letter-spacing: 0.5px; }
        .value-text { font-weight: 600; color: #1a1d23; display: block; }
        .status-dot { height: 10px; width: 10px; border-radius: 50%; display: inline-block; margin-right: 6px; }
        .dot-online { background-color: #10b981; box-shadow: 0 0 8px rgba(16,185,129,0.4); }
        .dot-offline { background-color: #ef4444; }
        .paypal-box { background: linear-gradient(135deg, #003087 0%, #0070ba 100%); color: white; border-radius: 12px; padding: 2rem; }
        .qr-placeholder { background: white; width: 150px; height: 150px; margin: 0 auto; border-radius: 8px; padding: 10px; }
        .history-table { font-size: 0.85rem; }
        .logout-btn { position: absolute; bottom: 20px; left: 40px; }
        .val-small { font-size: 1.1rem !important; }
    </style>
</head>
<body>

<div class="container py-5">
    <div class="row justify-content-center">
        <div id="mainCol" class="col-md-6 col-lg-5 transition-all">
            <div class="text-center mb-4">
                <h2 class="text-primary fw-bold">SynitLabs</h2>
                <p class="text-secondary small">Secure SIP & Billing Dashboard</p>
            </div>

            <!-- LOGIN / REGISTER CARD -->
            <div id="loginCard" class="card p-4">
                <?php if ($allow_registration): ?>
                <ul id="authTabs" class="nav nav-pills nav-fill mb-4" role="tablist">
                    <li class="nav-item">
                        <button type="button" class="nav-link active fw-bold" id="tabLoginBtn" onclick="switchAuthMode('login')">Sign In</button>
                    </li>
                    <li class="nav-item">
                        <button type="button" class="nav-link fw-bold" id="tabRegisterBtn" onclick="switchAuthMode('register')">Create Account</button>
                    </li>
                </ul>
                <?php else: ?>
                <h5 id="authSingleTitle" class="mb-4 text-center fw-bold">Sign In</h5>
                <?php endif; ?>

                <div id="authAlert" class="alert hidden small py-2" role="alert"></div>

                <!-- Passwordless sign-in: phone number / e-mail, confirmed by e-mail code or call -->
                <form id="loginForm">
                    <p class="text-secondary small mb-3">No password needed: we send you a one-time code by e-mail<?php if ($verify_number !== ''): ?>, or you confirm your number with a free call<?php endif; ?>.</p>
                    <div class="mb-3">
                        <label class="form-label small fw-bold">PHONE NUMBER OR E-MAIL</label>
                        <input type="text" id="identifier" class="form-control" required placeholder="49178095678123 or you@example.com">
                    </div>
                    <button type="submit" id="emailCodeBtn" class="btn btn-primary w-100 py-2 fw-bold mb-2">Send code by e-mail</button>
                    <?php if ($verify_number !== ''): ?>
                    <button type="button" id="callVerifyBtn" class="btn btn-outline-primary w-100 py-2 fw-bold mb-2" onclick="startLogin('call')">Confirm by call (free)</button>
                    <?php endif; ?>
                    <div class="text-center">
                        <button type="button" class="btn btn-link btn-sm text-secondary text-decoration-none" onclick="togglePasswordForm()">Sign in with password (older accounts)</button>
                    </div>
                </form>

                <!-- Old accounts: password sign-in -->
                <form id="passwordForm" class="hidden">
                    <div class="mb-3">
                        <label class="form-label small fw-bold">PHONE NUMBER, USERNAME OR E-MAIL</label>
                        <input type="text" id="username" class="form-control" required placeholder="49178095678123">
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-bold">PASSWORD</label>
                        <input type="password" id="password" class="form-control" required placeholder="••••••••">
                    </div>
                    <button type="submit" id="loginBtn" class="btn btn-primary w-100 py-2 fw-bold mb-2">Sign In</button>
                    <div class="text-center">
                        <button type="button" class="btn btn-link btn-sm text-secondary text-decoration-none" onclick="togglePasswordForm()">Back</button>
                    </div>
                </form>

                <?php if ($allow_registration): ?>
                <form id="registerForm" class="hidden">
                    <p class="text-secondary small mb-3">No password needed: enter your phone number and e-mail address<?php if ($verify_number !== ''): ?>, then confirm your number with a free call<?php endif; ?>.</p>
                    <div class="mb-3">
                        <label class="form-label small fw-bold">PHONE NUMBER</label>
                        <input type="tel" id="regUsername" class="form-control" required placeholder="49178095678123">
                        <div class="form-text">e.g. 49178095678123 or 0178095678123</div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-bold">E-MAIL ADDRESS</label>
                        <input type="email" id="regEmail" class="form-control" required maxlength="190" placeholder="you@example.com">
                        <div class="form-text">For the welcome guide and your sign-in codes.</div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-bold">YOUR NAME (OPTIONAL)</label>
                        <input type="text" id="regName" class="form-control" maxlength="100" placeholder="e.g. Samuel">
                    </div>
                    <button type="submit" id="registerBtn" class="btn btn-success w-100 py-2 fw-bold">Continue</button>
                </form>
                <?php endif; ?>

                <!-- Second step: waiting for the call / entering the e-mail code -->
                <div id="verifySection" class="hidden">
                    <div id="verifyCall" class="hidden text-center">
                        <h5 class="fw-bold mb-3">Confirm your number</h5>
                        <p class="small text-secondary mb-2">Call this number from your phone <b id="verifyPhone"></b>:</p>
                        <h3 class="fw-bold text-primary mb-2"><a id="verifyNumberLink" class="text-decoration-none" href="#"><?php echo $h($verify_number); ?></a></h3>
                        <p class="small text-secondary mb-3">The call is rejected automatically, so it is free. Your caller ID must not be hidden.</p>
                        <div class="d-flex justify-content-center align-items-center small text-secondary mb-3">
                            <div class="spinner-border spinner-border-sm me-2" role="status"></div> Waiting for your call…
                        </div>
                    </div>
                    <form id="verifyCodeForm" class="hidden">
                        <h5 class="fw-bold mb-3 text-center">Enter your code</h5>
                        <p class="small text-secondary mb-3 text-center">We sent a 6-digit code to <b id="verifyEmailHint"></b>.</p>
                        <div class="mb-3">
                            <input type="text" id="verifyCode" class="form-control form-control-lg text-center" inputmode="numeric" pattern="\d{6}" maxlength="6" required placeholder="123456" autocomplete="one-time-code">
                        </div>
                        <button type="submit" id="verifyCodeBtn" class="btn btn-success w-100 py-2 fw-bold mb-2">Confirm</button>
                    </form>
                    <div class="text-center">
                        <button type="button" class="btn btn-link btn-sm text-secondary text-decoration-none" onclick="cancelVerify()">Back</button>
                    </div>
                </div>

                <div class="alert alert-light border small mt-3 mb-0">
                    Need help or no access to your e-mail? Please write to
                    <a href="mailto:<?php echo $h($support_email); ?>" class="fw-bold"><?php echo $h($support_email); ?></a>.
                </div>
            </div>

            <!-- DASHBOARD CARD -->
            <div id="dashboardCard" class="card p-5 hidden" style="min-height: 600px;">
                <div class="row g-5">
                    <!-- LEFT COLUMN -->
                    <div class="col-md-7 border-end">
                        <div class="d-flex justify-content-between align-items-center mb-4">
                            <div>
                                <h3 class="mb-0 fw-bold" id="displayName">---</h3>
                                <span class="text-muted" id="displayEmail">---</span>
                            </div>
                            <div class="text-end">
                                <span class="badge bg-light text-dark border p-2 px-3 rounded-pill">
                                    <span class="status-dot" id="statusDot"></span> 
                                    <span id="statusText" class="fw-bold">---</span>
                                </span>
                            </div>
                        </div>

                        <div class="row g-3 mb-4 text-center">
                            <div class="col-6">
                                <div class="p-3 border rounded-3 bg-white shadow-sm">
                                    <span class="label-muted d-block mb-1">Balance</span>
                                    <h2 class="text-primary mb-0 fw-bold val-small">€<span id="displayBalance">0.00</span></h2>
                                </div>
                            </div>
                            <div class="col-6">
                                <div class="p-3 border rounded-3 bg-white shadow-sm">
                                    <span class="label-muted d-block mb-1">Account Code</span>
                                    <h2 class="text-dark mb-0 fw-bold val-small" id="displayAccountCode">---</h2>
                                </div>
                            </div>
                        </div>

                        <div class="credential-box mb-4">
                            <h6 class="label-muted mb-3 pb-2 border-bottom">Enhanced SIP Details</h6>
                            <div class="row g-3">
                                <div class="col-6"><span class="label-muted">Extension</span><span class="value-text" id="sipUser">---</span></div>
                                <div class="col-6"><span class="label-muted">Auth Name</span><span class="value-text" id="sipAuthName">---</span></div>
                                <div class="col-6"><span class="label-muted">Caller ID</span><span class="value-text" id="sipCallerId">---</span></div>
                                <div class="col-6"><span class="label-muted">Latency</span><span class="value-text text-success" id="latency">---</span></div>
                            </div>
                        </div>

                        <div id="historySection">
                            <h6 class="label-muted mb-3 pb-2 border-bottom">Recent Call History</h6>
                            <div class="table-responsive">
                                <table class="table table-sm history-table">
                                    <thead>
                                        <tr class="text-muted" style="font-size: 0.7rem;">
                                            <th>DATE</th>
                                            <th>DESTINATION</th>
                                            <th>DURATION</th>
                                            <th>COST</th>
                                        </tr>
                                    </thead>
                                    <tbody id="callHistoryBody">
                                        <!-- Calls injected here -->
                                    </tbody>
                                </table>
                            </div>
                        </div>
                        
                        <button onclick="handleLogout()" class="btn btn-link text-muted p-0 logout-btn text-decoration-none small">
                            <i class="bi bi-box-arrow-left me-1"></i> Sign Out
                        </button>
                    </div>

                    <!-- RIGHT COLUMN -->
                    <div class="col-md-5">
                        <div class="paypal-box text-center shadow">
                            <h5 class="fw-bold mb-4"><i class="bi bi-paypal me-2"></i> Fast Refill</h5>
                            <div class="qr-placeholder mb-4 shadow-sm">
                                <img id="paypalQR" src="" alt="PayPal QR" class="img-fluid">
                            </div>
                            <p class="mb-1">Scan to pay <span class="badge bg-warning text-dark fs-6 fw-bold">€<span id="selectedAmountLabel">25</span></span></p>
                            <p class="small mb-4 opacity-75">To: <b><?php echo $paypal_id; ?></b><br>via Friends & Family</p>
                            <a id="paypalBtn" href="#" target="_blank" class="btn btn-light w-100 fw-bold text-primary py-2 mb-4">Pay via PayPal</a>
                            <hr class="opacity-25 mb-4">
                            <form id="refillForm">
                                <div class="mb-3">
                                    <select id="refillAmount" class="form-select form-select-lg fw-bold" onchange="updateAmount(this.value)">
                                        <option value="25">€25.00</option><option value="30">€30.00</option><option value="40">€40.00</option><option value="50">€50.00</option><option value="100">€100.00</option>
                                    </select>
                                </div>
                                <button class="btn btn-warning btn-lg w-100 fw-bold shadow-sm" type="submit">Notify Admin</button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
let currentUser = '';
let currentPass = '';
let currentSession = '';
let verifyToken = '';
let verifyMethod = '';
let verifyPoll = null;
let verifyBusy = false;

/** Adds the credentials: a portal session (passwordless sign-in) or username + password (old accounts). */
function addAuth(formData) {
    if (currentSession) {
        formData.append('session', currentSession);
    } else {
        formData.append('username', currentUser);
        formData.append('password', currentPass);
    }
    return formData;
}
const PAYPAL_NAME = '<?php echo $paypal_id; ?>';
const isEmail = <?php echo $is_email ? 'true' : 'false'; ?>;
let selectedAmount = 25;
let refreshInterval = null;

function updateAmount(amt) {
    selectedAmount = amt;
    document.getElementById('selectedAmountLabel').innerText = amt;
    updatePaypalLinks();
}

function updatePaypalLinks() {
    let url = isEmail ? `https://www.paypal.com/cgi-bin/webscr?cmd=_xclick&business=${encodeURIComponent(PAYPAL_NAME)}&currency_code=EUR&amount=${selectedAmount}&item_name=Refill+for+${currentUser}` : `https://www.paypal.me/${PAYPAL_NAME}/${selectedAmount}EUR`;
    document.getElementById('paypalBtn').href = url;
    document.getElementById('paypalQR').src = `https://api.qrserver.com/v1/create-qr-code/?size=150x150&data=${encodeURIComponent(url)}`;
}

function refreshDashboard() {
    if (!currentSession && (!currentUser || !currentPass)) return;

    const formData = new FormData();
    formData.append('action', 'login');
    addAuth(formData);

    fetch('api.php', { method: 'POST', body: formData })
    .then(r => r.json())
    .then(res => {
        if (res.status === 'success') {
            updateUI(res.data, res.calls);
        } else if (res.session_expired) {
            handleLogout();
        }
    });
}

function updateUI(data, calls) {
    document.getElementById('mainCol').className = 'col-md-11 col-lg-10';
    document.getElementById('loginCard').classList.add('hidden');
    document.getElementById('dashboardCard').classList.remove('hidden');
    
    document.getElementById('displayName').innerText = data.firstname + ' ' + data.lastname;
    document.getElementById('displayEmail').innerText = data.email;
    document.getElementById('displayBalance').innerText = parseFloat(data.credit).toFixed(2);
    document.getElementById('displayAccountCode').innerText = data.accountcode;
    document.getElementById('sipUser').innerText = data['sip-username'];
    document.getElementById('sipAuthName').innerText = data['auth-name'];
    document.getElementById('sipCallerId').innerText = data['callerid'];
    document.getElementById('latency').innerText = data.latency + ' ms';
    
    const dot = document.getElementById('statusDot');
    dot.className = "status-dot " + (data['sip-status'] === 'Registered' ? 'dot-online' : 'dot-offline');
    document.getElementById('statusText').innerText = data['sip-status'];

    const body = document.getElementById('callHistoryBody');
    body.innerHTML = '';
    if (calls) {
        calls.forEach(c => {
            const tr = document.createElement('tr');
            const tdDate = document.createElement('td');
            tdDate.textContent = (c.starttime || '').substring(5, 16);
            const tdDest = document.createElement('td');
            tdDest.textContent = c.calledstation || '';
            const tdDur = document.createElement('td');
            tdDur.textContent = Math.floor(c.sessiontime / 60) + 'm ' + (c.sessiontime % 60) + 's';
            const tdCost = document.createElement('td');
            tdCost.className = 'fw-bold text-primary';
            tdCost.textContent = '€' + parseFloat(c.sessionbill).toFixed(3);
            tr.append(tdDate, tdDest, tdDur, tdCost);
            body.appendChild(tr);
        });
    }
    
    currentUser = data.accountcode || currentUser;
    updatePaypalLinks();

    // Set up auto-refresh if not already running
    if (!refreshInterval) {
        refreshInterval = setInterval(refreshDashboard, 15000);
    }
}

const VERIFY_NUMBER = <?php echo json_encode($verify_number); ?>;

window.addEventListener('load', () => {
    let saved = '';
    try { saved = sessionStorage.getItem('sinit_session') || ''; } catch (e) {}
    if (saved) {
        currentSession = saved;
        refreshDashboard();
    }
});

function showAuthAlert(msg, isError) {
    const el = document.getElementById('authAlert');
    if (!msg) {
        el.className = 'alert hidden small py-2';
        el.textContent = '';
        return;
    }
    el.className = 'alert small py-2 ' + (isError ? 'alert-danger' : 'alert-success');
    el.textContent = msg;
}

function showOnly(id) {
    ['loginForm', 'passwordForm', 'registerForm', 'verifySection'].forEach(x => {
        const el = document.getElementById(x);
        if (el) el.classList.toggle('hidden', x !== id);
    });
    const tabs = document.getElementById('authTabs');
    if (tabs) tabs.classList.toggle('hidden', id === 'verifySection');
}

function switchAuthMode(mode) {
    stopVerifyPoll();
    showAuthAlert('');
    const tabLogin = document.getElementById('tabLoginBtn');
    const tabReg = document.getElementById('tabRegisterBtn');
    if (mode === 'register' && document.getElementById('registerForm')) {
        showOnly('registerForm');
        if (tabLogin) tabLogin.classList.remove('active');
        if (tabReg) tabReg.classList.add('active');
    } else {
        showOnly('loginForm');
        if (tabReg) tabReg.classList.remove('active');
        if (tabLogin) tabLogin.classList.add('active');
    }
}

function togglePasswordForm() {
    showAuthAlert('');
    const pw = document.getElementById('passwordForm');
    showOnly(pw.classList.contains('hidden') ? 'passwordForm' : 'loginForm');
}

function postApi(fields) {
    const formData = new FormData();
    Object.keys(fields).forEach(k => formData.append(k, fields[k]));
    return fetch('api.php', { method: 'POST', body: formData }).then(r => r.json());
}

const isValidEmail = v => /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v);

function startVerify(fields, phoneLabel) {
    if (verifyBusy) return;
    verifyBusy = true;
    showAuthAlert('');
    postApi(Object.assign({ action: 'verify_start', client: 'portal' }, fields))
    .then(res => {
        verifyBusy = false;
        if (res.status !== 'success') {
            return showAuthAlert(res.message || 'Could not start, please try again.', true);
        }
        const d = res.data;
        verifyToken = d.token;
        verifyMethod = d.method;
        showOnly('verifySection');
        document.getElementById('verifyCall').classList.toggle('hidden', d.method !== 'call');
        document.getElementById('verifyCodeForm').classList.toggle('hidden', d.method !== 'email');
        if (d.method === 'call') {
            document.getElementById('verifyPhone').textContent = phoneLabel || '';
            document.getElementById('verifyNumberLink').textContent = d.verify_number;
            document.getElementById('verifyNumberLink').href = 'tel:' + d.verify_number.replace(/[^0-9+]/g, '');
            const until = Date.now() + (d.expires_in || 600) * 1000;
            stopVerifyPoll();
            verifyPoll = setInterval(() => {
                if (Date.now() > until) {
                    stopVerifyPoll();
                    return showAuthAlert('The confirmation has expired. Please start again.', true);
                }
                finishVerify('');
            }, 3000);
        } else {
            document.getElementById('verifyEmailHint').textContent = d.email_hint;
            document.getElementById('verifyCode').value = '';
            document.getElementById('verifyCode').focus();
        }
    })
    .catch(() => {
        verifyBusy = false;
        showAuthAlert('Network error, please try again.', true);
    });
}

function finishVerify(code) {
    if (!verifyToken || verifyBusy) return;
    verifyBusy = true;
    postApi({ action: 'verify_finish', token: verifyToken, code: code })
    .then(res => {
        verifyBusy = false;
        if (res.status !== 'success') {
            if (code || /expired|used/i.test(res.message || '')) {
                if (!code) stopVerifyPoll();
                showAuthAlert(res.message || 'Confirmation failed.', true);
            }
            return;
        }
        if (res.verify_status !== 'verified') return;
        stopVerifyPoll();
        verifyToken = '';
        currentSession = res.session;
        try { sessionStorage.setItem('sinit_session', currentSession); } catch (e) {}
        if (res.purpose === 'register') {
            alert('Welcome to sinitPHONE! Your account is ready. We sent you a welcome e-mail.\n\n'
                + 'Install the sinitPHONE app and sign in with your phone number - no password needed.');
        }
        showAuthAlert('');
        updateUI(res.data, res.calls || []);
    })
    .catch(() => {
        verifyBusy = false;
        if (code) showAuthAlert('Network error, please try again.', true);
    });
}

function stopVerifyPoll() {
    if (verifyPoll) clearInterval(verifyPoll);
    verifyPoll = null;
}

function cancelVerify() {
    stopVerifyPoll();
    verifyToken = '';
    switchAuthMode('login');
}

function startLogin(method) {
    const id = document.getElementById('identifier').value.trim();
    if (!id) return showAuthAlert('Please enter your phone number or e-mail address.', true);
    if (method === 'call' && id.includes('@')) {
        return showAuthAlert('Please enter your phone number to confirm by call.', true);
    }
    startVerify({ username: id, method: method }, id);
}

document.getElementById('loginForm').onsubmit = function(e) {
    e.preventDefault();
    startLogin('email');
};

document.getElementById('verifyCodeForm').onsubmit = function(e) {
    e.preventDefault();
    const code = document.getElementById('verifyCode').value.trim();
    if (!/^\d{6}$/.test(code)) return showAuthAlert('Please enter the 6-digit code from the e-mail.', true);
    finishVerify(code);
};

document.getElementById('passwordForm').onsubmit = function(e) {
    e.preventDefault();
    currentSession = '';
    currentUser = document.getElementById('username').value;
    currentPass = document.getElementById('password').value;

    const formData = new FormData();
    formData.append('action', 'login');
    addAuth(formData);

    fetch('api.php', { method: 'POST', body: formData })
    .then(r => r.json())
    .then(res => {
        if (res.status === 'success') {
            showAuthAlert('');
            updateUI(res.data, res.calls);
        } else showAuthAlert(res.message || 'Sign-in failed', true);
    })
    .catch(() => showAuthAlert('Network error, please try again.', true));
};

const registerForm = document.getElementById('registerForm');
if (registerForm) {
    registerForm.onsubmit = function(e) {
        e.preventDefault();
        const phone = document.getElementById('regUsername').value.trim();
        const email = document.getElementById('regEmail').value.trim();
        const name = document.getElementById('regName').value.trim();
        if (!phone) return showAuthAlert('Please enter your phone number.', true);
        if (!isValidEmail(email)) return showAuthAlert('Please enter a valid e-mail address.', true);
        startVerify({ username: phone, email: email, firstname: name, method: VERIFY_NUMBER ? 'call' : 'email' }, phone);
    };
}

document.getElementById('refillForm').onsubmit = function(e) {
    e.preventDefault();
    const amount = document.getElementById('refillAmount').value;
    const formData = new FormData();
    formData.append('action', 'manual_refill');
    addAuth(formData);
    formData.append('amount', amount);
    fetch('api.php', { method: 'POST', body: formData })
    .then(r => r.json())
    .then(res => alert(res.message));
};

function handleLogout() {
    if (refreshInterval) clearInterval(refreshInterval);
    const done = () => location.reload();
    try { sessionStorage.removeItem('sinit_session'); } catch (e) {}
    try { localStorage.removeItem('sinit_username'); localStorage.removeItem('sinit_password'); } catch (e) {}
    if (currentSession) {
        postApi({ action: 'logout', session: currentSession }).then(done, done);
    } else {
        done();
    }
}
</script>
</body>
</html>
