//! PostgreSQL persistence for independent MOYSRV Recovery.

use std::net::IpAddr;

use async_trait::async_trait;
use chrono::{DateTime, Duration, Utc};
use recovery_core::{
    RecoveryError, RecoveryGrant, RecoveryGrantStore, RecoveryOperation, RecoveryOperationStatus,
};
use sqlx::{postgres::PgPoolOptions, FromRow, PgPool};
use ulid::Ulid;

#[derive(Clone)]
pub struct PgRecoveryGrantStore {
    pool: PgPool,
}

#[derive(FromRow)]
struct GrantRow {
    id: String,
    identity_provider: String,
    subject_id: String,
    token_hash: Vec<u8>,
    requester_ip: Option<String>,
    user_agent: Option<String>,
    human_name: Option<String>,
    created_at: DateTime<Utc>,
    expires_at: DateTime<Utc>,
    consumed_at: Option<DateTime<Utc>>,
}

impl TryFrom<GrantRow> for RecoveryGrant {
    type Error = RecoveryError;

    fn try_from(row: GrantRow) -> Result<Self, Self::Error> {
        let id = Ulid::from_string(&row.id)
            .map_err(|e| RecoveryError::new("storage_decode_error", e.to_string()))?;

        let token_hash: [u8; 32] = row.token_hash.try_into().map_err(|_| {
            RecoveryError::new("storage_decode_error", "Invalid recovery token hash length")
        })?;

        let requester_ip = row
            .requester_ip
            .map(|value| value.parse::<IpAddr>())
            .transpose()
            .map_err(|e| RecoveryError::new("storage_decode_error", e.to_string()))?;

        Ok(Self {
            id,
            identity_provider: row.identity_provider,
            subject_id: row.subject_id,
            token_hash,
            requester_ip,
            user_agent: row.user_agent,
            human_name: row.human_name,
            created_at: row.created_at,
            expires_at: row.expires_at,
            consumed_at: row.consumed_at,
        })
    }
}

impl PgRecoveryGrantStore {
    pub async fn connect(database_url: &str) -> Result<Self, RecoveryError> {
        let pool = PgPoolOptions::new()
            .max_connections(10)
            .connect(database_url)
            .await
            .map_err(|e| RecoveryError::new("storage_connection_error", e.to_string()))?;

        Ok(Self { pool })
    }

    pub fn from_pool(pool: PgPool) -> Self {
        Self { pool }
    }

    /// Atomically consumes a grant and creates its durable recovery operation.
    ///
    /// If operation creation fails, the grant consumption is rolled back.
    pub async fn claim_and_create_operation(
        &self,
        token_hash: [u8; 32],
        operation_ttl: Duration,
    ) -> Result<Option<RecoveryOperation>, RecoveryError> {
        if operation_ttl <= Duration::zero() {
            return Err(RecoveryError::new(
                "invalid_operation_ttl",
                "Operation TTL must be positive",
            ));
        }

        let operation_id = Ulid::new();
        let mut tx = self
            .pool
            .begin()
            .await
            .map_err(|e| RecoveryError::new("storage_transaction_error", e.to_string()))?;

        let grant_id: Option<String> = match sqlx::query_scalar(
            r#"
            UPDATE recovery_grants
            SET consumed_at = NOW()
            WHERE token_hash = $1
              AND consumed_at IS NULL
              AND expires_at > NOW()
            RETURNING id
            "#,
        )
        .bind(token_hash.to_vec())
        .fetch_optional(&mut *tx)
        .await
        {
            Ok(value) => value,
            Err(e) => {
                let _ = tx.rollback().await;
                return Err(RecoveryError::new("storage_claim_error", e.to_string()));
            }
        };

        let Some(grant_id) = grant_id else {
            tx.rollback()
                .await
                .map_err(|e| RecoveryError::new("storage_rollback_error", e.to_string()))?;
            return Ok(None);
        };

        let inserted: Result<(DateTime<Utc>, DateTime<Utc>, DateTime<Utc>), sqlx::Error> =
            sqlx::query_as(
                r#"
                INSERT INTO recovery_operations (
                    id,
                    grant_id,
                    status,
                    attempt_count,
                    created_at,
                    updated_at,
                    expires_at,
                    lease_until,
                    last_error_code
                )
                VALUES (
                    $1,
                    $2,
                    'claimed',
                    0,
                    NOW(),
                    NOW(),
                    NOW() + $3,
                    NULL,
                    NULL
                )
                RETURNING created_at, updated_at, expires_at
                "#,
            )
            .bind(operation_id.to_string())
            .bind(&grant_id)
            .bind(operation_ttl)
            .fetch_one(&mut *tx)
            .await;

        let (created_at, updated_at, expires_at) = match inserted {
            Ok(row) => row,
            Err(e) => {
                let _ = tx.rollback().await;
                return Err(RecoveryError::new(
                    "storage_operation_insert_error",
                    e.to_string(),
                ));
            }
        };

        tx.commit()
            .await
            .map_err(|e| RecoveryError::new("storage_commit_error", e.to_string()))?;

        Ok(Some(RecoveryOperation {
            id: operation_id,
            grant_id: Ulid::from_string(&grant_id)
                .map_err(|e| RecoveryError::new("storage_decode_error", e.to_string()))?,
            status: RecoveryOperationStatus::Claimed,
            attempt_count: 0,
            created_at,
            updated_at,
            expires_at,
            lease_until: None,
            last_error_code: None,
        }))
    }

