# sinitPHONE backend (MagnusBilling replacement)

Server-side code that replaces MagnusBilling on synitlabs.de: own database, Asterisk AGI billing, and the
tools for migrating and cutting over. The plan and the reasons behind it are in
`../../Documentation/magnusbilling-replacement-plan.md`.

PHP 7.4 compatible (Debian 11), no Composer dependencies.

| Path | What |
|---|---|
| `sql/schema.sql` | `sinitphone` database |
| `lib/` | shared code: `Billing.php` (rates/cost, pure), `CallRouter.php` (route + bill), `Agi.php`, `Passwords.php`, `bootstrap.php` (config + PDO) |
| `agi/sinitphone.php` | the AGI script → `/var/lib/asterisk/agi-bin/` |
| `asterisk/extensions_sinitphone.conf` | dialplan, context `[sinitphone]` |
| `migrate/migrate-from-mbilling.php` | idempotent `mbilling` → `sinitphone` copy |
| `tools/` | `install.sh`, `backup-magnusbilling.sh`, `inspect-mbilling.sh`, `compare-charges.php` |
| `config.sample.php` | → `/etc/sinitphone/config.php` (outside the web root) |
| `tests/` | `php tests/run.php` |

## Tests

```bash
php tests/run.php                       # unit tests (billing, passwords, AGI protocol)
# database tests need a throwaway MySQL/MariaDB; they create and DROP sp_test_sinitphone / sp_test_mbilling
SINITPHONE_TEST_DSN='mysql:host=127.0.0.1;port=3306' SINITPHONE_TEST_USER=root SINITPHONE_TEST_PASS=… php tests/run.php
```

`tests/fixtures/mbilling-fixture.sql` imitates MagnusBilling 7's tables with made-up customers. It was
written without access to the live schema — compare it with the output of `tools/inspect-mbilling.sh`
before the first real migration.

## Runbook

All commands run on the server as root unless noted.

### Phase 0 — API fix and backups

1. Deploy the fixed MagnusBilling-backed API — `backend/rollback/magnusbillingApi-mbilling.php` (since Phase 5
   `webAPI/magnusbillingApi.php` is the alias of the new API) — as `/var/www/html/webAPI/magnusbillingApi.php`, and add to
   its `config.php`: `define('REFILL_REQUEST_LOG', '/var/lib/sinitphone/refill-requests.log');`
   (`install -d -m 770 -o root -g www-data /var/lib/sinitphone`). Check:
   `curl -s 'https://synitlabs.de/webAPI/magnusbillingApi.php?action=user_info&username=x'` → `Credentials required`.
2. Release the Android app update (it now sends the password with `balance`/`call`/`user_info`).
   Installed old versions keep working for login/calls; only their balance and history refresh fail.
3. Delete the public test scripts: `/var/www/html/sinitphone/test_api.php`, `webAPI/test_cdr.php`,
   `webAPI/test_modules.php`.
4. `bash tools/backup-magnusbilling.sh` and copy the archive off the server.

### Phase 1 — database and migration

```bash
# from your machine, in SinitPhoneApp/ (cutover.sh later needs webAPI/ next to backend/):
scp -r backend webAPI root@synitlabs.de:/root/sinitphone/
cd /root/sinitphone/backend && bash tools/install.sh
mysql -e "CREATE DATABASE sinitphone CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
mysql -e "CREATE USER 'sinitphone'@'localhost' IDENTIFIED BY '<pw>'; GRANT SELECT,INSERT,UPDATE,DELETE ON sinitphone.* TO 'sinitphone'@'localhost'"
mysql sinitphone < /opt/sinitphone/sql/schema.sql
vi /etc/sinitphone/config.php                                    # db + mbilling_db credentials
bash /opt/sinitphone/tools/inspect-mbilling.sh                   # compare with the fixture / migration
php /opt/sinitphone/migrate/migrate-from-mbilling.php --dry-run
php /opt/sinitphone/migrate/migrate-from-mbilling.php
```

