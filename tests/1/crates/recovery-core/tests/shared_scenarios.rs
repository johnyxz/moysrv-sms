use chrono::{DateTime, Duration, Utc};
use recovery_core::{AbuseAction, AbuseLimit, AbuseLock, AbuseSubject, AbuseSubjectKind,
    RecoveryOperation, RecoveryOperationStatus, OperationTransitionError};
use recovery_core::abuse::SubjectFingerprint;
use ulid::Ulid;
use serde_json::Value;

fn base_time() -> DateTime<Utc> {
    DateTime::parse_from_rfc3339("2026-12-30T09:00:00Z").unwrap().with_timezone(&Utc)
}
fn ulid() -> Ulid { Ulid::from_string("01ARZ3NDEKTSV4RRFFQ69G5FAV").unwrap() }
fn status_name(status: &RecoveryOperationStatus) -> &'static str {
    match status {
        RecoveryOperationStatus::Claimed => "Claimed",
        RecoveryOperationStatus::Provisioning => "Provisioning",
        RecoveryOperationStatus::Retryable => "Retryable",
        RecoveryOperationStatus::Completed => "Completed",
        RecoveryOperationStatus::Failed => "Failed",
        RecoveryOperationStatus::Expired => "Expired",
    }
}
fn error_name(error: OperationTransitionError) -> &'static str {
    match error {
        OperationTransitionError::InvalidTransition => "InvalidTransition",
        OperationTransitionError::Expired => "Expired",
        OperationTransitionError::NotExpired => "NotExpired",
        OperationTransitionError::InvalidExpiry => "InvalidExpiry",
        OperationTransitionError::InvalidLeaseDuration => "InvalidLeaseDuration",
        OperationTransitionError::LeaseActive => "LeaseActive",
        OperationTransitionError::LeaseExpired => "LeaseExpired",
        OperationTransitionError::StaleAttempt => "StaleAttempt",
        OperationTransitionError::AttemptLimitReached => "AttemptLimitReached",
    }
}
#[test]
fn shared_core_scenarios_match_rust_reference() {
    let fixture: Value = serde_json::from_str(include_str!("../../../fixtures/core-scenarios-v1.json")).unwrap();
    let base = base_time();
    for scenario in fixture["operation_scenarios"].as_array().unwrap() {
        let expiry = base + Duration::seconds(scenario["expires_after_seconds"].as_i64().unwrap());
        let mut op = RecoveryOperation::new(ulid(), base, expiry).unwrap();
        for event in scenario["events"].as_array().unwrap() {
            let now = base + Duration::seconds(event["at_seconds"].as_i64().unwrap());
            let attempt = event["attempt"].as_u64().unwrap_or(0) as u32;
            let result: Result<Option<u32>, OperationTransitionError> = match event["action"].as_str().unwrap() {
                "begin" => op.begin_provisioning(now, Duration::seconds(event["lease_seconds"].as_i64().unwrap())).map(Some),
                "retryable" => op.mark_retryable(now, attempt, event["error_code"].as_str().unwrap()).map(|_| None),
                "complete" => op.mark_completed(now, attempt).map(|_| None),
                other => panic!("unknown fixture action: {other}"),
            };
            if let Some(expected) = event.get("expected_error") {
                assert_eq!(error_name(result.unwrap_err()), expected.as_str().unwrap(), "{} / {}", scenario["name"], event["action"]);
            } else if let Some(expected_attempt) = event.get("expected_attempt") {
                assert_eq!(result.unwrap(), Some(expected_attempt.as_u64().unwrap() as u32));
            } else {
                assert!(result.unwrap().is_none());
            }
            assert_eq!(status_name(&op.status), event["expected_status"].as_str().unwrap(),
                       "{} / {}", scenario["name"], event["action"]);
        }
    }
}
#[test]
fn shared_abuse_lock_lifetime_matches_rust_reference() {
    let fixture: Value = serde_json::from_str(include_str!("../../../fixtures/core-scenarios-v1.json")).unwrap();
    let base = base_time();
    let subject = AbuseSubject::new(
        AbuseSubjectKind::Phone,
        SubjectFingerprint::new(1, [0x5a; 32]).unwrap(),
    );
    for scenario in fixture["abuse_scenarios"].as_array().unwrap() {
        let created = base + Duration::seconds(scenario["created_after_seconds"].as_i64().unwrap());
        let expires = base + Duration::seconds(scenario["expires_after_seconds"].as_i64().unwrap());
        let lock = AbuseLock::new(ulid(), subject.clone(), "sms_abuse".into(), created, Some(expires)).unwrap();
        for probe in scenario["probes"].as_array().unwrap() {
            let now = base + Duration::seconds(probe["at_seconds"].as_i64().unwrap());
            assert_eq!(lock.is_active_at(now), probe["expected_active"].as_bool().unwrap(),
                       "{} at {}", scenario["name"], probe["at_seconds"]);
        }
    }
}
