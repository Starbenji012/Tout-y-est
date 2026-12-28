-- Outbox: conserve l'historique des notifications devenues obsolètes après annulation.
-- Idempotent sur MariaDB 10.4 ; à appliquer après V1_order_cancellation.sql.
ALTER TABLE notification_outbox
    DROP CONSTRAINT IF EXISTS chk_notification_status,
    ADD CONSTRAINT chk_notification_status CHECK (
        statut IN ('pending','processing','sent','failed','cancelled')
    );
