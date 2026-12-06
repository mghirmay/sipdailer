-- Upgrade an existing sinitphone database for app 2.2 (passwordless sign-in). Safe to run more than once:
--   mysql sinitphone < upgrade-2.2.sql
-- Existing customers count as verified (they were set up by the admin / MagnusBilling).
ALTER TABLE users ADD COLUMN IF NOT EXISTS phone_verified TINYINT(1) NOT NULL DEFAULT 1 AFTER is_admin;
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
CREATE TABLE IF NOT EXISTS portal_sessions (
    token_hash CHAR(64)     NOT NULL,
    user_id    INT UNSIGNED NOT NULL,
    expires_at DATETIME     NOT NULL,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (token_hash),
    KEY ix_portal_sessions_user (user_id),
    CONSTRAINT fk_portal_sessions_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
