//! Joomla integration for MOYSRV Account Recovery.
//!
//! Implements HMAC-SHA256 request authentication.
//! The shared secret is loaded from a protected external configuration file.

use hmac::{Hmac, Mac};
use rand::{rngs::OsRng, RngCore};
use sha2::{Digest, Sha256};
use std::{
    env,
    error::Error,
    fmt,
    fs,
    path::Path,
    time::{SystemTime, UNIX_EPOCH},
};

type HmacSha256 = Hmac<Sha256>;

const DEFAULT_CONFIG: &str =
    "/etc/moysrv-account-recovery-rust/joomla-hmac.conf";

pub struct JoomlaHmacConfig {
    key_id: String,
    secret: [u8; 32],
}

pub struct SignedHeaders {
    pub key_id: String,
    pub timestamp: String,
    pub nonce: String,
    pub signature: String,
}

#[derive(Debug)]
pub enum JoomlaHmacError {
    Io(std::io::Error),
    InvalidConfig(&'static str),
    InvalidRequest(&'static str),
    Clock,
}

impl fmt::Display for JoomlaHmacError {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            Self::Io(e) => write!(f, "configuration I/O error: {e}"),
            Self::InvalidConfig(e) => write!(f, "invalid HMAC configuration: {e}"),
            Self::InvalidRequest(e) => write!(f, "invalid request: {e}"),
            Self::Clock => write!(f, "system clock is before UNIX epoch"),
        }
    }
}

impl Error for JoomlaHmacError {}

impl From<std::io::Error> for JoomlaHmacError {
    fn from(value: std::io::Error) -> Self {
        Self::Io(value)
    }
}

impl JoomlaHmacConfig {
    pub fn load() -> Result<Self, JoomlaHmacError> {
        let path = env::var("MOYSRV_JOOMLA_HMAC_CONFIG")
            .unwrap_or_else(|_| DEFAULT_CONFIG.to_owned());

        Self::from_file(path)
    }

    pub fn from_file(path: impl AsRef<Path>) -> Result<Self, JoomlaHmacError> {
        let contents = fs::read_to_string(path)?;
        let mut key_id: Option<String> = None;
        let mut secret_hex: Option<String> = None;

        for line in contents.lines() {
            let line = line.trim();

            if line.is_empty() || line.starts_with('#') {
                continue;
            }

            let (key, value) = line
                .split_once('=')
                .ok_or(JoomlaHmacError::InvalidConfig("expected key=value"))?;

            match key.trim() {
                "key_id" if key_id.is_none() => {
                    key_id = Some(value.trim().to_owned());
                }
                "secret_hex" if secret_hex.is_none() => {
                    secret_hex = Some(value.trim().to_owned());
                }
                "key_id" | "secret_hex" => {
                    return Err(JoomlaHmacError::InvalidConfig("duplicate field"));
                }
                _ => {
                    return Err(JoomlaHmacError::InvalidConfig("unknown field"));
                }
            }
        }

        let key_id = key_id
            .filter(|v| !v.is_empty() && v.len() <= 32)
            .ok_or(JoomlaHmacError::InvalidConfig("missing or invalid key_id"))?;

        let secret_bytes = hex::decode(
            secret_hex.ok_or(JoomlaHmacError::InvalidConfig("missing secret_hex"))?
        )
        .map_err(|_| JoomlaHmacError::InvalidConfig("secret_hex is not hexadecimal"))?;

        let secret: [u8; 32] = secret_bytes
            .try_into()
            .map_err(|_| JoomlaHmacError::InvalidConfig("secret must be exactly 32 bytes"))?;

        Ok(Self { key_id, secret })
    }

