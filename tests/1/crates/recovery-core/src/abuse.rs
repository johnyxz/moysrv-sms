use async_trait::async_trait;
use chrono::{DateTime, Duration, Utc};
use std::collections::HashSet;
use std::fmt;
use ulid::Ulid;

/// Тип субъекта, к которому применяется защита от злоупотреблений.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash)]
pub enum AbuseSubjectKind {
    Ip,
    Phone,
    Account,
}

/// HMAC-отпечаток идентификатора.
/// Открытый IP/телефон/аккаунт в этой модели не хранится.
/// key_version позволяет в будущем безопасно ротировать HMAC-ключи.
#[derive(Clone, Debug, PartialEq, Eq, Hash)]
pub struct SubjectFingerprint {
    pub key_version: u16,
    pub digest: [u8; 32],
}

impl SubjectFingerprint {
    pub fn new(key_version: u16, digest: [u8; 32]) -> Result<Self, AbuseModelError> {
        if key_version == 0 {
            return Err(AbuseModelError::InvalidFingerprintVersion);
        }

        Ok(Self {
            key_version,
            digest,
        })
    }
}

#[derive(Clone, Debug, PartialEq, Eq, Hash)]
pub struct AbuseSubject {
    pub kind: AbuseSubjectKind,
    pub fingerprint: SubjectFingerprint,
}

impl AbuseSubject {
    pub fn new(kind: AbuseSubjectKind, fingerprint: SubjectFingerprint) -> Self {
        Self { kind, fingerprint }
    }
}

/// Операция, для которой учитывается частота запросов.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash)]
pub enum AbuseAction {
    RecoveryRequest,
    SmsDispatch,
    GrantClaim,
}

/// Настраиваемое ограничение частоты операций.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct AbuseLimit {
    pub action: AbuseAction,
    pub subject_kind: AbuseSubjectKind,
    pub max_attempts: u32,
    pub window: Duration,
}

impl AbuseLimit {
    pub fn new(
        action: AbuseAction,
        subject_kind: AbuseSubjectKind,
        max_attempts: u32,
        window: Duration,
    ) -> Result<Self, AbuseModelError> {
        if max_attempts == 0 {
            return Err(AbuseModelError::InvalidAttemptLimit);
        }

        if window <= Duration::zero() {
            return Err(AbuseModelError::InvalidWindow);
        }

        Ok(Self {
            action,
            subject_kind,
            max_attempts,
            window,
        })
    }
}

/// Постоянная или временная блокировка субъекта.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct AbuseLock {
    pub id: Ulid,
    pub subject: AbuseSubject,
    pub reason_code: String,
    pub created_at: DateTime<Utc>,
    pub expires_at: Option<DateTime<Utc>>,
    pub released_at: Option<DateTime<Utc>>,
}

impl AbuseLock {
    pub fn new(
        id: Ulid,
        subject: AbuseSubject,
        reason_code: String,
        created_at: DateTime<Utc>,
        expires_at: Option<DateTime<Utc>>,
    ) -> Result<Self, AbuseModelError> {
        if reason_code.trim().is_empty() || reason_code.len() > 128 {
            return Err(AbuseModelError::InvalidReasonCode);
        }

        if expires_at.is_some_and(|expires| expires <= created_at) {
            return Err(AbuseModelError::InvalidLockExpiry);
        }

        Ok(Self {
            id,
            subject,
            reason_code,
            created_at,
            expires_at,
            released_at: None,
        })
    }

    pub fn is_active_at(&self, now: DateTime<Utc>) -> bool {
        self.created_at <= now
            && self.released_at.is_none()
            && self.expires_at.is_none_or(|expires| now < expires)
    }

    /// Досрочное снятие блокировки.
    /// Истечение срока само по себе не считается административным снятием.
    pub fn release(&mut self, now: DateTime<Utc>) -> Result<(), AbuseModelError> {
        if self.released_at.is_some() {
            return Err(AbuseModelError::LockAlreadyReleased);
        }

        if now < self.created_at {
            return Err(AbuseModelError::InvalidReleaseTime);
        }

        if !self.is_active_at(now) {
            return Err(AbuseModelError::LockNotActive);
        }

        self.released_at = Some(now);
        Ok(())
    }
}

/// Наблюдение об одной операции, которую необходимо проверить.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct AbuseObservation {
    pub action: AbuseAction,
    pub subjects: Vec<AbuseSubject>,
    pub observed_at: DateTime<Utc>,
}

