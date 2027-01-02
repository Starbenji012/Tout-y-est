-- Distinguish a controlled authorization/business refusal from an unexpected operation failure.
-- Apply after V1_super_admin_activity.sql. Existing rows and their outcomes are unchanged.
ALTER TABLE journal_activite_admin
    DROP CONSTRAINT chk_journal_activite_admin_resultat;

ALTER TABLE journal_activite_admin
    ADD CONSTRAINT chk_journal_activite_admin_resultat
        CHECK (resultat IN ('success','failure','refused'));
