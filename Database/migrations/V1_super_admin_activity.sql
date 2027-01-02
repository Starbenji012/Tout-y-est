-- Super Admin invitations and append-only global administrative activity log.
-- Apply after V1_auth_security_hardening.sql. This migration is additive.
CREATE TABLE admin_invitation (
    id_invitation BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    id_utilisateur BIGINT UNSIGNED NOT NULL,
    id_createur BIGINT UNSIGNED NULL,
    token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    date_creation_utc DATETIME NOT NULL,
    date_expiration_utc DATETIME NOT NULL,
    date_envoi_utc DATETIME NULL,
    date_acceptation_utc DATETIME NULL,
    date_revocation_utc DATETIME NULL,
    CONSTRAINT pk_admin_invitation PRIMARY KEY (id_invitation),
    CONSTRAINT uq_admin_invitation_token UNIQUE (token_hash),
    CONSTRAINT fk_admin_invitation_user FOREIGN KEY (id_utilisateur)
        REFERENCES utilisateur (id_utilisateur) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_admin_invitation_creator FOREIGN KEY (id_createur)
        REFERENCES utilisateur (id_utilisateur) ON DELETE SET NULL ON UPDATE RESTRICT,
    INDEX idx_admin_invitation_user_state (id_utilisateur, date_acceptation_utc, date_revocation_utc, date_expiration_utc),
    INDEX idx_admin_invitation_expiration (date_expiration_utc)
) ENGINE=InnoDB;

CREATE TABLE journal_activite_admin (
    id_activite BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    id_auteur BIGINT UNSIGNED NULL,
    role_auteur VARCHAR(20) NOT NULL,
    action VARCHAR(80) NOT NULL,
    type_cible VARCHAR(40) NOT NULL,
    id_cible BIGINT UNSIGNED NULL,
    resume VARCHAR(500) NOT NULL,
    resultat VARCHAR(20) NOT NULL DEFAULT 'success',
    date_creation_utc DATETIME NOT NULL,
    CONSTRAINT pk_journal_activite_admin PRIMARY KEY (id_activite),
    CONSTRAINT fk_journal_activite_admin_auteur FOREIGN KEY (id_auteur)
        REFERENCES utilisateur (id_utilisateur) ON DELETE SET NULL ON UPDATE RESTRICT,
    CONSTRAINT chk_journal_activite_admin_resultat CHECK (resultat IN ('success','failure')),
    INDEX idx_journal_activite_admin_date (date_creation_utc, id_activite),
    INDEX idx_journal_activite_admin_auteur (id_auteur, date_creation_utc),
    INDEX idx_journal_activite_admin_action (action, date_creation_utc)
) ENGINE=InnoDB;
