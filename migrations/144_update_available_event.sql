-- "Update available" notification event (#599). Off for email, services and
-- phones that already exist; the notifications page shows it either way.
INSERT INTO settings (`key`, `value`) VALUES ('email_on_update_available', '0') ON DUPLICATE KEY UPDATE `value` = `value`;

UPDATE notification_services SET events = JSON_MERGE_PATCH(events, '{"update_available": false}');
UPDATE push_tokens SET events = JSON_MERGE_PATCH(events, '{"update_available": false}');