    pub async fn insert(&self, grant: &RecoveryGrant) -> Result<(), RecoveryError> {
        sqlx::query(
            r#"
            INSERT INTO recovery_grants (
                id, identity_provider, subject_id, token_hash,
                requester_ip, user_agent, human_name,
                created_at, expires_at, consumed_at
            )
            VALUES ($1, $2, $3, $4, $5::inet, $6, $7, $8, $9, $10)
            "#,
        )
        .bind(grant.id.to_string())
        .bind(&grant.identity_provider)
        .bind(&grant.subject_id)
        .bind(grant.token_hash.to_vec())
        .bind(grant.requester_ip.map(|ip| ip.to_string()))
        .bind(&grant.user_agent)
        .bind(&grant.human_name)
        .bind(grant.created_at)
        .bind(grant.expires_at)
        .bind(grant.consumed_at)
        .execute(&self.pool)
        .await
        .map_err(|e| RecoveryError::new("storage_insert_error", e.to_string()))?;

        Ok(())
    }
}

#[async_trait]
impl RecoveryGrantStore for PgRecoveryGrantStore {
    async fn consume(&self, token_hash: [u8; 32]) -> Result<Option<RecoveryGrant>, RecoveryError> {
        // A single UPDATE is the atomic one-time consumption operation.
        let row = sqlx::query_as::<_, GrantRow>(
            r#"
            UPDATE recovery_grants
            SET consumed_at = NOW()
            WHERE token_hash = $1
              AND consumed_at IS NULL
              AND expires_at > NOW()
            RETURNING
                id,
                identity_provider,
                subject_id,
                token_hash,
                host(requester_ip) AS requester_ip,
                user_agent,
                human_name,
                created_at,
                expires_at,
                consumed_at
            "#,
        )
        .bind(token_hash.to_vec())
        .fetch_optional(&self.pool)
        .await
        .map_err(|e| RecoveryError::new("storage_consume_error", e.to_string()))?;

        row.map(RecoveryGrant::try_from).transpose()
    }
}

// -----------------------------------------------------------------------------
// Durable PostgreSQL Recovery Operation Store
// -----------------------------------------------------------------------------

#[derive(Clone)]
pub struct PgRecoveryOperationStore {
    pool: PgPool,
}

#[derive(FromRow)]
struct OperationRow {
    id: String,
    grant_id: String,
    status: String,
    attempt_count: i32,
    created_at: DateTime<Utc>,
    updated_at: DateTime<Utc>,
    expires_at: DateTime<Utc>,
    lease_until: Option<DateTime<Utc>>,
    last_error_code: Option<String>,
}

impl TryFrom<OperationRow> for RecoveryOperation {
    type Error = RecoveryError;

    fn try_from(row: OperationRow) -> Result<Self, Self::Error> {
        let id = Ulid::from_string(&row.id)
            .map_err(|e| RecoveryError::new("storage_decode_error", e.to_string()))?;

        let grant_id = Ulid::from_string(&row.grant_id)
            .map_err(|e| RecoveryError::new("storage_decode_error", e.to_string()))?;

        let attempt_count = u32::try_from(row.attempt_count)
            .map_err(|e| RecoveryError::new("storage_decode_error", e.to_string()))?;

        let status = match row.status.as_str() {
            "claimed" => RecoveryOperationStatus::Claimed,
            "provisioning" => RecoveryOperationStatus::Provisioning,
            "retryable" => RecoveryOperationStatus::Retryable,
            "completed" => RecoveryOperationStatus::Completed,
            "failed" => RecoveryOperationStatus::Failed,
            "expired" => RecoveryOperationStatus::Expired,
            value => {
                return Err(RecoveryError::new(
                    "storage_decode_error",
                    format!("Unknown recovery operation status: {value}"),
                ));
            }
        };

        Ok(Self {
            id,
            grant_id,
            status,
            attempt_count,
            created_at: row.created_at,
            updated_at: row.updated_at,
            expires_at: row.expires_at,
            lease_until: row.lease_until,
            last_error_code: row.last_error_code,
        })
    }
}

impl PgRecoveryOperationStore {
    pub async fn connect(database_url: &str) -> Result<Self, RecoveryError> {
        let pool = PgPoolOptions::new()
            .max_connections(10)
            .connect(database_url)
            .await
            .map_err(|e| RecoveryError::new("storage_connection_error", e.to_string()))?;

        Ok(Self { pool })
    }

    pub fn from_pool(pool: PgPool) -> Self {
        Self { pool }
    }

