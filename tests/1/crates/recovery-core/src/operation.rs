use chrono::{DateTime, Duration, Utc};
use ulid::Ulid;

/// Durable lifecycle state of one accepted recovery request.
#[derive(Clone, Debug, PartialEq, Eq)]
pub enum RecoveryOperationStatus {
    Claimed,
    Provisioning,
    Retryable,
    Completed,
    Failed,
    Expired,
}

#[derive(Clone, Debug, PartialEq, Eq)]
pub enum OperationTransitionError {
    InvalidTransition,
    Expired,
    NotExpired,
    InvalidExpiry,
    InvalidLeaseDuration,
    LeaseActive,
    LeaseExpired,
    StaleAttempt,
    AttemptLimitReached,
}

/// A durable operation created after a recovery grant is claimed.
///
/// Each provisioning attempt receives a monotonically increasing fencing
/// number. A worker may commit its result only while its lease is valid
/// and its attempt number is still current.
#[derive(Clone, Debug)]
pub struct RecoveryOperation {
    pub id: Ulid,
    pub grant_id: Ulid,
    pub status: RecoveryOperationStatus,
    pub attempt_count: u32,
    pub created_at: DateTime<Utc>,
    pub updated_at: DateTime<Utc>,
    pub expires_at: DateTime<Utc>,
    pub lease_until: Option<DateTime<Utc>>,
    pub last_error_code: Option<String>,
}

impl RecoveryOperation {
    pub fn new(
        grant_id: Ulid,
        now: DateTime<Utc>,
        expires_at: DateTime<Utc>,
    ) -> Result<Self, OperationTransitionError> {
        if expires_at <= now {
            return Err(OperationTransitionError::InvalidExpiry);
        }

        Ok(Self {
            id: Ulid::new(),
            grant_id,
            status: RecoveryOperationStatus::Claimed,
            attempt_count: 0,
            created_at: now,
            updated_at: now,
            expires_at,
            lease_until: None,
            last_error_code: None,
        })
    }

    /// Start provisioning or take over an operation with an expired lease.
    ///
    /// Returns the fencing number assigned to this attempt.
    pub fn begin_provisioning(
        &mut self,
        now: DateTime<Utc>,
        lease_duration: Duration,
    ) -> Result<u32, OperationTransitionError> {
        self.expire_if_due(now)?;

        if lease_duration <= Duration::zero() {
            return Err(OperationTransitionError::InvalidLeaseDuration);
        }

        match self.status {
            RecoveryOperationStatus::Claimed | RecoveryOperationStatus::Retryable => {}
            RecoveryOperationStatus::Provisioning => match self.lease_until {
                Some(until) if now >= until => {}
                Some(_) => return Err(OperationTransitionError::LeaseActive),
                None => return Err(OperationTransitionError::InvalidTransition),
            },
            _ => return Err(OperationTransitionError::InvalidTransition),
        }

        let next_attempt = self
            .attempt_count
            .checked_add(1)
            .ok_or(OperationTransitionError::AttemptLimitReached)?;

        let lease_until = now + lease_duration;

        if lease_until > self.expires_at {
            return Err(OperationTransitionError::InvalidLeaseDuration);
        }

        self.attempt_count = next_attempt;
        self.status = RecoveryOperationStatus::Provisioning;
        self.updated_at = now;
        self.lease_until = Some(lease_until);
        self.last_error_code = None;

        Ok(next_attempt)
    }

    /// Record a temporary error for the current, lease-owning attempt.
    pub fn mark_retryable(
        &mut self,
        now: DateTime<Utc>,
        attempt: u32,
        error_code: impl Into<String>,
    ) -> Result<(), OperationTransitionError> {
        self.validate_active_attempt(now, attempt)?;

        self.status = RecoveryOperationStatus::Retryable;
        self.updated_at = now;
        self.lease_until = None;
        self.last_error_code = Some(error_code.into());

        Ok(())
    }

    /// Record a permanent failure for the current, lease-owning attempt.
    pub fn mark_failed(
        &mut self,
        now: DateTime<Utc>,
        attempt: u32,
        error_code: impl Into<String>,
    ) -> Result<(), OperationTransitionError> {
        self.validate_active_attempt(now, attempt)?;

        self.status = RecoveryOperationStatus::Failed;
        self.updated_at = now;
        self.lease_until = None;
        self.last_error_code = Some(error_code.into());

        Ok(())
    }