The report must show the same credit total for both databases.

**voicetrading.com has no SIP peer** (checked 2026-12-05): MagnusBilling dials `SIP/voicetrading.com/00000<number>`
straight to the host without registering or authenticating (voicetrading accepts our server's IP), and the login
stored in `pkg_trunk` hasn't been used since at least 2023. To keep exactly that behaviour:
`mysql sinitphone -e "UPDATE trunks SET define_peer = 0 WHERE name = 'voicetrading.com'"` (re-runs of the
migration keep it). Only switch it to 1 after testing the trunk login with voicetrading.

### Phase 2/3 — AGI and side-by-side test with one account

1. **Check MagnusBilling's real dial string** before trusting ours: make a call through MagnusBilling while
   watching `asterisk -rvvv` (or `grep 'Dial(' /var/log/asterisk/full | tail`). Ours is
   `SIP/<trunks.name>/<trunks.dial_prefix><number>`, e.g. `SIP/voicetrading.com/00000491701234567`.
   If it differs, fix `trunks.name` / `trunks.dial_prefix` in the database.
2. Dialplan: `cp /opt/sinitphone/asterisk/extensions_sinitphone.conf /etc/asterisk/`, add
   `#include extensions_sinitphone.conf` to `/etc/asterisk/extensions.conf`, `asterisk -rx "dialplan reload"`,
   check with `asterisk -rx "dialplan show sinitphone"`.
3. Switch **only `mghirmay`**: in the MagnusBilling UI (SIP Users → mghirmay) set *Context* to `sinitphone`
   and save — MagnusBilling regenerates `sip_magnus_user.conf` with it, so it is not overwritten later.
   (A second peer definition with the same name in our own file would clash with MagnusBilling's.)
   Check: `asterisk -rx "sip show peer mghirmay" | grep -i context`.
   Run the migration again so mghirmay's balance in `sinitphone` is current.
4. Test calls (watch `asterisk -rvvv`; every call should log `sinitphone route …` and `sinitphone bill …`):

   | Case | Expected |
   |---|---|
   | German mobile, hang up yourself | `calls` row, `ANSWER`, cost = seconds × 0.10/60 |
   | Eritrea mobile, other side hangs up | same at 0.21/min |
   | Busy number / unreachable number | row with `BUSY` / `CHANUNAVAIL` / `NOANSWER`, cost 0 |
   | Out of credit mid-call: set `credit` to e.g. 0.10 in `sinitphone.users`, call Eritrea | cut off after ~28 s, warning tone 60 s before only if the limit is longer |
   | No rate (e.g. a UK number) | announcement, no answer, row `NO_RATE`, cost 0 |
   | Credit too low for 10 s | announcement, row `NO_CREDIT` |

5. `php /opt/sinitphone/tools/compare-charges.php --user=mghirmay` must report that all charges match.
6. Undo the test at any time: set mghirmay's context back to `billing` in MagnusBilling.
   (Test calls only change mghirmay's balance in `sinitphone`; the next migration run overwrites it from
   `mbilling`.)

Billing failures never drop a call silently: they go to `/var/log/asterisk/sinitphone-billing-errors.log`
with everything needed to bill by hand.

### Phase 4 — new API, portal, admin page

Code: `webAPI/api.php` (new API on `sinitphone`), `webAPI/admin/` (admin page), `webAPI/sinitphone_bootstrap.php`
(finds `/opt/sinitphone/lib`). The portal (`webAPI/login.php`) keeps calling `magnusbillingApi.php`, which
becomes an alias of `api.php` at the cutover. `ProjectWebSites/public/sinitphone/login.php` only redirects
here now — delete the old copies on the server: `rm -r /var/www/html/sinitphone/{magnusbillingApi.php,vendor,test_api.php,config.php,config.sample.php}`.

1. Copy `webAPI/api.php`, `webAPI/sinitphone_bootstrap.php` and `webAPI/admin/` to `/var/www/html/webAPI/`
   (**not** `magnusbillingApi.php` — that switches the live API; `cutover.sh` does it). `bash tools/install.sh` again for the new `lib/` files.
2. In `/etc/sinitphone/config.php` set the `ami` user (see Phase 6 for creating it now instead of later).
3. Let the web server write the generated SIP files (they aren't included by `sip.conf` before the cutover):
   ```bash
   touch /etc/asterisk/sip_sinitphone_{users,trunks,register}.conf
   chgrp www-data /etc/asterisk/sip_sinitphone_{users,trunks,register}.conf
   chmod 664 /etc/asterisk/sip_sinitphone_{users,trunks,register}.conf
   ```
4. Test against the migrated data before anything is switched: log in at
   `https://synitlabs.de/webAPI/admin/` as `root` (MagnusBilling's admin password), and
   `curl -s -d action=login -d username=<customer> -d password=<pw> https://synitlabs.de/webAPI/api.php`.
   Changes made now are overwritten by the final migration run.
5. Optional hardening: restrict `/webAPI/admin/` to known IPs or add HTTP basic auth in Apache.

API rules: every action needs `username` + `password` in the POST body (never the URL), failed logins are
limited per username+IP and per IP (`login_max_attempts`, `login_window_seconds`), plain HTTP is refused
(`require_https`), `manual_refill` only creates a *pending* top-up that an admin confirms under *Top-ups*,
and `action=register` is gated behind `allow_registration` (off by default, €0 start credit, IP rate limit).

### Phase 5 — cutover (~30 min at a quiet time)

Before the day:
- Compare the generated SIP config with MagnusBilling's:
  `php /opt/sinitphone/tools/generate-sip-config.php --print` vs. `/etc/asterisk/sip_magnus_user.conf`,
  `sip_magnus.conf`, `sip_magnus_register.conf`. Peer names, secrets, the trunk name/host/login and the
  register line must match; add any trunk option MagnusBilling sets that we lack (e.g. `fromdomain`) in
  `lib/SipConfig.php`.
- Copy the current repo state to the server again (`scp -r backend webAPI …`, `bash tools/install.sh`).

Cutover:
```bash
bash /root/sinitphone/backend/tools/cutover.sh
```
It checks everything first and changes nothing until you type `yes`. Then: backups to
`/root/backups/cutover-<stamp>/`, final migration, `meta.cutover_at` set (the migration refuses to run from now
on), SIP files generated, the three `#include sip_magnus*.conf` in `sip.conf` replaced, API switched
(`magnusbillingApi.php` → alias of `api.php`, admin page installed), `sip reload` + `dialplan reload`.
Phones need no changes. Then make test calls and log in to the app.

Rollback (< 1 min): `bash /root/sinitphone/backend/tools/rollback.sh /root/backups/cutover-<stamp>` — writes
balances changed since the cutover back to `mbilling` (`tools/rollback-balances.php`), restores `sip.conf` and
the MagnusBilling API, reloads, clears `cutover_at`.

### Phase 6 — decommission (after ~2 weeks without problems)

Nothing here is automated on purpose; each step is easy to check by hand.

1. **AMI**: add the user from `asterisk/manager_sinitphone.conf` (can be done any time before), set it in
   `/etc/sinitphone/config.php`, `asterisk -rx "manager reload"`; then delete the `[magnus]` user (secret
   `magnussolution`) from `manager.conf` and reload again. Check the admin page's "Rewrite SIP config" still reloads.
2. **Cron**: remove the 16 `php /var/www/html/mbilling/cron.php …` lines from `crontab -e` (the Phase-0 backup has
   a copy in `root-crontab.txt`).
3. **Voicemail** (decided 2026-12-06: dropped, 11 boxes never used): `*111` is already removed from
   `extensions_sinitphone.conf`. Turn off realtime: remove the `voicemail` line from `extconfig.conf` and
   `noload => res_config_mysql.so` in `modules.conf`, `asterisk -rx "core restart when convenient"`.
4. Remove `extensions_magnus.conf` / `sip_magnus*.conf` / `iax_magnus*.conf` includes and files (keep copies).
5. **Web**: `mv /var/www/html/mbilling /root/mbilling-webroot-archive`; delete `/var/www/html/indexMBilling.php`
   (and `ProjectWebSites/public/indexMBilling.php`), `webAPI/vendor/`, `webAPI/config.php`
   (MagnusBilling API keys) and `backend/rollback/` in this repo — after this, rollback is no longer possible.
6. **Database**: final `mysqldump mbilling | gzip` copied off the server, then `DROP DATABASE mbilling` and
   `DROP USER 'mbillingUser'@'localhost'`; remove `mbilling_db` from `/etc/sinitphone/config.php`.
7. Also on the server: switch off `Options Indexes` for `/var/www/html`.
8. Update the docs: `SinitPhoneApp/CLAUDE.md` (web API section), the workspace `CLAUDE.md`, the plan.

## Passwordless sign-in (app 2.2, portal)

Customers never see a password. They confirm their phone number with a free call, or get a one-time code
by e-mail:

| Step | How |
|---|---|
| Register (app/portal) | phone + e-mail (+ name) → **call** the verification number from that phone → account with a random SIP secret, welcome e-mail |
| New phone / reinstall | phone number → call (or e-mail code) → **new** SIP secret, the old device stops working |
| Portal sign-in | phone or e-mail → e-mail code (or call) → portal session (`portal_sessions`), the app's secret is untouched |
| No e-mail access | customer writes to `support_email` |

API: `verify_methods`, `verify_start`, `verify_finish` (the app polls it while the customer calls), `logout`;
`login`/`user_info`/`call`/`balance`/`manual_refill` take a portal `session` instead of username/password.
The old `register` action answers "please update the app". Password sign-in still works for old accounts.

**Verification call:** a number at a SIP provider (e.g. sipgate basic) as a trunk named like `verify.trunk`
(admin page → trunks, `register = 1`, `define_peer = 1`); its calls land in `[sinitphone-verify]`, where
`AGI(sinitphone.php,verify)` confirms the open verification for the caller ID and the call is rejected
unanswered (`Hangup(17)`). A verification is only confirmed when exactly one is open for that number. Only
calls arriving on that trunk peer count (`allowguest=no` in `sip.conf`). Set `verify.number` once it works;
while it is empty, new accounts confirm their e-mail by code (the phone number is taken as entered) and call
out with the caller ID hidden (`users.phone_verified = 0`, switch: `hide_unverified_caller_id`) until they
sign in once by call.

**Upgrade an existing server** (order matters: the database first, the AGI reads `phone_verified`):
```bash
mysql sinitphone < sql/upgrade-2.2.sql
install -m 644 lib/*.php /opt/sinitphone/lib/ && install -m 755 agi/sinitphone.php /var/lib/asterisk/agi-bin/
cp asterisk/extensions_sinitphone.conf /etc/asterisk/ && asterisk -rx "dialplan reload"
# webAPI/api.php, login.php, sinitphone_bootstrap.php -> /var/www/html/webAPI/; new config keys from config.sample.php
```

**E-mail via msmtp + Gmail** (send-only: no daemon, no open port, nothing that could relay spam):
```bash
apt-get install -y msmtp
# /etc/msmtprc  (root:www-data, mode 640 — contains the Gmail app password)
#   defaults / auth on / tls on / tls_trust_file /etc/ssl/certs/ca-certificates.crt / logfile /var/log/msmtp.log
#   account gmail / host smtp.gmail.com / port 587 / from synitlab@gmail.com / user synitlab@gmail.com
#   passwordeval cat /etc/sinitphone/gmail-app-password
#   account default : gmail
# php.ini (fpm + apache2 + cli): sendmail_path = "/usr/bin/msmtp -t"
```
The app password is a Google "App password" (2-step verification required), revocable at any time. Gmail
allows ~500 messages/day and always sends as the Gmail account, so `mail_from` must be that address.
