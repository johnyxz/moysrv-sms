CREATE TABLE recovery_operations (
    id CHAR(26) PRIMARY KEY,

    grant_id CHAR(26) NOT NULL UNIQUE
        REFERENCES recovery_grants(id) ON DELETE RESTRICT,

    status VARCHAR(16) NOT NULL
        CHECK (status IN (
            'claimed',
            'provisioning',
            'retryable',
            'completed',
            'failed',
            'expired'
        )),

    attempt_count INTEGER NOT NULL DEFAULT 0
        CHECK (attempt_count >= 0),

    created_at TIMESTAMPTZ NOT NULL,
    updated_at TIMESTAMPTZ NOT NULL,
    expires_at TIMESTAMPTZ NOT NULL,
    lease_until TIMESTAMPTZ,
    last_error_code VARCHAR(128),

    CONSTRAINT recovery_operations_expiry_check
        CHECK (expires_at > created_at),

    CONSTRAINT recovery_operations_lease_check
        CHECK (
            (status = 'provisioning' AND lease_until IS NOT NULL)
            OR
            (status <> 'provisioning' AND lease_until IS NULL)
        )
);

CREATE INDEX recovery_operations_pending_idx
    ON recovery_operations (created_at)
    WHERE status IN ('claimed', 'retryable');

CREATE INDEX recovery_operations_lease_idx
    ON recovery_operations (lease_until)
    WHERE status = 'provisioning';

CREATE INDEX recovery_operations_expiry_idx
    ON recovery_operations (expires_at)
    WHERE status NOT IN ('completed', 'failed', 'expired');
