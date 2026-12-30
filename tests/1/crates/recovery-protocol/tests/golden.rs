use chrono::{DateTime, Utc};
use recovery_protocol::v1::{
    AccountLinkLookupRequest, AccountLinkResponse, AccountLinkStatus, MatrixIdentity,
    VerifiedPhoneRequest, VerifiedPhoneResponse,
};
use serde_json::{json, Value};
use uuid::Uuid;

fn fixture() -> Value {
    serde_json::from_str(include_str!("../../../fixtures/protocol-v1.json"))
        .expect("valid shared protocol fixture")
}

fn identity() -> MatrixIdentity {
    MatrixIdentity {
        issuer: "https://auth.moysrv.ru/".into(),
        subject: "matrix-user-subject".into(),
    }
}

#[test]
fn rust_protocol_serialization_matches_shared_python_fixture() {
    let expected = fixture();
    let id = Uuid::parse_str("018f47a2-7b3c-7def-8abc-1234567890ab").unwrap();
    let timestamp = DateTime::parse_from_rfc3339("2026-12-30T09:10:11.123+00:00")
        .unwrap()
        .with_timezone(&Utc);

    let lookup = AccountLinkLookupRequest { identity: identity() };
    assert_eq!(serde_json::to_value(lookup).unwrap(),
               expected["account_link_lookup_request"]);

    let link = AccountLinkResponse {
        link_id: id,
        identity: identity(),
        status: AccountLinkStatus::Active,
    };
    assert_eq!(serde_json::to_value(link).unwrap(),
               expected["account_link_response"]);

    let request = VerifiedPhoneRequest { link_id: id };
    assert_eq!(serde_json::to_value(request).unwrap(),
               expected["verified_phone_request"]);

    let phone = VerifiedPhoneResponse {
        link_id: id,
        phone_e164: "+4915112345678".into(),
        verified_at: timestamp,
    };
    assert_eq!(serde_json::to_value(phone).unwrap(),
               expected["verified_phone_response"]);
}
