-- Outbox transactionnelle des notifications e-mail de commande.
-- À appliquer une fois sur les environnements autorisés, jamais implicitement au démarrage.
CREATE TABLE IF NOT EXISTS notification_outbox (
    id_notification BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    id_commande BIGINT UNSIGNED NOT NULL,
    evenement VARCHAR(32) NOT NULL,
    destinataire_role VARCHAR(16) NOT NULL,
    destinataire_email VARCHAR(254) NOT NULL,
    destinataire_nom VARCHAR(160) NOT NULL,
    sujet VARCHAR(255) NOT NULL,
    corps TEXT NOT NULL,
    statut VARCHAR(16) NOT NULL DEFAULT 'pending',
    tentatives TINYINT UNSIGNED NOT NULL DEFAULT 0,
    disponible_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    verrou_token CHAR(32) NULL,
    verrou_expire_at DATETIME NULL,
    envoye_at DATETIME NULL,
    derniere_erreur VARCHAR(64) NULL,
    date_creation DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id_notification),
    CONSTRAINT uq_notification_order_event_recipient UNIQUE (id_commande, evenement, destinataire_role, destinataire_email),
    CONSTRAINT chk_notification_recipient_role CHECK (destinataire_role IN ('client','gerant')),
    CONSTRAINT chk_notification_event CHECK (evenement IN ('order_confirmed','delivery_started','delivery_completed')),
    CONSTRAINT chk_notification_status CHECK (statut IN ('pending','processing','sent','failed')),
    CONSTRAINT chk_notification_attempts CHECK (tentatives <= 5),
    CONSTRAINT fk_notification_order FOREIGN KEY (id_commande)
        REFERENCES commande (id_commande) ON DELETE RESTRICT ON UPDATE RESTRICT,
    INDEX idx_notification_ready (statut, disponible_at, id_notification),
    INDEX idx_notification_lease (statut, verrou_expire_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
