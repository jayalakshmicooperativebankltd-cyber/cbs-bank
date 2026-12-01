# R4 merged working copy

Active application: filechanges/changes5. Historical overlays and backups are retained.
The current Branch Admin layout and existing SMS bodies were retained while adding the missing R3 servicing code and consolidating R4 processing fees.
Back up the database and run php bin/migrate_loan_servicing.php from changes5 on staging. It also runs the finance migration.
Review R3 loan-recovery configuration before setting LOAN_RECOVERY_ENABLED=1. Add matching DLT template IDs for LOAN_PENALTY and LOAN_WAIVER. Validate approval, loan servicing, statements and SMS on staging.
The original archive contains environment files and a database dump. Keep the archive private.
