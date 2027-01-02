-- TOTP administratif V1. Appliquer après V1_auth_security_hardening.sql.
-- Les secrets restent chiffrés applicativement; la clé n'est jamais stockée en base.
CREATE TABLE admin_totp (
    id_utilisateur BIGINT UNSIGNED NOT NULL,
    secret_cipher VARBINARY(512) NULL,
    pending_secret_cipher VARBINARY(512) NULL,
    pending_expires_at DATETIME NULL,
    pending_reason VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NULL,
    enabled_at DATETIME NULL,
    last_used_timestep BIGINT UNSIGNED NULL,
    factor_version BIGINT UNSIGNED NOT NULL DEFAULT 1,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT pk_admin_totp PRIMARY KEY (id_utilisateur),
    CONSTRAINT fk_admin_totp_user FOREIGN KEY (id_utilisateur)
        REFERENCES utilisateur (id_utilisateur) ON DELETE CASCADE ON UPDATE RESTRICT,
    CONSTRAINT chk_admin_totp_pending_reason CHECK (pending_reason IS NULL OR pending_reason IN ('initial','rotation')),
    CONSTRAINT chk_admin_totp_state CHECK (
        (pending_secret_cipher IS NULL AND pending_expires_at IS NULL AND pending_reason IS NULL)
        OR (pending_secret_cipher IS NOT NULL AND pending_expires_at IS NOT NULL AND pending_reason IS NOT NULL)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE admin_totp_recovery_code (
    id_recovery_code BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    id_utilisateur BIGINT UNSIGNED NOT NULL,
    code_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    used_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_admin_totp_recovery_code PRIMARY KEY (id_recovery_code),
    CONSTRAINT fk_admin_totp_recovery_user FOREIGN KEY (id_utilisateur)
        REFERENCES utilisateur (id_utilisateur) ON DELETE CASCADE ON UPDATE RESTRICT,
    INDEX idx_admin_totp_recovery_available (id_utilisateur, used_at, id_recovery_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
