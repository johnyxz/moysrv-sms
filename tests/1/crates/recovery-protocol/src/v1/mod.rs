//! Version 1 integration contracts shared by Recovery, Joomla and MAS.

use chrono::{DateTime, Utc};
use serde::{Deserialize, Serialize};
use uuid::Uuid;

/// Matrix identity as asserted by the trusted MAS integration.
///
/// The pair issuer + subject identifies the external identity.
/// A subject alone is not globally unique.
#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
pub struct MatrixIdentity {
    pub issuer: String,
    pub subject: String,
}

impl MatrixIdentity {
    pub fn validate(&self) -> Result<(), ContractError> {
        if self.issuer.trim().is_empty() {
            return Err(ContractError::EmptyIssuer);
        }

        if self.subject.trim().is_empty() {
            return Err(ContractError::EmptySubject);
        }

        Ok(())
    }
}

/// Lookup request sent to the MAS connector.
#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
pub struct AccountLinkLookupRequest {
    pub identity: MatrixIdentity,
}

/// Lifecycle state of the Joomla <-> MAS account link.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "SCREAMING_SNAKE_CASE")]
pub enum AccountLinkStatus {
    Pending,
    Active,
    Revoked,
}

/// Result returned by the trusted account-link lookup.
#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
pub struct AccountLinkResponse {
    pub link_id: Uuid,
    pub identity: MatrixIdentity,
    pub status: AccountLinkStatus,
}

impl AccountLinkResponse {
    pub fn validate_for_recovery(&self) -> Result<(), ContractError> {
        self.identity.validate()?;

        if self.status != AccountLinkStatus::Active {
            return Err(ContractError::AccountLinkNotActive);
        }

        Ok(())
    }
}

/// Request sent by Recovery to Joomla to obtain the verified phone.
///
/// The caller cannot supply or override the phone number.
#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
pub struct VerifiedPhoneRequest {
    pub link_id: Uuid,
}

/// Verified phone returned by Joomla for an active account link.
///
/// Joomla remains the authority for phone ownership and verification.
#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
pub struct VerifiedPhoneResponse {
    pub link_id: Uuid,
    pub phone_e164: String,
    pub verified_at: DateTime<Utc>,
}

impl VerifiedPhoneResponse {
    pub fn validate(&self) -> Result<(), ContractError> {
        if !is_valid_e164(&self.phone_e164) {
            return Err(ContractError::InvalidPhone);
        }

        Ok(())
    }
}

fn is_valid_e164(value: &str) -> bool {
    let Some(number) = value.strip_prefix('+') else {
        return false;
    };

    (8..=15).contains(&number.len())
        && number.starts_with(|c: char| c.is_ascii_digit() && c != '0')
        && number.bytes().all(|byte| byte.is_ascii_digit())
}

/// Errors detected while validating protocol data.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum ContractError {
    EmptyIssuer,
    EmptySubject,
    AccountLinkNotActive,
    InvalidPhone,
}

impl std::fmt::Display for ContractError {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        write!(f, "{self:?}")
    }
}

impl std::error::Error for ContractError {}

#[cfg(test)]
mod tests {
    use super::*;

    fn identity() -> MatrixIdentity {
        MatrixIdentity {
            issuer: "https://auth.moysrv.ru/".into(),
            subject: "matrix-user-subject".into(),
        }
    }

    #[test]
    fn matrix_identity_requires_issuer_and_subject() {
        assert!(identity().validate().is_ok());

        let invalid_issuer = MatrixIdentity {
            issuer: " ".into(),
            subject: "subject".into(),
        };
        assert_eq!(invalid_issuer.validate(), Err(ContractError::EmptyIssuer));

        let invalid_subject = MatrixIdentity {
            issuer: "https://auth.moysrv.ru/".into(),
            subject: " ".into(),
        };
        assert_eq!(invalid_subject.validate(), Err(ContractError::EmptySubject));
    }

    #[test]
    fn only_active_account_link_can_be_used_for_recovery() {
        for status in [AccountLinkStatus::Pending, AccountLinkStatus::Revoked] {
            let response = AccountLinkResponse {
                link_id: Uuid::new_v4(),
                identity: identity(),
                status,
            };

            assert_eq!(
                response.validate_for_recovery(),
                Err(ContractError::AccountLinkNotActive)
            );
        }

        let active = AccountLinkResponse {
            link_id: Uuid::new_v4(),
            identity: identity(),
            status: AccountLinkStatus::Active,
        };

        assert!(active.validate_for_recovery().is_ok());
    }

    #[test]
    fn account_link_status_uses_stable_wire_names() {
        assert_eq!(
            serde_json::to_string(&AccountLinkStatus::Pending).unwrap(),
            "\"PENDING\""
        );
        assert_eq!(
            serde_json::to_string(&AccountLinkStatus::Active).unwrap(),
            "\"ACTIVE\""
        );
        assert_eq!(
            serde_json::to_string(&AccountLinkStatus::Revoked).unwrap(),
            "\"REVOKED\""
        );
    }

    #[test]
    fn verified_phone_accepts_e164_format() {
        let response = VerifiedPhoneResponse {
            link_id: Uuid::new_v4(),
            phone_e164: "+4915112345678".into(),
            verified_at: Utc::now(),
        };

        assert!(response.validate().is_ok());
    }

    #[test]
    fn verified_phone_rejects_invalid_values() {
        for phone in [
            "4915112345678",
            "+0123456789",
            "+123",
            "+1234567890123456",
            "+49 151 12345678",
            "+49-151-12345678",
            "+abcdefghijk",
        ] {
            let response = VerifiedPhoneResponse {
                link_id: Uuid::new_v4(),
                phone_e164: phone.into(),
                verified_at: Utc::now(),
            };

            assert_eq!(
                response.validate(),
                Err(ContractError::InvalidPhone),
                "accepted invalid phone: {phone}"
            );
        }
    }

    #[test]
    fn lookup_and_phone_contracts_round_trip_json() {
        let lookup = AccountLinkLookupRequest {
            identity: identity(),
        };

        let encoded = serde_json::to_string(&lookup).unwrap();
        let decoded: AccountLinkLookupRequest = serde_json::from_str(&encoded).unwrap();

        assert_eq!(decoded, lookup);

        let phone = VerifiedPhoneResponse {
            link_id: Uuid::new_v4(),
            phone_e164: "+4915112345678".into(),
            verified_at: Utc::now(),
        };

        let encoded = serde_json::to_string(&phone).unwrap();
        let decoded: VerifiedPhoneResponse = serde_json::from_str(&encoded).unwrap();

        assert_eq!(decoded, phone);
    }
}
