-- What the plan's last backup stored, copied onto a backup job when it is
-- sent. The progress bar measures bytes against it, so a backup of one
-- large file (a SQL Server .bak) moves instead of sitting at 0 of 1 files
-- until the file is done (#596).
ALTER TABLE backup_jobs ADD COLUMN bytes_expected BIGINT DEFAULT NULL AFTER bytes_processed;