    /// Returns the current durable operation state.
    pub async fn get(&self, id: Ulid) -> Result<Option<RecoveryOperation>, RecoveryError> {
        let row = sqlx::query_as::<_, OperationRow>(
            r#"
            SELECT id, grant_id, status, attempt_count,
                   created_at, updated_at, expires_at,
                   lease_until, last_error_code
            FROM recovery_operations
            WHERE id = $1
            "#,
        )
        .bind(id.to_string())
        .fetch_optional(&self.pool)
        .await
        .map_err(|e| RecoveryError::new("storage_operation_read_error", e.to_string()))?;

        row.map(RecoveryOperation::try_from).transpose()
    }

    /// Atomically acquires or takes over an operation lease.
    ///
    /// The attempt number is incremented by PostgreSQL itself. A concurrent
    /// worker can acquire the same operation only after the previous lease
    /// has expired. The returned attempt number is the fencing token.
    pub async fn begin_provisioning(
        &self,
        id: Ulid,
        lease_duration: Duration,
    ) -> Result<Option<RecoveryOperation>, RecoveryError> {
        if lease_duration <= Duration::zero() {
            return Err(RecoveryError::new(
                "invalid_lease_duration",
                "Lease duration must be positive",
            ));
        }

        let row = sqlx::query_as::<_, OperationRow>(
            r#"
            UPDATE recovery_operations
            SET status = 'provisioning',
                attempt_count = attempt_count + 1,
                updated_at = NOW(),
                lease_until = NOW() + $2,
                last_error_code = NULL
            WHERE id = $1
              AND expires_at > NOW()
              AND attempt_count < 2147483647
              AND NOW() + $2 <= expires_at
              AND (
                    status IN ('claimed', 'retryable')
                    OR (
                        status = 'provisioning'
                        AND lease_until <= NOW()
                    )
              )
            RETURNING id, grant_id, status, attempt_count,
                      created_at, updated_at, expires_at,
                      lease_until, last_error_code
            "#,
        )
        .bind(id.to_string())
        .bind(lease_duration)
        .fetch_optional(&self.pool)
        .await
        .map_err(|e| RecoveryError::new("storage_operation_claim_error", e.to_string()))?;

        row.map(RecoveryOperation::try_from).transpose()
    }

    /// Commits a temporary failure only for the current lease-owning attempt.
    pub async fn mark_retryable(
        &self,
        id: Ulid,
        attempt: u32,
        error_code: &str,
    ) -> Result<bool, RecoveryError> {
        self.finish_attempt(id, attempt, "retryable", Some(error_code))
            .await
    }

    /// Commits a permanent failure only for the current lease-owning attempt.
    pub async fn mark_failed(
        &self,
        id: Ulid,
        attempt: u32,
        error_code: &str,
    ) -> Result<bool, RecoveryError> {
        self.finish_attempt(id, attempt, "failed", Some(error_code))
            .await
    }

    /// Completes the operation only for the current lease-owning attempt.
    pub async fn mark_completed(&self, id: Ulid, attempt: u32) -> Result<bool, RecoveryError> {
        self.finish_attempt(id, attempt, "completed", None).await
    }

    async fn finish_attempt(
        &self,
        id: Ulid,
        attempt: u32,
        new_status: &str,
        error_code: Option<&str>,
    ) -> Result<bool, RecoveryError> {
        let attempt = i32::try_from(attempt)
            .map_err(|e| RecoveryError::new("invalid_attempt_number", e.to_string()))?;

        if let Some(code) = error_code {
            if code.is_empty() || code.len() > 128 {
                return Err(RecoveryError::new(
                    "invalid_error_code",
                    "Error code must contain between 1 and 128 bytes",
                ));
            }
        }

        let result = sqlx::query(
            r#"
            UPDATE recovery_operations
            SET status = $3,
                updated_at = NOW(),
                lease_until = NULL,
                last_error_code = $4
            WHERE id = $1
              AND attempt_count = $2
              AND status = 'provisioning'
              AND lease_until > NOW()
              AND expires_at > NOW()
            "#,
        )
        .bind(id.to_string())
        .bind(attempt)
        .bind(new_status)
        .bind(error_code)
        .execute(&self.pool)
        .await
        .map_err(|e| RecoveryError::new("storage_operation_finish_error", e.to_string()))?;

        Ok(result.rows_affected() == 1)
    }

    /// Moves every due non-terminal operation to the expired state.
    pub async fn expire(&self, id: Ulid) -> Result<bool, RecoveryError> {
        let result = sqlx::query(
            r#"
            UPDATE recovery_operations
            SET status = 'expired',
                updated_at = NOW(),
                lease_until = NULL
            WHERE id = $1
              AND expires_at <= NOW()
              AND status NOT IN ('completed', 'failed', 'expired')
            "#,
        )
        .bind(id.to_string())
        .execute(&self.pool)
        .await
        .map_err(|e| RecoveryError::new("storage_operation_expire_error", e.to_string()))?;

        Ok(result.rows_affected() == 1)
    }
}
