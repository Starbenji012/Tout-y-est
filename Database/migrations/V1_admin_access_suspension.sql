-- Additive migration: suspend only administrative authorization, without disabling storefront access.
-- Apply once after V1_super_admin_activity.sql; do not apply to a real database without approval.
ALTER TABLE utilisateur
    ADD COLUMN admin_access_suspended_at DATETIME NULL AFTER auth_session_version,
    ADD COLUMN admin_access_version BIGINT UNSIGNED NOT NULL DEFAULT 1 AFTER admin_access_suspended_at;