    /// Complete provisioning for the current, lease-owning attempt.
    pub fn mark_completed(
        &mut self,
        now: DateTime<Utc>,
        attempt: u32,
    ) -> Result<(), OperationTransitionError> {
        self.validate_active_attempt(now, attempt)?;

        self.status = RecoveryOperationStatus::Completed;
        self.updated_at = now;
        self.lease_until = None;
        self.last_error_code = None;

        Ok(())
    }

    /// Explicit expiry transition.
    pub fn expire(&mut self, now: DateTime<Utc>) -> Result<(), OperationTransitionError> {
        if self.is_terminal() {
            return Err(OperationTransitionError::InvalidTransition);
        }

        if now < self.expires_at {
            return Err(OperationTransitionError::NotExpired);
        }

        self.status = RecoveryOperationStatus::Expired;
        self.updated_at = now;
        self.lease_until = None;

        Ok(())
    }

    pub fn is_terminal(&self) -> bool {
        matches!(
            self.status,
            RecoveryOperationStatus::Completed
                | RecoveryOperationStatus::Failed
                | RecoveryOperationStatus::Expired
        )
    }

    fn validate_active_attempt(
        &mut self,
        now: DateTime<Utc>,
        attempt: u32,
    ) -> Result<(), OperationTransitionError> {
        self.expire_if_due(now)?;

        if self.status != RecoveryOperationStatus::Provisioning {
            return Err(OperationTransitionError::InvalidTransition);
        }

        if attempt != self.attempt_count {
            return Err(OperationTransitionError::StaleAttempt);
        }

        match self.lease_until {
            Some(until) if now < until => Ok(()),
            Some(_) => Err(OperationTransitionError::LeaseExpired),
            None => Err(OperationTransitionError::InvalidTransition),
        }
    }