    pub fn sign_request(
        &self,
        method: &str,
        request_uri: &str,
        body: &[u8],
    ) -> Result<SignedHeaders, JoomlaHmacError> {
        let timestamp = SystemTime::now()
            .duration_since(UNIX_EPOCH)
            .map_err(|_| JoomlaHmacError::Clock)?
            .as_secs();

        let mut nonce_bytes = [0u8; 32];
        OsRng.fill_bytes(&mut nonce_bytes);

        let nonce = hex::encode(nonce_bytes);

        self.sign_at(method, request_uri, timestamp, &nonce, body)
    }

    fn sign_at(
        &self,
        method: &str,
        request_uri: &str,
        timestamp: u64,
        nonce: &str,
        body: &[u8],
    ) -> Result<SignedHeaders, JoomlaHmacError> {
        let method = method.to_ascii_uppercase();

        if method.is_empty()
            || !method.bytes().all(|b| b.is_ascii_uppercase() || b == b'-')
        {
            return Err(JoomlaHmacError::InvalidRequest("invalid HTTP method"));
        }

        if !request_uri.starts_with('/')
            || request_uri.contains('#')
            || request_uri.contains('\r')
            || request_uri.contains('\n')
        {
            return Err(JoomlaHmacError::InvalidRequest("invalid request URI"));
        }

        if nonce.len() != 64
            || !nonce.bytes().all(|b| b.is_ascii_hexdigit())
        {
            return Err(JoomlaHmacError::InvalidRequest("invalid nonce"));
        }

        let body_hash = hex::encode(Sha256::digest(body));

        let canonical = format!(
            "{}\n{}\n{}\n{}\n{}",
            method,
            request_uri,
            timestamp,
            nonce,
            body_hash
        );

        let mut mac = HmacSha256::new_from_slice(&self.secret)
            .map_err(|_| JoomlaHmacError::InvalidConfig("invalid HMAC key"))?;

        mac.update(canonical.as_bytes());

        let signature = hex::encode(mac.finalize().into_bytes());

        Ok(SignedHeaders {
            key_id: self.key_id.clone(),
            timestamp: timestamp.to_string(),
            nonce: nonce.to_owned(),
            signature,
        })
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn test_config() -> JoomlaHmacConfig {
        JoomlaHmacConfig {
            key_id: "v1".to_owned(),
            secret: [7u8; 32],
        }
    }

    #[test]
    fn signs_request_with_expected_header_format() {
        let config = test_config();

        let result = config.sign_at(
            "POST",
            "/api/index.php/v1/moysrvrecovery/verified-phone",
            1_800_000_000,
            &"ab".repeat(32),
            br#"{"link_id":"test"}"#,
        ).unwrap();

        assert_eq!(result.key_id, "v1");
        assert_eq!(result.timestamp, "1800000000");
        assert_eq!(result.nonce.len(), 64);
        assert_eq!(result.signature.len(), 64);
        assert!(result.signature.bytes().all(|b| b.is_ascii_hexdigit()));
    }

    #[test]
    fn method_is_normalized_to_uppercase() {
        let config = test_config();

        let a = config.sign_at("post", "/api/test", 100, &"cd".repeat(32), b"")
            .unwrap();
        let b = config.sign_at("POST", "/api/test", 100, &"cd".repeat(32), b"")
            .unwrap();

        assert_eq!(a.signature, b.signature);
    }

    #[test]
    fn rejects_invalid_uri() {
        let config = test_config();

        assert!(config.sign_at("POST", "https://example.com/api", 100,
            &"cd".repeat(32), b"").is_err());
    }

    #[test]
    fn rejects_invalid_nonce() {
        let config = test_config();

        assert!(config.sign_at("POST", "/api/test", 100, "short", b"").is_err());
    }

    #[test]
    fn body_changes_signature() {
        let config = test_config();
        let nonce = &"ef".repeat(32);

        let a = config.sign_at("POST", "/api/test", 100, nonce, b"first").unwrap();
        let b = config.sign_at("POST", "/api/test", 100, nonce, b"second").unwrap();

        assert_ne!(a.signature, b.signature);
    }
}
