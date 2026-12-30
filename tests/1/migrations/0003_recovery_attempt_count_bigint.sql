-- RecoveryOperation.attempt_count is a u32 in the domain model.
-- PostgreSQL INTEGER is signed int32, so use BIGINT to preserve the full range.
ALTER TABLE public.recovery_operations
    ALTER COLUMN attempt_count TYPE BIGINT
    USING attempt_count::BIGINT;
