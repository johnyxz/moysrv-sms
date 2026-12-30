use chrono::{Duration, Utc};
use recovery_core::RecoveryGrant;
use recovery_storage::{PgRecoveryGrantStore, PgRecoveryOperationStore};
use sha2::{Digest, Sha256};
use sqlx::{postgres::PgPoolOptions, Row};
use ulid::Ulid;

fn database_url() -> String {
    std::env::var("RECOVERY_TEST_DATABASE_URL")
        .expect("RECOVERY_TEST_DATABASE_URL must point to moysrv_recovery_test")
}

async fn stores() -> (PgRecoveryGrantStore, PgRecoveryOperationStore) {
    let url = database_url();

    let pool = PgPoolOptions::new()
        .max_connections(10)
        .connect(&url)
        .await
        .expect("connect test database");

    let database: String = sqlx::query("SELECT current_database()")
        .fetch_one(&pool)
        .await
        .expect("read database name")
        .get(0);

    assert_eq!(
        database, "moysrv_recovery_test",
        "integration tests must never run against another database"
    );

    let grants = PgRecoveryGrantStore::from_pool(pool.clone());
    let operations = PgRecoveryOperationStore::from_pool(pool);

    (grants, operations)
}

async fn create_operation(grants: &PgRecoveryGrantStore) -> (Ulid, Ulid) {
    let grant_id = Ulid::new();
    let token = Ulid::new().to_string();
    let token_hash: [u8; 32] = Sha256::digest(token.as_bytes()).into();

    let now = Utc::now();
    let grant = RecoveryGrant {
        id: grant_id,
        identity_provider: "test".to_owned(),
        subject_id: format!("operation-test-{grant_id}"),
        token_hash,
        requester_ip: None,
        user_agent: Some("postgres_operations_test".to_owned()),
        human_name: None,
        created_at: now,
        expires_at: now + Duration::minutes(5),
        consumed_at: None,
    };

    grants.insert(&grant).await.expect("insert test grant");

    let operation = grants
        .claim_and_create_operation(token_hash, Duration::minutes(2))
        .await
        .expect("claim grant and create operation")
        .expect("operation must be created");

    (operation.id, grant_id)
}

#[tokio::test]
#[ignore = "requires dedicated PostgreSQL database moysrv_recovery_test with migrations 0001 and 0002"]
async fn postgres_operation_lease_and_fencing() {
    let (grants, operations) = stores().await;
    let (id, grant_id) = create_operation(&grants).await;

    let first = operations
        .begin_provisioning(id, Duration::milliseconds(300))
        .await
        .expect("first lease")
        .expect("first worker acquires lease");

    assert_eq!(first.attempt_count, 1);
    assert_eq!(
        first.status,
        recovery_core::RecoveryOperationStatus::Provisioning
    );

    // A second worker cannot take an active lease.
    let blocked = operations
        .begin_provisioning(id, Duration::seconds(1))
        .await
        .expect("active lease check");

    assert!(blocked.is_none());

    // Wait until the first lease expires, then take over.
    tokio::time::sleep(std::time::Duration::from_millis(400)).await;

    let second = operations
        .begin_provisioning(id, Duration::seconds(1))
        .await
        .expect("takeover")
        .expect("expired lease can be taken over");

    assert_eq!(second.attempt_count, 2);

    // The old worker's fencing number must not allow it to commit.
    assert!(!operations
        .mark_completed(id, first.attempt_count)
        .await
        .expect("stale completion check"));

    assert!(!operations
        .mark_retryable(id, first.attempt_count, "old_worker")
        .await
        .expect("stale retry check"));

    // Only the current worker can complete.
    assert!(operations
        .mark_completed(id, second.attempt_count)
        .await
        .expect("current worker completion"));

    let stored = operations
        .get(id)
        .await
        .expect("read completed operation")
        .expect("operation exists");

    assert_eq!(
        stored.status,
        recovery_core::RecoveryOperationStatus::Completed
    );
    assert_eq!(stored.attempt_count, 2);
    assert_eq!(stored.lease_until, None);

    let pool = sqlx::PgPool::connect(&database_url())
        .await
        .expect("connect for cleanup");

    sqlx::query("DELETE FROM recovery_operations WHERE id = $1")
        .bind(id.to_string())
        .execute(&pool)
        .await
        .expect("delete test operation");

    sqlx::query("DELETE FROM recovery_grants WHERE id = $1")
        .bind(grant_id.to_string())
        .execute(&pool)
        .await
        .expect("delete test grant");
}

