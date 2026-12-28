-- Réclamations client V1 + clé Outbox distincte par réclamation.
-- Prérequis : V1_notifications_outbox.sql, V1_order_cancellation.sql et
-- V1_notification_outbox_cancellation_status.sql appliquées sur cet environnement.
-- Migration rejouable ; à appliquer explicitement et jamais au démarrage applicatif.
CREATE TABLE IF NOT EXISTS reclamation (
    id_reclamation BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    id_commande BIGINT UNSIGNED NOT NULL,
    id_utilisateur BIGINT UNSIGNED NOT NULL,
    motif VARCHAR(32) NOT NULL,
    description TEXT NOT NULL,
    statut VARCHAR(20) NOT NULL DEFAULT 'recue',
    reponse_client TEXT NULL,
    id_administrateur_maj BIGINT UNSIGNED NULL,
    date_creation DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    date_mise_a_jour DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    date_cloture DATETIME NULL,
    id_commande_ouverte BIGINT UNSIGNED GENERATED ALWAYS AS (
        CASE WHEN statut IN ('recue','en_traitement') THEN id_commande ELSE NULL END
    ) STORED,
    PRIMARY KEY (id_reclamation),
    CONSTRAINT uq_reclamation_commande_ouverte UNIQUE (id_commande_ouverte),
    CONSTRAINT chk_reclamation_reason CHECK (motif IN ('produit_endommage','produit_non_conforme','article_manquant','autre')),
    CONSTRAINT chk_reclamation_status CHECK (statut IN ('recue','en_traitement','cloturee')),
    CONSTRAINT chk_reclamation_resolution CHECK ((statut='cloturee' AND reponse_client IS NOT NULL AND date_cloture IS NOT NULL) OR (statut<>'cloturee' AND reponse_client IS NULL AND date_cloture IS NULL)),
    CONSTRAINT fk_reclamation_order FOREIGN KEY (id_commande) REFERENCES commande (id_commande) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_reclamation_user FOREIGN KEY (id_utilisateur) REFERENCES utilisateur (id_utilisateur) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_reclamation_admin FOREIGN KEY (id_administrateur_maj) REFERENCES utilisateur (id_utilisateur) ON DELETE RESTRICT ON UPDATE RESTRICT,
    INDEX idx_reclamation_status_date (statut,date_creation,id_reclamation),
    INDEX idx_reclamation_order (id_commande,date_creation)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE notification_outbox
    ADD INDEX IF NOT EXISTS idx_notification_order (id_commande);

ALTER TABLE notification_outbox
    ADD COLUMN IF NOT EXISTS cle_deduplication VARCHAR(80) NOT NULL DEFAULT 'commande',
    DROP CONSTRAINT IF EXISTS uq_notification_order_event_recipient,
    ADD CONSTRAINT uq_notification_order_event_recipient UNIQUE
        (id_commande, evenement, destinataire_role, destinataire_email, cle_deduplication),
    DROP CONSTRAINT IF EXISTS chk_notification_event,
    ADD CONSTRAINT chk_notification_event CHECK (
        evenement IN ('order_confirmed','delivery_started','delivery_completed','order_cancelled','claim_received','claim_closed')
    );
