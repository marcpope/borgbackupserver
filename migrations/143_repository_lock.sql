-- A locked repository is left alone by everything: its schedules pause, its
-- jobs are cancelled and clients cannot reach it. An admin can lock one by
-- hand, and BBS locks one itself when a client deletes backup data or
-- replaces the repository key (GHSA-j3qv-q6xh-wf9w).
ALTER TABLE repositories
    ADD COLUMN locked_at DATETIME DEFAULT NULL AFTER copy_detached_at,
    ADD COLUMN locked_by INT DEFAULT NULL AFTER locked_at,
    ADD COLUMN lock_reason TEXT DEFAULT NULL AFTER locked_by,
    ADD COLUMN checked_segment BIGINT DEFAULT NULL AFTER lock_reason,
    ADD COLUMN checked_at DATETIME DEFAULT NULL AFTER checked_segment,
    ADD COLUMN undo_segment BIGINT DEFAULT NULL AFTER checked_at,
    ADD COLUMN undone_at DATETIME DEFAULT NULL AFTER undo_segment,
    ADD COLUMN key_hash CHAR(64) DEFAULT NULL AFTER undone_at,
    ADD COLUMN key_backup TEXT DEFAULT NULL AFTER key_hash,
    ADD COLUMN server_write_at DATETIME DEFAULT NULL AFTER key_backup;

INSERT INTO settings (`key`, `value`) VALUES ('email_on_repo_locked', '1') ON DUPLICATE KEY UPDATE `value` = `value`;
INSERT INTO settings (`key`, `value`) VALUES ('apprise_on_repo_locked', '1') ON DUPLICATE KEY UPDATE `value` = `value`;

-- Services and phones that already exist get the new event switched on.
UPDATE notification_services SET events = JSON_MERGE_PATCH(events, '{"repo_locked": true}');
UPDATE push_tokens SET events = JSON_MERGE_PATCH(events, '{"repo_locked": true}');