#[tokio::test]
#[ignore = "requires dedicated PostgreSQL database moysrv_recovery_test with migrations 0001 and 0002"]
async fn postgres_operation_concurrent_lease_has_one_winner() {
    let (grants, operations) = stores().await;
    let (id, grant_id) = create_operation(&grants).await;

    let left = operations.clone();
    let right = operations.clone();

    let (a, b) = tokio::join!(
        left.begin_provisioning(id, Duration::seconds(20)),
        right.begin_provisioning(id, Duration::seconds(20))
    );

    let a = a.expect("first worker query");
    let b = b.expect("second worker query");

    assert_eq!(usize::from(a.is_some()) + usize::from(b.is_some()), 1);

    let stored = operations
        .get(id)
        .await
        .expect("read operation")
        .expect("operation exists");

    assert_eq!(stored.attempt_count, 1);
    assert_eq!(
        stored.status,
        recovery_core::RecoveryOperationStatus::Provisioning
    );

    let pool = sqlx::PgPool::connect(&database_url())
        .await
        .expect("connect for cleanup");

    sqlx::query("DELETE FROM recovery_operations WHERE id = $1")
        .bind(id.to_string())
        .execute(&pool)
        .await
        .expect("delete test operation");

    sqlx::query("DELETE FROM recovery_grants WHERE id = $1")
        .bind(grant_id.to_string())
        .execute(&pool)
        .await
        .expect("delete test grant");
}

#[tokio::test]
#[ignore = "requires dedicated PostgreSQL database moysrv_recovery_test with migrations 0001 and 0002"]
async fn postgres_operation_expires_and_cannot_be_claimed() {
    let (grants, operations) = stores().await;
    let (id, grant_id) = create_operation(&grants).await;

    let pool = sqlx::PgPool::connect(&database_url())
        .await
        .expect("connect for expiry setup");

    sqlx::query(
        "UPDATE recovery_operations
         SET created_at = NOW() - INTERVAL '2 seconds',
             updated_at = NOW(),
             expires_at = NOW() - INTERVAL '1 second'
         WHERE id = $1",
    )
    .bind(id.to_string())
    .execute(&pool)
    .await
    .expect("expire test operation");

    assert!(operations
        .begin_provisioning(id, Duration::seconds(10))
        .await
        .expect("expired operation claim")
        .is_none());

    assert!(operations.expire(id).await.expect("expire transition"));

    let stored = operations
        .get(id)
        .await
        .expect("read expired operation")
        .expect("operation exists");

    assert_eq!(
        stored.status,
        recovery_core::RecoveryOperationStatus::Expired
    );
    assert_eq!(stored.lease_until, None);

    sqlx::query("DELETE FROM recovery_operations WHERE id = $1")
        .bind(id.to_string())
        .execute(&pool)
        .await
        .expect("delete test operation");

    sqlx::query("DELETE FROM recovery_grants WHERE id = $1")
        .bind(grant_id.to_string())
        .execute(&pool)
        .await
        .expect("delete test grant");
}

#[tokio::test]
#[ignore = "requires dedicated PostgreSQL database moysrv_recovery_test with migrations 0001 and 0002"]
async fn postgres_operation_retryable_transition_increments_fencing_number() {
    let (grants, operations) = stores().await;
    let (id, grant_id) = create_operation(&grants).await;

    let first = operations
        .begin_provisioning(id, Duration::seconds(20))
        .await
        .expect("first provisioning")
        .expect("first lease");

    assert_eq!(first.attempt_count, 1);

    assert!(operations
        .mark_retryable(id, first.attempt_count, "temporary_mas_error")
        .await
        .expect("mark retryable"));

    let retryable = operations.get(id).await.unwrap().unwrap();
    assert_eq!(
        retryable.status,
        recovery_core::RecoveryOperationStatus::Retryable
    );
    assert_eq!(retryable.lease_until, None);
    assert_eq!(
        retryable.last_error_code.as_deref(),
        Some("temporary_mas_error")
    );

    let second = operations
        .begin_provisioning(id, Duration::seconds(20))
        .await
        .expect("retry provisioning")
        .expect("retry lease");

    assert_eq!(second.attempt_count, 2);
    assert_eq!(second.last_error_code, None);

    assert!(operations
        .mark_completed(id, second.attempt_count)
        .await
        .expect("complete retry"));

    let pool = sqlx::PgPool::connect(&database_url()).await.unwrap();
    sqlx::query("DELETE FROM recovery_operations WHERE id = $1")
        .bind(id.to_string())
        .execute(&pool)
        .await
        .unwrap();
    sqlx::query("DELETE FROM recovery_grants WHERE id = $1")
        .bind(grant_id.to_string())
        .execute(&pool)
        .await
        .unwrap();
}

#[tokio::test]
#[ignore = "requires dedicated PostgreSQL database moysrv_recovery_test with migrations 0001 and 0002"]
async fn postgres_operation_failed_is_terminal() {
    let (grants, operations) = stores().await;
    let (id, grant_id) = create_operation(&grants).await;

    let attempt = operations
        .begin_provisioning(id, Duration::seconds(20))
        .await
        .unwrap()
        .unwrap();

    assert!(operations
        .mark_failed(id, attempt.attempt_count, "identity_rejected")
        .await
        .expect("mark failed"));

    let failed = operations.get(id).await.unwrap().unwrap();
    assert_eq!(
        failed.status,
        recovery_core::RecoveryOperationStatus::Failed
    );
    assert_eq!(failed.lease_until, None);
    assert_eq!(failed.last_error_code.as_deref(), Some("identity_rejected"));

    assert!(operations
        .begin_provisioning(id, Duration::seconds(20))
        .await
        .unwrap()
        .is_none());

    assert!(!operations
        .mark_completed(id, attempt.attempt_count)
        .await
        .unwrap());

    let pool = sqlx::PgPool::connect(&database_url()).await.unwrap();
    sqlx::query("DELETE FROM recovery_operations WHERE id = $1")
        .bind(id.to_string())
        .execute(&pool)
        .await
        .unwrap();
    sqlx::query("DELETE FROM recovery_grants WHERE id = $1")
        .bind(grant_id.to_string())
        .execute(&pool)
        .await
        .unwrap();
}

