use async_trait::async_trait;
use chrono::Utc;
use sha2::{Digest, Sha256};
use ulid::Ulid;

use crate::grant::RecoveryGrant;

#[derive(Clone, Debug)]
pub struct RecoveryRequester {
    pub ip: Option<std::net::IpAddr>,
    pub user_agent: Option<String>,
}

#[derive(Clone, Debug)]
pub struct RecoveryReceipt {
    pub grant_id: Ulid,
    pub identity_provider: String,
    pub subject_id: String,
}

#[derive(Debug)]
pub struct RecoveryError {
    pub code: &'static str,
    pub message: String,
}

impl RecoveryError {
    pub fn new(code: &'static str, message: impl Into<String>) -> Self {
        Self {
            code,
            message: message.into(),
        }
    }
}

#[async_trait]
pub trait RecoveryGrantStore: Send + Sync {
    async fn consume(&self, token_hash: [u8; 32]) -> Result<Option<RecoveryGrant>, RecoveryError>;
}

#[async_trait]
pub trait RecoveryPolicy: Send + Sync {
    async fn check(
        &self,
        identity_provider: &str,
        subject_id: &str,
        requester: &RecoveryRequester,
    ) -> Result<(), RecoveryError>;
}

#[async_trait]
pub trait RecoveryProvisioner: Send + Sync {
    async fn provision(
        &self,
        identity_provider: &str,
        subject_id: &str,
        requester: &RecoveryRequester,
    ) -> Result<(), RecoveryError>;
}

pub struct RecoveryCoordinator<S, P, A> {
    store: S,
    policy: P,
    provisioner: A,
}

impl<S, P, A> RecoveryCoordinator<S, P, A>
where
    S: RecoveryGrantStore,
    P: RecoveryPolicy,
    A: RecoveryProvisioner,
{
    pub fn new(store: S, policy: P, provisioner: A) -> Self {
        Self {
            store,
            policy,
            provisioner,
        }
    }

    pub async fn execute(
        &self,
        bearer_token: &str,
        requester: RecoveryRequester,
    ) -> Result<RecoveryReceipt, RecoveryError> {
        if bearer_token.is_empty() {
            return Err(RecoveryError::new(
                "invalid_token",
                "Recovery token is empty",
            ));
        }

        let token_hash: [u8; 32] = Sha256::digest(bearer_token.as_bytes()).into();

        let grant = self.store.consume(token_hash).await?.ok_or_else(|| {
            RecoveryError::new(
                "invalid_or_consumed_grant",
                "Recovery grant is invalid, expired or already consumed",
            )
        })?;

        if !grant.is_consumed_valid_at(Utc::now()) {
            return Err(RecoveryError::new(
                "invalid_grant_state",
                "Consumed grant has an invalid state",
            ));
        }

        self.policy
            .check(&grant.identity_provider, &grant.subject_id, &requester)
            .await?;

        self.provisioner
            .provision(&grant.identity_provider, &grant.subject_id, &requester)
            .await?;

        Ok(RecoveryReceipt {
            grant_id: grant.id,
            identity_provider: grant.identity_provider,
            subject_id: grant.subject_id,
        })
    }
}
