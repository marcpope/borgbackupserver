-- The 30-second time step of the last 2FA code each user signed in with.
-- RFC 6238 section 5.2: an OTP must not be accepted a second time, so a code
-- from this step or an earlier one is refused.
ALTER TABLE users ADD COLUMN totp_last_step BIGINT DEFAULT NULL AFTER totp_enabled_at;
