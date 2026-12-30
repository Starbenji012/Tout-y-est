-- Additive authentication hardening. Do not apply to the main local or production database without approval.
ALTER TABLE utilisateur
    ADD COLUMN auth_session_version BIGINT UNSIGNED NOT NULL DEFAULT 1 AFTER statut;

CREATE TABLE auth_rate_limit (
    scope VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    subject_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    failure_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    window_started_at DATETIME NOT NULL,
    blocked_until DATETIME NULL,
    expires_at DATETIME NOT NULL,
    PRIMARY KEY (scope, subject_hash),
    INDEX idx_auth_rate_limit_expiration (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
