use chrono::{DateTime, Duration, Utc};
use recovery_core::{RecoveryGrant, RecoveryGrantStore, RecoveryOperationStatus};
use recovery_storage::PgRecoveryGrantStore;
use sha2::{Digest, Sha256};
use sqlx::postgres::PgPoolOptions;
use ulid::Ulid;

fn make_grant(token: &str, created_at: DateTime<Utc>, expires_at: DateTime<Utc>) -> RecoveryGrant {
    RecoveryGrant {
        id: Ulid::new(),
        identity_provider: "moysrv".into(),
        subject_id: "@recovery-test:moysrv.ru".into(),
        token_hash: Sha256::digest(token.as_bytes()).into(),
        requester_ip: None,
        user_agent: Some("recovery-postgres-test".into()),
        human_name: None,
        created_at,
        expires_at,
        consumed_at: None,
    }
}

#[tokio::test]
#[ignore = "requires dedicated PostgreSQL database moysrv_recovery_test"]
async fn postgres_grant_lifecycle_and_concurrent_consume() {
    let url = std::env::var("RECOVERY_TEST_DATABASE_URL")
        .expect("Set RECOVERY_TEST_DATABASE_URL to the dedicated test database");

    let pool = PgPoolOptions::new()
        .max_connections(10)
        .connect(&url)
        .await
        .expect("connect to test PostgreSQL");

    let database: String = sqlx::query_scalar("SELECT current_database()")
        .fetch_one(&pool)
        .await
        .expect("read database name");

    assert_eq!(
        database, "moysrv_recovery_test",
        "Refusing to run outside the dedicated test database"
    );

    let operations_exists: bool =
        sqlx::query_scalar("SELECT to_regclass('public.recovery_operations') IS NOT NULL")
            .fetch_one(&pool)
            .await
            .expect("check operation table");

    assert!(operations_exists, "Migration 0002 must be applied first");

    let store = PgRecoveryGrantStore::from_pool(pool.clone());
    let now = Utc::now();

    // 1. Existing grant lifecycle: consume once, reject replay.
    let valid = make_grant(
        &format!("valid-{}", Ulid::new()),
        now - Duration::minutes(1),
        now + Duration::minutes(5),
    );

    store.insert(&valid).await.expect("insert valid grant");

    let first = store
        .consume(valid.token_hash)
        .await
        .expect("first consume");
    assert!(first.is_some());

    let second = store
        .consume(valid.token_hash)
        .await
        .expect("replay attempt");
    assert!(second.is_none());

    // 2. Expired grant must not be consumed.
    let expired = make_grant(
        &format!("expired-{}", Ulid::new()),
        now - Duration::minutes(2),
        now - Duration::minutes(1),
    );

    store.insert(&expired).await.expect("insert expired grant");

    let result = store
        .consume(expired.token_hash)
        .await
        .expect("expired consume attempt");
    assert!(result.is_none());

    // 3. Existing concurrent consume: exactly one consumer wins.
    let concurrent = make_grant(
        &format!("concurrent-{}", Ulid::new()),
        now - Duration::minutes(1),
        now + Duration::minutes(5),
    );

    store
        .insert(&concurrent)
        .await
        .expect("insert concurrent grant");

    let store_a = PgRecoveryGrantStore::from_pool(pool.clone());
    let store_b = PgRecoveryGrantStore::from_pool(pool.clone());

    let (a, b) = tokio::join!(
        store_a.consume(concurrent.token_hash),
        store_b.consume(concurrent.token_hash),
    );

    let a = a.expect("first concurrent result");
    let b = b.expect("second concurrent result");

    assert_eq!(
        usize::from(a.is_some()) + usize::from(b.is_some()),
        1,
        "exactly one concurrent consume must succeed"
    );

    // 4. Atomic grant claim + operation creation.
    let claim = make_grant(
        &format!("claim-{}", Ulid::new()),
        now - Duration::minutes(1),
        now + Duration::minutes(5),
    );

    store.insert(&claim).await.expect("insert claim grant");

    let operation = store
        .claim_and_create_operation(claim.token_hash, Duration::minutes(4))
        .await
        .expect("claim and create operation")
        .expect("valid grant must produce operation");

    assert_eq!(operation.grant_id, claim.id);
    assert_eq!(operation.status, RecoveryOperationStatus::Claimed);
    assert_eq!(operation.attempt_count, 0);
    assert!(operation.lease_until.is_none());
    assert!(operation.expires_at > operation.created_at);

    let persisted: (String, String, i32, DateTime<Utc>) = sqlx::query_as(
        r#"
        SELECT id, status, attempt_count, expires_at
        FROM recovery_operations
        WHERE grant_id = $1
        "#,
    )
    .bind(claim.id.to_string())
    .fetch_one(&pool)
    .await
    .expect("read persisted operation");

    assert_eq!(persisted.0.trim(), operation.id.to_string());
    assert_eq!(persisted.1, "claimed");
    assert_eq!(persisted.2, 0);
    assert_eq!(persisted.3, operation.expires_at);

    let consumed_at: Option<DateTime<Utc>> =
        sqlx::query_scalar("SELECT consumed_at FROM recovery_grants WHERE id = $1")
            .bind(claim.id.to_string())
            .fetch_one(&pool)
            .await
            .expect("read claimed grant");

    assert!(consumed_at.is_some(), "grant must be consumed");

    // 5. Replaying the same grant cannot create another operation.
    let replay = store
        .claim_and_create_operation(claim.token_hash, Duration::minutes(4))
        .await
        .expect("replay attempt");

    assert!(replay.is_none(), "replayed grant must be rejected");

    let operation_count: i64 =
        sqlx::query_scalar("SELECT COUNT(*) FROM recovery_operations WHERE grant_id = $1")
            .bind(claim.id.to_string())
            .fetch_one(&pool)
            .await
            .expect("count operations");

    assert_eq!(operation_count, 1);

    // 6. Rollback test:
    // An existing operation with the same grant_id forces INSERT to fail.
    // The preceding UPDATE of consumed_at must be rolled back.
    let rollback = make_grant(
        &format!("rollback-{}", Ulid::new()),
        now - Duration::minutes(1),
        now + Duration::minutes(5),
    );

    store
        .insert(&rollback)
        .await
        .expect("insert rollback grant");

    let existing_operation_id = Ulid::new();
    let existing_expiry = now + Duration::minutes(4);

    sqlx::query(
        r#"
        INSERT INTO recovery_operations (
            id, grant_id, status, attempt_count,
            created_at, updated_at, expires_at,
            lease_until, last_error_code
        )
        VALUES ($1, $2, 'claimed', 0, $3, $3, $4, NULL, NULL)
        "#,
    )
    .bind(existing_operation_id.to_string())
    .bind(rollback.id.to_string())
    .bind(now)
    .bind(existing_expiry)
    .execute(&pool)
    .await
    .expect("insert conflicting operation");

    let failed_claim = store
        .claim_and_create_operation(rollback.token_hash, Duration::minutes(4))
        .await;

    assert!(
        failed_claim.is_err(),
        "duplicate operation must make transaction fail"
    );

    let rollback_consumed: Option<DateTime<Utc>> =
        sqlx::query_scalar("SELECT consumed_at FROM recovery_grants WHERE id = $1")
            .bind(rollback.id.to_string())
            .fetch_one(&pool)
            .await
            .expect("check rollback grant");

    assert!(
        rollback_consumed.is_none(),
        "failed operation insert must roll back grant consumption"
    );

    // 7. Two simultaneous claims for the same grant.
    let concurrent_claim = make_grant(
        &format!("concurrent-claim-{}", Ulid::new()),
        now - Duration::minutes(1),
        now + Duration::minutes(5),
    );

    store
        .insert(&concurrent_claim)
        .await
        .expect("insert concurrent claim grant");

    let store_c = PgRecoveryGrantStore::from_pool(pool.clone());
    let store_d = PgRecoveryGrantStore::from_pool(pool.clone());

    let (left, right) = tokio::join!(
        store_c.claim_and_create_operation(concurrent_claim.token_hash, Duration::minutes(4)),
        store_d.claim_and_create_operation(concurrent_claim.token_hash, Duration::minutes(4)),
    );

    let left = left.expect("first concurrent claim");
    let right = right.expect("second concurrent claim");

    assert_eq!(
        usize::from(left.is_some()) + usize::from(right.is_some()),
        1,
        "exactly one concurrent claim must create an operation"
    );

    let concurrent_count: i64 =
        sqlx::query_scalar("SELECT COUNT(*) FROM recovery_operations WHERE grant_id = $1")
            .bind(concurrent_claim.id.to_string())
            .fetch_one(&pool)
            .await
            .expect("count concurrent operations");

    assert_eq!(concurrent_count, 1);

    // Clean up only records created by this test.
    let grant_ids = [
        valid.id,
        expired.id,
        concurrent.id,
        claim.id,
        rollback.id,
        concurrent_claim.id,
    ];

    for grant_id in grant_ids {
        sqlx::query("DELETE FROM recovery_operations WHERE grant_id = $1")
            .bind(grant_id.to_string())
            .execute(&pool)
            .await
            .expect("cleanup test operation");

        sqlx::query("DELETE FROM recovery_grants WHERE id = $1")
            .bind(grant_id.to_string())
            .execute(&pool)
            .await
            .expect("cleanup test grant");
    }

    pool.close().await;
}
