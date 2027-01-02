# V1_admin_activity_refused

Apply after `V1_super_admin_activity.sql` on installations that use incremental migrations.

The migration expands the allowed `journal_activite_admin.resultat` values with `refused`,
so a deliberate authorization or business-rule denial is not conflated with an unexpected
failure. It only replaces the check constraint; it does not update or delete historical rows.

MariaDB 10.4 syntax is used. Test this migration against a disposable database before
applying it to any shared or production database.