#[tokio::test]
#[ignore = "requires dedicated PostgreSQL database moysrv_recovery_test with migrations 0001 and 0002"]
async fn postgres_expired_lease_cannot_commit_before_takeover() {
    let (grants, operations) = stores().await;
    let (id, grant_id) = create_operation(&grants).await;

    let first = operations
        .begin_provisioning(id, Duration::milliseconds(250))
        .await
        .unwrap()
        .unwrap();

    tokio::time::sleep(std::time::Duration::from_millis(350)).await;

    // Lease has expired, but no new worker has taken over yet.
    assert!(!operations
        .mark_completed(id, first.attempt_count)
        .await
        .expect("expired lease must not commit"));

    let still_provisioning = operations.get(id).await.unwrap().unwrap();
    assert_eq!(
        still_provisioning.status,
        recovery_core::RecoveryOperationStatus::Provisioning
    );
    assert_eq!(still_provisioning.attempt_count, 1);

    // Takeover advances the fencing number.
    let second = operations
        .begin_provisioning(id, Duration::seconds(10))
        .await
        .unwrap()
        .unwrap();

    assert_eq!(second.attempt_count, 2);

    assert!(!operations
        .mark_completed(id, first.attempt_count)
        .await
        .unwrap());

    assert!(operations
        .mark_completed(id, second.attempt_count)
        .await
        .unwrap());

    let pool = sqlx::PgPool::connect(&database_url()).await.unwrap();
    sqlx::query("DELETE FROM recovery_operations WHERE id = $1")
        .bind(id.to_string())
        .execute(&pool)
        .await
        .unwrap();
    sqlx::query("DELETE FROM recovery_grants WHERE id = $1")
        .bind(grant_id.to_string())
        .execute(&pool)
        .await
        .unwrap();
}

#[tokio::test]
#[ignore = "requires dedicated PostgreSQL database moysrv_recovery_test with migrations 0001 and 0002"]
async fn postgres_invalid_lease_duration_is_rejected() {
    let (grants, operations) = stores().await;
    let (id, grant_id) = create_operation(&grants).await;

    assert!(operations
        .begin_provisioning(id, Duration::zero())
        .await
        .is_err());

    assert!(operations
        .begin_provisioning(id, Duration::seconds(-1))
        .await
        .is_err());

    let stored = operations.get(id).await.unwrap().unwrap();
    assert_eq!(
        stored.status,
        recovery_core::RecoveryOperationStatus::Claimed
    );
    assert_eq!(stored.attempt_count, 0);

    let pool = sqlx::PgPool::connect(&database_url()).await.unwrap();
    sqlx::query("DELETE FROM recovery_operations WHERE id = $1")
        .bind(id.to_string())
        .execute(&pool)
        .await
        .unwrap();
    sqlx::query("DELETE FROM recovery_grants WHERE id = $1")
        .bind(grant_id.to_string())
        .execute(&pool)
        .await
        .unwrap();
}

#[tokio::test]
#[ignore = "requires dedicated PostgreSQL database moysrv_recovery_test with migrations 0001 and 0002"]
async fn postgres_attempt_counter_cannot_overflow() {
    let (grants, operations) = stores().await;
    let (id, grant_id) = create_operation(&grants).await;

    let pool = sqlx::PgPool::connect(&database_url()).await.unwrap();

    sqlx::query("UPDATE recovery_operations SET attempt_count = 2147483647 WHERE id = $1")
        .bind(id.to_string())
        .execute(&pool)
        .await
        .expect("set maximum PostgreSQL integer");

    assert!(operations
        .begin_provisioning(id, Duration::seconds(10))
        .await
        .expect("overflow must be rejected")
        .is_none());

    let stored = operations.get(id).await.unwrap().unwrap();
    assert_eq!(stored.attempt_count, i32::MAX as u32);
    assert_eq!(
        stored.status,
        recovery_core::RecoveryOperationStatus::Claimed
    );

    sqlx::query("DELETE FROM recovery_operations WHERE id = $1")
        .bind(id.to_string())
        .execute(&pool)
        .await
        .unwrap();
    sqlx::query("DELETE FROM recovery_grants WHERE id = $1")
        .bind(grant_id.to_string())
        .execute(&pool)
        .await
        .unwrap();
}
