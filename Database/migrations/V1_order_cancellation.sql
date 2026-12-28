-- Annulation V1 : autorise uniquement les événements Outbox métier connus.
-- Rejouable sur MariaDB 10.4 ; ne modifie aucune commande ni notification existante.
ALTER TABLE notification_outbox
    DROP CONSTRAINT IF EXISTS chk_notification_event,
    ADD CONSTRAINT chk_notification_event CHECK (
        evenement IN ('order_confirmed','delivery_started','delivery_completed','order_cancelled')
    );