impl AbuseObservation {
    pub fn new(
        action: AbuseAction,
        subjects: Vec<AbuseSubject>,
        observed_at: DateTime<Utc>,
    ) -> Result<Self, AbuseModelError> {
        if subjects.is_empty() {
            return Err(AbuseModelError::NoSubjects);
        }

        let unique: HashSet<_> = subjects.iter().collect();

        if unique.len() != subjects.len() {
            return Err(AbuseModelError::DuplicateSubjects);
        }

        Ok(Self {
            action,
            subjects,
            observed_at,
        })
    }
}

/// Результат проверки политики.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum AbuseDecision {
    Allow,
    Deny,
    RequireAdditionalVerification,
}

/// Ограничение, которое было превышено.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct ExceededAbuseLimit {
    pub action: AbuseAction,
    pub subject_kind: AbuseSubjectKind,
    pub max_attempts: u32,
    pub window: Duration,
}

/// Результат проверки с причинами принятого решения.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct AbuseEvaluation {
    pub decision: AbuseDecision,
    pub matched_lock_ids: Vec<Ulid>,
    pub exceeded_limits: Vec<ExceededAbuseLimit>,
    pub reason_codes: Vec<String>,
}

impl AbuseEvaluation {
    pub fn allow() -> Self {
        Self {
            decision: AbuseDecision::Allow,
            matched_lock_ids: Vec::new(),
            exceeded_limits: Vec::new(),
            reason_codes: Vec::new(),
        }
    }

    pub fn deny(reason_code: impl Into<String>) -> Self {
        Self {
            decision: AbuseDecision::Deny,
            matched_lock_ids: Vec::new(),
            exceeded_limits: Vec::new(),
            reason_codes: vec![reason_code.into()],
        }
    }

    pub fn require_additional_verification(reason_code: impl Into<String>) -> Self {
        Self {
            decision: AbuseDecision::RequireAdditionalVerification,
            matched_lock_ids: Vec::new(),
            exceeded_limits: Vec::new(),
            reason_codes: vec![reason_code.into()],
        }
    }
}

/// Ошибки проверки входных данных модели.
#[derive(Clone, Debug, PartialEq, Eq)]
pub enum AbuseModelError {
    InvalidFingerprintVersion,
    InvalidAttemptLimit,
    InvalidWindow,
    InvalidReasonCode,
    InvalidLockExpiry,
    LockAlreadyReleased,
    InvalidReleaseTime,
    LockNotActive,
    NoSubjects,
    DuplicateSubjects,
}

impl fmt::Display for AbuseModelError {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "{self:?}")
    }
}

impl std::error::Error for AbuseModelError {}

/// Независимый порт политики Abuse Protection.
/// Реализация будет находиться в сервисном/storage-слое,
/// а Core не будет зависеть от PostgreSQL или внешних систем.
#[async_trait]
pub trait AbusePolicy: Send + Sync {
    async fn evaluate(
        &self,
        observation: AbuseObservation,
    ) -> Result<AbuseEvaluation, AbusePolicyError>;
}

#[derive(Clone, Debug, PartialEq, Eq)]
pub struct AbusePolicyError {
    pub code: String,
    pub message: String,
}

impl AbusePolicyError {
    pub fn new(code: impl Into<String>, message: impl Into<String>) -> Self {
        Self {
            code: code.into(),
            message: message.into(),
        }
    }
}

impl fmt::Display for AbusePolicyError {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "{}: {}", self.code, self.message)
    }
}

impl std::error::Error for AbusePolicyError {}

#[cfg(test)]
mod tests {
    use super::*;

    fn subject(kind: AbuseSubjectKind, value: u8) -> AbuseSubject {
        let mut digest = [0_u8; 32];
        digest[0] = value;

        AbuseSubject::new(kind, SubjectFingerprint::new(1, digest).unwrap())
    }

    #[test]
    fn fingerprint_requires_nonzero_key_version() {
        assert_eq!(
            SubjectFingerprint::new(0, [1; 32]),
            Err(AbuseModelError::InvalidFingerprintVersion)
        );
    }

    #[test]
    fn limit_requires_positive_attempts_and_window() {
        assert_eq!(
            AbuseLimit::new(
                AbuseAction::SmsDispatch,
                AbuseSubjectKind::Phone,
                0,
                Duration::minutes(1),
            ),
            Err(AbuseModelError::InvalidAttemptLimit)
        );

        assert_eq!(
            AbuseLimit::new(
                AbuseAction::SmsDispatch,
                AbuseSubjectKind::Phone,
                3,
                Duration::zero(),
            ),
            Err(AbuseModelError::InvalidWindow)
        );
    }

