-- Pourcentage exact retenu au moment de la commande.
-- Les anciennes lignes restent NULL : aucun taux n'est reconstruit a posteriori.
ALTER TABLE ligne_commande
    ADD COLUMN IF NOT EXISTS pourcentage_promotion_snapshot DECIMAL(5, 2) NULL;

ALTER TABLE ligne_commande
    DROP CONSTRAINT IF EXISTS chk_ligne_commande_promotion_snapshot,
    ADD CONSTRAINT chk_ligne_commande_promotion_snapshot CHECK (
        pourcentage_promotion_snapshot IS NULL
        OR (pourcentage_promotion_snapshot > 0 AND pourcentage_promotion_snapshot < 100)
    );
