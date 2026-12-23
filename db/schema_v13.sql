-- v13: security log for the admin's Security page (OWASP A09:2025).
-- Holds the event, a short detail, the account and the address. Never a password.
-- Entries older than 90 days are removed by the app.
CREATE TABLE IF NOT EXISTS security_events (
    id         BIGINT      GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    event      VARCHAR(40) NOT NULL,
    detail     VARCHAR(200),
    user_id    UUID        REFERENCES users (id) ON DELETE SET NULL,
    ip         VARCHAR(45),
    created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS idx_security_events_time ON security_events (created_at DESC);