    #[test]
    fn valid_limit_is_created() {
        let limit = AbuseLimit::new(
            AbuseAction::SmsDispatch,
            AbuseSubjectKind::Phone,
            5,
            Duration::hours(1),
        )
        .unwrap();

        assert_eq!(limit.max_attempts, 5);
        assert_eq!(limit.window, Duration::hours(1));
    }

    #[test]
    fn lock_is_active_only_inside_its_lifetime() {
        let now = Utc::now();
        let lock = AbuseLock::new(
            Ulid::new(),
            subject(AbuseSubjectKind::Phone, 1),
            "sms_abuse".into(),
            now,
            Some(now + Duration::hours(1)),
        )
        .unwrap();

        assert!(!lock.is_active_at(now - Duration::seconds(1)));
        assert!(lock.is_active_at(now));
        assert!(lock.is_active_at(now + Duration::minutes(30)));
        assert!(!lock.is_active_at(now + Duration::hours(1)));
    }

    #[test]
    fn permanent_lock_remains_active_until_released() {
        let now = Utc::now();
        let lock = AbuseLock::new(
            Ulid::new(),
            subject(AbuseSubjectKind::Ip, 2),
            "manual_lock".into(),
            now,
            None,
        )
        .unwrap();

        assert!(lock.is_active_at(now + Duration::days(365)));
    }

    #[test]
    fn lock_release_is_recorded() {
        let now = Utc::now();
        let mut lock = AbuseLock::new(
            Ulid::new(),
            subject(AbuseSubjectKind::Account, 3),
            "manual_lock".into(),
            now,
            None,
        )
        .unwrap();

        let released_at = now + Duration::minutes(5);
        lock.release(released_at).unwrap();

        assert_eq!(lock.released_at, Some(released_at));
        assert!(!lock.is_active_at(released_at));
    }

    #[test]
    fn expired_lock_cannot_be_released_as_active() {
        let now = Utc::now();
        let mut lock = AbuseLock::new(
            Ulid::new(),
            subject(AbuseSubjectKind::Phone, 4),
            "sms_abuse".into(),
            now,
            Some(now + Duration::minutes(1)),
        )
        .unwrap();

        assert_eq!(
            lock.release(now + Duration::minutes(2)),
            Err(AbuseModelError::LockNotActive)
        );
    }

    #[test]
    fn lock_cannot_be_released_twice() {
        let now = Utc::now();
        let mut lock = AbuseLock::new(
            Ulid::new(),
            subject(AbuseSubjectKind::Ip, 5),
            "manual_lock".into(),
            now,
            None,
        )
        .unwrap();

        lock.release(now + Duration::seconds(1)).unwrap();

        assert_eq!(
            lock.release(now + Duration::seconds(2)),
            Err(AbuseModelError::LockAlreadyReleased)
        );
    }

    #[test]
    fn lock_rejects_invalid_expiry_and_reason() {
        let now = Utc::now();

        assert_eq!(
            AbuseLock::new(
                Ulid::new(),
                subject(AbuseSubjectKind::Phone, 6),
                "sms_abuse".into(),
                now,
                Some(now),
            ),
            Err(AbuseModelError::InvalidLockExpiry)
        );

        assert_eq!(
            AbuseLock::new(
                Ulid::new(),
                subject(AbuseSubjectKind::Phone, 6),
                " ".into(),
                now,
                None,
            ),
            Err(AbuseModelError::InvalidReasonCode)
        );
    }

    #[test]
    fn observation_requires_unique_subjects() {
        let ip = subject(AbuseSubjectKind::Ip, 7);
        let phone = subject(AbuseSubjectKind::Phone, 8);

        let observation = AbuseObservation::new(
            AbuseAction::RecoveryRequest,
            vec![ip.clone(), phone],
            Utc::now(),
        )
        .unwrap();

        assert_eq!(observation.subjects.len(), 2);

        assert_eq!(
            AbuseObservation::new(
                AbuseAction::RecoveryRequest,
                vec![ip.clone(), ip],
                Utc::now(),
            ),
            Err(AbuseModelError::DuplicateSubjects)
        );
    }

    #[test]
    fn observation_requires_at_least_one_subject() {
        assert_eq!(
            AbuseObservation::new(AbuseAction::RecoveryRequest, vec![], Utc::now(),),
            Err(AbuseModelError::NoSubjects)
        );
    }

    #[test]
    fn evaluation_constructors_set_expected_decisions() {
        assert_eq!(AbuseEvaluation::allow().decision, AbuseDecision::Allow);

        assert_eq!(
            AbuseEvaluation::deny("active_lock").decision,
            AbuseDecision::Deny
        );

        assert_eq!(
            AbuseEvaluation::require_additional_verification("risk").decision,
            AbuseDecision::RequireAdditionalVerification
        );
    }
}
