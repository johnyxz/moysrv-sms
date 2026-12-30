use std::net::IpAddr;

use chrono::{DateTime, Utc};
use ulid::Ulid;

/// Independent, one-time account recovery grant.
/// Only the SHA-256 hash of the bearer secret is persisted.
#[derive(Clone, Debug)]
pub struct RecoveryGrant {
    pub id: Ulid,
    pub identity_provider: String,
    pub subject_id: String,
    pub token_hash: [u8; 32],
    pub requester_ip: Option<IpAddr>,
    pub user_agent: Option<String>,
    pub human_name: Option<String>,
    pub created_at: DateTime<Utc>,
    pub expires_at: DateTime<Utc>,
    pub consumed_at: Option<DateTime<Utc>>,
}

impl RecoveryGrant {
    pub fn is_valid_at(&self, now: DateTime<Utc>) -> bool {
        self.consumed_at.is_none() && self.expires_at > now && self.expires_at > self.created_at
    }

    pub fn is_consumed_valid_at(&self, now: DateTime<Utc>) -> bool {
        self.consumed_at.is_some() && self.expires_at > now && self.expires_at > self.created_at
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use chrono::Duration;

    fn grant(
        created_at: DateTime<Utc>,
        expires_at: DateTime<Utc>,
        consumed_at: Option<DateTime<Utc>>,
    ) -> RecoveryGrant {
        RecoveryGrant {
            id: Ulid::new(),
            identity_provider: "moysrv".into(),
            subject_id: "@test:moysrv.ru".into(),
            token_hash: [7u8; 32],
            requester_ip: None,
            user_agent: None,
            human_name: None,
            created_at,
            expires_at,
            consumed_at,
        }
    }

    #[test]
    fn valid_unconsumed_grant_is_valid() {
        let now = Utc::now();
        let g = grant(now - Duration::minutes(1), now + Duration::minutes(5), None);
        assert!(g.is_valid_at(now));
        assert!(!g.is_consumed_valid_at(now));
    }

    #[test]
    fn expired_grant_is_invalid() {
        let now = Utc::now();
        let g = grant(
            now - Duration::minutes(10),
            now - Duration::minutes(1),
            None,
        );
        assert!(!g.is_valid_at(now));
        assert!(!g.is_consumed_valid_at(now));
    }

    #[test]
    fn consumed_grant_is_not_reusable_as_new_grant() {
        let now = Utc::now();
        let g = grant(
            now - Duration::minutes(1),
            now + Duration::minutes(5),
            Some(now),
        );
        assert!(!g.is_valid_at(now));
        assert!(g.is_consumed_valid_at(now));
    }

    #[test]
    fn expiry_must_be_after_creation() {
        let now = Utc::now();
        let g = grant(now, now - Duration::seconds(1), None);
        assert!(!g.is_valid_at(now));
    }
}
