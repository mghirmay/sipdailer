<?php
/**
 * sinitPHONE backend configuration.
 *
 * Install on the server as /etc/sinitphone/config.php (outside the web root):
 *   tools/install.sh does it: owner root, group asterisk, mode 640 (the AGI runs as asterisk; Apache and
 *   php-fpm run as www-data, which is in the asterisk group on synitlabs.de).
 *
 * Another path can be given in the SINITPHONE_CONFIG environment variable (used by the tests).
 */
return [
    // New database (see sql/schema.sql).
    'db' => [
        'dsn'  => 'mysql:host=localhost;dbname=sinitphone;charset=utf8mb4',
        'user' => 'sinitphone',
        'pass' => 'CHANGE_ME',
    ],

    // Old MagnusBilling database, only read by migrate/migrate-from-mbilling.php and
    // tools/rollback-balances.php (which writes balances back during a rollback).
    'mbilling_db' => [
        'dsn'  => 'mysql:host=localhost;dbname=mbilling;charset=utf8mb4',
        'user' => 'mbillingUser',
        'pass' => 'CHANGE_ME',
    ],

    // Numbers starting with a single 0 are national numbers of this country.
    'default_country_code' => '49',

    // Hard upper limit for one call, whatever the credit.
    'max_call_seconds' => 7200,
    // Calls the remaining credit pays for less than this many seconds are rejected up front.
    'min_call_seconds' => 10,
    // Simultaneous calls per customer (each call is allowed the full credit, so >1 could overspend).
    'max_concurrent_calls' => 1,

    // Sound files played when a call is rejected (Asterisk core sounds by default; MagnusBilling's own
    // prompts live in /var/lib/asterisk/sounds/ too and can be used instead).
    'sounds' => [
        'no_rate'     => 'cannot-complete-as-dialed',
        'no_credit'   => 'ss-noservice',
        'inactive'    => 'ss-noservice',
        'busy_limit'  => 'all-circuits-busy-now',
    ],

    // Asterisk Manager Interface, used by the admin page to run "sip reload" after SIP changes.
    'ami' => [
        'host'   => '127.0.0.1',
        'port'   => 5038,
        'user'   => 'sinitphone',
        'secret' => 'CHANGE_ME',
    ],

    // Files written by tools/generate-sip-config.php (and by the admin page).
    'asterisk' => [
        'sip_users_conf'  => '/etc/asterisk/sip_sinitphone_users.conf',
        'sip_trunks_conf' => '/etc/asterisk/sip_sinitphone_trunks.conf',
        'sip_register_conf' => '/etc/asterisk/sip_sinitphone_register.conf',
        'user_context'    => 'sinitphone',
    ],

    // Phase-0 API wrote pending PayPal refill requests here; the migration imports them.
    'refill_request_log' => '/var/lib/sinitphone/refill-requests.log',

    // Portal / API. Requests over plain HTTP are refused unless this is false.
    'require_https' => true,
    'paypal_name' => 'synitlab@gmail.com',
    'min_refill'  => 25,
    'max_refill'  => 500,
    // Failed logins per username+IP within login_window_seconds before further attempts are refused.
    'login_max_attempts'   => 8,
    'login_window_seconds' => 900,
    // Self-registration from the app / portal (starts with EUR 0 credit).
    'allow_registration' => false,

    // Passwordless sign-in (app 2.2 / portal). Customers confirm their phone number by calling 'number' from
    // their mobile; the call arrives on trunk 'trunk' (add it in the admin page, register = 1) and is
    // rejected unanswered. Empty number = call verification off: sign-in by e-mail code only, and new
    // accounts confirmed by e-mail call out with their caller ID hidden.
    'verify' => [
        'number'         => '',          // e.g. '+49 711 1234567', shown in the app/portal
        'trunk'          => 'sipgate',
        'ttl_seconds'    => 600,
        'max_attempts'   => 5,           // per IP and per phone number / e-mail ...
        'window_seconds' => 3600,        // ... within this window
    ],
    'portal_session_seconds' => 43200,
    // Accounts whose phone number was not confirmed by call (users.phone_verified = 0) call out with the
    // caller ID hidden, so nobody can present someone else's number. false = show the number they entered.
    'hide_unverified_caller_id' => true,

    // E-mails (welcome, sign-in codes). Sent with PHP mail() -> msmtp (see backend/README.md); with Gmail the
    // sender must be the Gmail account itself.
    'mail_from'     => 'sinitPHONE <synitlab@gmail.com>',
    'support_email' => 'synitlab@gmail.com',
    'portal_url'    => 'https://synitlabs.de/webAPI/login.php',

    // Override MagnusBilling's initblock/billingblock (1/1) during migration: 60/60 = per-minute billing.
    'rate_min_seconds'       => 60,
    'rate_increment_seconds' => 60,
];
