-- sinitPHONE database (replaces MagnusBilling's `mbilling`). MariaDB 10.5 / MySQL 5.7+.
--
-- Setup on the server (as root):
--   mysql -e "CREATE DATABASE sinitphone CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
--   mysql -e "CREATE USER 'sinitphone'@'localhost' IDENTIFIED BY '<password>'"
--   mysql -e "GRANT SELECT, INSERT, UPDATE, DELETE ON sinitphone.* TO 'sinitphone'@'localhost'"
--   mysql sinitphone < schema.sql
-- Re-running this file is safe (CREATE TABLE IF NOT EXISTS).

CREATE TABLE IF NOT EXISTS users (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    mbilling_id     INT UNSIGNED NULL,                 -- pkg_user.id, keeps the migration idempotent
    username        VARCHAR(64)  NOT NULL,             -- usually the customer's phone number
    firstname       VARCHAR(100) NOT NULL DEFAULT '',
    lastname        VARCHAR(100) NOT NULL DEFAULT '',
    email           VARCHAR(190) NOT NULL DEFAULT '',
    password_hash   VARCHAR(255) NOT NULL DEFAULT '',  -- password_hash(), or "md5:<digest>" until next login
    password_source ENUM('mbilling','local') NOT NULL DEFAULT 'local', -- 'local' = never overwritten by the migration
    credit          DECIMAL(10,4) NOT NULL DEFAULT 0,
    active          TINYINT(1)   NOT NULL DEFAULT 1,
    is_admin        TINYINT(1)   NOT NULL DEFAULT 0,
    -- 0 = self-registered without confirming the number by call: calls go out with the caller ID hidden.
    phone_verified  TINYINT(1)   NOT NULL DEFAULT 1,
    created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_users_username (username),
    UNIQUE KEY uq_users_mbilling (mbilling_id),
    KEY ix_users_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sip_accounts (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    mbilling_id INT UNSIGNED NULL,                     -- pkg_sip.id
    user_id     INT UNSIGNED NOT NULL,
    name        VARCHAR(80)  NOT NULL,                 -- SIP peer name = SIP username
    secret      VARCHAR(80)  NOT NULL,
    callerid    VARCHAR(80)  NOT NULL DEFAULT '',
    codecs      VARCHAR(100) NOT NULL DEFAULT 'gsm,alaw,ulaw',
    host        VARCHAR(80)  NOT NULL DEFAULT 'dynamic',
    nat         VARCHAR(40)  NOT NULL DEFAULT 'force_rport,comedia',
    active      TINYINT(1)   NOT NULL DEFAULT 1,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_sip_name (name),
    UNIQUE KEY uq_sip_mbilling (mbilling_id),
    KEY ix_sip_user (user_id),
    CONSTRAINT fk_sip_user FOREIGN KEY (user_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS trunks (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    mbilling_id INT UNSIGNED NULL,                     -- pkg_trunk.id
    name        VARCHAR(80)  NOT NULL,                 -- chan_sip peer name, used in Dial(SIP/<name>/…)
    host        VARCHAR(120) NOT NULL,
    username    VARCHAR(80)  NOT NULL DEFAULT '',
    secret      VARCHAR(80)  NOT NULL DEFAULT '',
    fromuser    VARCHAR(80)  NOT NULL DEFAULT '',      -- chan_sip fromuser (defaults to username)
    fromdomain  VARCHAR(120) NOT NULL DEFAULT '',
    register    TINYINT(1)   NOT NULL DEFAULT 0,
    -- 0 = no chan_sip peer/registration is written; Dial(SIP/<name>/…) then goes straight to host <name>
    -- unauthenticated. That is how MagnusBilling reaches voicetrading.com (accepted by our server's IP),
    -- so the migration doesn't change it (set by hand, see README Phase 1).
    define_peer TINYINT(1)   NOT NULL DEFAULT 1,
    dial_prefix VARCHAR(20)  NOT NULL DEFAULT '',      -- prepended to the international number, e.g. 00000
    codecs      VARCHAR(100) NOT NULL DEFAULT 'alaw,ulaw,gsm,g729',
    active      TINYINT(1)   NOT NULL DEFAULT 1,
    PRIMARY KEY (id),
    UNIQUE KEY uq_trunk_name (name),
    UNIQUE KEY uq_trunk_mbilling (mbilling_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rates (
    id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
    mbilling_id       INT UNSIGNED NULL,               -- pkg_rate.id
    prefix            VARCHAR(20)  NOT NULL,           -- international format without 00, e.g. 491
    destination       VARCHAR(100) NOT NULL DEFAULT '',
    price_per_min     DECIMAL(10,4) NOT NULL,
    min_seconds       INT UNSIGNED NOT NULL DEFAULT 60, -- 1st billing block (60 = per-minute)
    increment_seconds INT UNSIGNED NOT NULL DEFAULT 60, -- subsequent blocks (60 = per-minute)
    trunk_id          INT UNSIGNED NOT NULL,
    active            TINYINT(1)   NOT NULL DEFAULT 1,
    PRIMARY KEY (id),
    UNIQUE KEY uq_rate_prefix (prefix),
    UNIQUE KEY uq_rate_mbilling (mbilling_id),
    CONSTRAINT fk_rate_trunk FOREIGN KEY (trunk_id) REFERENCES trunks (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS calls (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    mbilling_id   INT UNSIGNED NULL,                   -- pkg_cdr.id for migrated history
    user_id       INT UNSIGNED NOT NULL,
    sip_name      VARCHAR(80)  NOT NULL DEFAULT '',
    called_number VARCHAR(40)  NOT NULL,
    destination   VARCHAR(100) NOT NULL DEFAULT '',
    started_at    DATETIME     NOT NULL,
    answered_at   DATETIME     NULL,
    seconds       INT UNSIGNED NOT NULL DEFAULT 0,     -- answered (talk) time
    price_per_min DECIMAL(10,4) NULL,
    cost          DECIMAL(10,4) NOT NULL DEFAULT 0,
    trunk_id      INT UNSIGNED NULL,
    hangup_cause  VARCHAR(40)  NOT NULL DEFAULT '',    -- Dial status (ANSWER, BUSY, NOANSWER, …)
    uniqueid      VARCHAR(64)  NULL,                   -- Asterisk UNIQUEID; prevents double billing
    PRIMARY KEY (id),
    UNIQUE KEY uq_calls_uniqueid (uniqueid),
    UNIQUE KEY uq_calls_mbilling (mbilling_id),
    KEY ix_calls_user_started (user_id, started_at),
    CONSTRAINT fk_calls_user FOREIGN KEY (user_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS refills (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    mbilling_id  INT UNSIGNED NULL,                    -- pkg_refill.id
    request_key  CHAR(40)     NULL,                    -- sha1 of an imported Phase-0 refill request line
    user_id      INT UNSIGNED NOT NULL,
    amount       DECIMAL(10,4) NOT NULL,
    note         VARCHAR(255) NOT NULL DEFAULT '',
    method       VARCHAR(40)  NOT NULL DEFAULT 'manual',
    status       ENUM('pending','confirmed','rejected') NOT NULL DEFAULT 'pending',
    created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_by   INT UNSIGNED NULL,                    -- admin user, NULL = customer / migration
    confirmed_at DATETIME     NULL,
    confirmed_by INT UNSIGNED NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_refill_mbilling (mbilling_id),
    UNIQUE KEY uq_refill_request (request_key),
    KEY ix_refill_user (user_id),
    KEY ix_refill_status (status),
    CONSTRAINT fk_refill_user FOREIGN KEY (user_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Failed portal/API logins, for rate limiting (rows older than the window are deleted on the fly).
CREATE TABLE IF NOT EXISTS login_attempts (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    username   VARCHAR(190) NOT NULL,
    ip         VARCHAR(45)  NOT NULL,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY ix_login_user_ip (username, ip, created_at),
    KEY ix_login_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Passwordless sign-in / registration: the customer confirms the phone number by calling the verification
-- number (method call, confirmed by the AGI) or enters a code sent by e-mail (method email). Single use.
CREATE TABLE IF NOT EXISTS verifications (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    token_hash  CHAR(64)     NOT NULL,                 -- sha256 of the token only the app/portal knows
    client      ENUM('app','portal') NOT NULL,
    method      ENUM('call','email') NOT NULL,
    purpose     ENUM('register','login') NOT NULL,
    username    VARCHAR(64)  NOT NULL,                 -- normalized phone number (call verification matches on it)
    user_id     INT UNSIGNED NULL,                     -- existing account (login)
    email       VARCHAR(190) NOT NULL DEFAULT '',
    firstname   VARCHAR(100) NOT NULL DEFAULT '',
    lastname    VARCHAR(100) NOT NULL DEFAULT '',
    code_hash   VARCHAR(255) NOT NULL DEFAULT '',      -- e-mail code (password_hash)
    attempts    TINYINT UNSIGNED NOT NULL DEFAULT 0,
    verified_at DATETIME     NULL,                     -- set when the call came in
    expires_at  DATETIME     NOT NULL,
    ip          VARCHAR(45)  NOT NULL DEFAULT '',
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_verif_token (token_hash),
    KEY ix_verif_username (username, method, expires_at),
    CONSTRAINT fk_verif_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Web portal sign-ins by e-mail code / call (the app uses its SIP secret instead).
CREATE TABLE IF NOT EXISTS portal_sessions (
    token_hash CHAR(64)     NOT NULL,
    user_id    INT UNSIGNED NOT NULL,
    expires_at DATETIME     NOT NULL,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (token_hash),
    KEY ix_portal_sessions_user (user_id),
    CONSTRAINT fk_portal_sessions_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Key/value state, e.g. cutover_at (once set, the migration refuses to overwrite balances).
CREATE TABLE IF NOT EXISTS meta (
    k VARCHAR(64)  NOT NULL,
    v VARCHAR(255) NOT NULL,
    PRIMARY KEY (k)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