    fn expire_if_due(&mut self, now: DateTime<Utc>) -> Result<(), OperationTransitionError> {
        if now >= self.expires_at {
            self.status = RecoveryOperationStatus::Expired;
            self.updated_at = now;
            self.lease_until = None;
            return Err(OperationTransitionError::Expired);
        }

        Ok(())
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use chrono::Duration;

    const LEASE: Duration = Duration::seconds(30);

    fn operation() -> RecoveryOperation {
        let now = Utc::now();
        RecoveryOperation::new(Ulid::new(), now, now + Duration::minutes(10))
            .expect("valid operation")
    }

    #[test]
    fn new_operation_starts_claimed() {
        let op = operation();
        assert_eq!(op.status, RecoveryOperationStatus::Claimed);
        assert_eq!(op.attempt_count, 0);
        assert_eq!(op.lease_until, None);
        assert!(!op.is_terminal());
    }

    #[test]
    fn provisioning_can_complete() {
        let mut op = operation();
        let now = Utc::now();

        let attempt = op.begin_provisioning(now, LEASE).unwrap();
        assert_eq!(attempt, 1);
        assert_eq!(op.status, RecoveryOperationStatus::Provisioning);
        assert_eq!(op.attempt_count, 1);
        assert_eq!(op.lease_until, Some(now + LEASE));

        op.mark_completed(now, attempt).unwrap();
        assert_eq!(op.status, RecoveryOperationStatus::Completed);
        assert_eq!(op.lease_until, None);
        assert!(op.is_terminal());
    }

    #[test]
    fn temporary_failure_can_be_retried() {
        let mut op = operation();
        let now = Utc::now();

        let first = op.begin_provisioning(now, LEASE).unwrap();
        op.mark_retryable(now, first, "mas_unavailable").unwrap();

        assert_eq!(op.status, RecoveryOperationStatus::Retryable);
        assert_eq!(op.last_error_code.as_deref(), Some("mas_unavailable"));
        assert_eq!(op.lease_until, None);

        let second = op.begin_provisioning(now, LEASE).unwrap();

        assert_eq!(second, 2);
        assert_eq!(op.status, RecoveryOperationStatus::Provisioning);
        assert_eq!(op.attempt_count, 2);
        assert_eq!(op.last_error_code, None);
    }

    #[test]
    fn permanent_failure_cannot_be_retried() {
        let mut op = operation();
        let now = Utc::now();

        let attempt = op.begin_provisioning(now, LEASE).unwrap();
        op.mark_failed(now, attempt, "identity_rejected").unwrap();

        assert_eq!(op.status, RecoveryOperationStatus::Failed);
        assert!(op.is_terminal());

        assert_eq!(
            op.begin_provisioning(now, LEASE),
            Err(OperationTransitionError::InvalidTransition)
        );
    }

    #[test]
    fn completed_operation_cannot_be_replayed() {
        let mut op = operation();
        let now = Utc::now();

        let attempt = op.begin_provisioning(now, LEASE).unwrap();
        op.mark_completed(now, attempt).unwrap();

        assert_eq!(
            op.begin_provisioning(now, LEASE),
            Err(OperationTransitionError::InvalidTransition)
        );
    }

    #[test]
    fn expired_operation_cannot_start_provisioning() {
        let mut op = operation();
        let expired_at = op.expires_at;

        assert_eq!(
            op.begin_provisioning(expired_at, LEASE),
            Err(OperationTransitionError::Expired)
        );

        assert_eq!(op.status, RecoveryOperationStatus::Expired);
        assert!(op.is_terminal());
        assert_eq!(op.lease_until, None);
    }

    #[test]
    fn operation_cannot_be_created_with_invalid_expiry() {
        let now = Utc::now();

        let result = RecoveryOperation::new(Ulid::new(), now, now);
        assert_eq!(result.unwrap_err(), OperationTransitionError::InvalidExpiry);
    }

    #[test]
    fn operation_id_remains_stable_across_retry() {
        let mut op = operation();
        let id = op.id;
        let now = Utc::now();

        let first = op.begin_provisioning(now, LEASE).unwrap();
        op.mark_retryable(now, first, "temporary_error").unwrap();
        op.begin_provisioning(now, LEASE).unwrap();

        assert_eq!(op.id, id);
    }

    #[test]
    fn active_lease_prevents_another_worker_from_taking_over() {
        let mut op = operation();
        let now = Utc::now();

        op.begin_provisioning(now, LEASE).unwrap();

        assert_eq!(
            op.begin_provisioning(now + Duration::seconds(10), LEASE),
            Err(OperationTransitionError::LeaseActive)
        );

        assert_eq!(op.attempt_count, 1);
    }

    #[test]
    fn expired_lease_can_be_reclaimed_with_new_fencing_number() {
        let mut op = operation();
        let now = Utc::now();

        let first = op.begin_provisioning(now, LEASE).unwrap();
        let second = op
            .begin_provisioning(now + Duration::seconds(31), LEASE)
            .unwrap();

        assert_eq!(first, 1);
        assert_eq!(second, 2);
        assert_eq!(op.attempt_count, 2);
        assert_eq!(op.status, RecoveryOperationStatus::Provisioning);
    }

    #[test]
    fn stale_worker_cannot_complete_after_takeover() {
        let mut op = operation();
        let now = Utc::now();

        let first = op.begin_provisioning(now, LEASE).unwrap();
        let takeover_time = now + Duration::seconds(31);
        let second = op.begin_provisioning(takeover_time, LEASE).unwrap();

        assert_eq!(
            op.mark_completed(takeover_time, first),
            Err(OperationTransitionError::StaleAttempt)
        );

        assert_eq!(op.status, RecoveryOperationStatus::Provisioning);
        assert_eq!(op.attempt_count, second);

        op.mark_completed(takeover_time, second).unwrap();
        assert_eq!(op.status, RecoveryOperationStatus::Completed);
    }

    #[test]
    fn worker_cannot_commit_after_its_lease_expires() {
        let mut op = operation();
        let now = Utc::now();

        let attempt = op.begin_provisioning(now, LEASE).unwrap();

        assert_eq!(
            op.mark_completed(now + Duration::seconds(31), attempt),
            Err(OperationTransitionError::LeaseExpired)
        );

        assert_eq!(op.status, RecoveryOperationStatus::Provisioning);
    }

    #[test]
    fn invalid_lease_duration_is_rejected() {
        let mut op = operation();
        let now = Utc::now();

        assert_eq!(
            op.begin_provisioning(now, Duration::zero()),
            Err(OperationTransitionError::InvalidLeaseDuration)
        );

        assert_eq!(op.status, RecoveryOperationStatus::Claimed);
        assert_eq!(op.attempt_count, 0);
    }
}
