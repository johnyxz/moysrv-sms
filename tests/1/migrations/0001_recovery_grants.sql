CREATE TABLE recovery_grants (
    id CHAR(26) PRIMARY KEY,
    identity_provider VARCHAR(64) NOT NULL,
    subject_id VARCHAR(255) NOT NULL,

    token_hash BYTEA NOT NULL UNIQUE
        CHECK (octet_length(token_hash) = 32),

    requester_ip INET,
    user_agent TEXT,
    human_name TEXT,

    created_at TIMESTAMPTZ NOT NULL,
    expires_at TIMESTAMPTZ NOT NULL,
    consumed_at TIMESTAMPTZ,

    CONSTRAINT recovery_grants_expiry_check
        CHECK (expires_at > created_at)
);

CREATE INDEX recovery_grants_subject_idx
    ON recovery_grants (identity_provider, subject_id);

CREATE INDEX recovery_grants_expiry_idx
    ON recovery_grants (expires_at);
