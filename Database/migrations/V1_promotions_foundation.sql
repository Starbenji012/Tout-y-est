-- Promotions V1 : UTC explicite, ciblage categorie et pourcentages decimaux < 100.
-- A appliquer explicitement apres verification du fuseau historique des dates.
-- Les promotions deja presentes recoivent dates_utc_confirmees=0 et ne sont
-- jamais converties automatiquement : leur fuseau historique est inconnu.
--
-- Le premier ALTER est volontairement en tete. Si une ancienne campagne vaut
-- 100 %, l'ajout du CHECK echoue avant toute autre modification de structure.
ALTER TABLE promotion
    DROP CONSTRAINT IF EXISTS chk_promotion_pourcentage,
    ADD CONSTRAINT chk_promotion_pourcentage CHECK (pourcentage > 0 AND pourcentage < 100);

ALTER TABLE promotion
    ADD COLUMN IF NOT EXISTS date_creation_utc DATETIME NULL,
    ADD COLUMN IF NOT EXISTS date_mise_a_jour_utc DATETIME NULL,
    ADD COLUMN IF NOT EXISTS dates_utc_confirmees TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    ADD INDEX IF NOT EXISTS idx_promotion_statut_dates (statut, dates_utc_confirmees, date_debut, date_fin),
    ADD INDEX IF NOT EXISTS idx_promotion_fin (date_fin, id_promotion);

ALTER TABLE promotion
    DROP CONSTRAINT IF EXISTS chk_promotion_dates_utc_confirmees,
    ADD CONSTRAINT chk_promotion_dates_utc_confirmees CHECK (dates_utc_confirmees IN (0, 1)),
    DROP CONSTRAINT IF EXISTS chk_promotion_utc_metadata,
    ADD CONSTRAINT chk_promotion_utc_metadata CHECK (
        dates_utc_confirmees = 0 OR (date_creation_utc IS NOT NULL AND date_mise_a_jour_utc IS NOT NULL)
    );

CREATE TABLE IF NOT EXISTS promotion_categorie (
    id_promotion BIGINT UNSIGNED NOT NULL,
    id_categorie BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (id_promotion, id_categorie),
    INDEX idx_promotion_categorie_categorie (id_categorie, id_promotion),
    CONSTRAINT fk_promotion_categorie_promotion FOREIGN KEY (id_promotion)
        REFERENCES promotion (id_promotion) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_promotion_categorie_categorie FOREIGN KEY (id_categorie)
        REFERENCES categorie (id_categorie) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
