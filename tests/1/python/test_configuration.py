import json
import unittest
from datetime import timedelta

from moysrv_recovery import (
    RecoveryConfigError,
    parse_fingerprint_keyring,
    parse_abuse_limits,
    requester_abuse_subjects,
)


class RuntimeConfigurationTests(unittest.TestCase):
    def test_keyring_loads_all_retained_versions(self):
        raw = json.dumps({
            "active_version": 2,
            "keys": {"1": "11" * 32, "2": "22" * 32},
        })
        keyring = parse_fingerprint_keyring(raw)
        subjects = keyring.phone_subjects("+4915112345678")
        self.assertEqual([x.fingerprint.key_version for x in subjects], [1, 2])
        self.assertEqual(keyring.active_version, 2)

    def test_keyring_rejects_weak_unknown_and_noncanonical_config(self):
        invalid = [
            {"active_version": 1, "keys": {"1": "aa" * 16}},
            {"active_version": 2, "keys": {"1": "aa" * 32}},
            {"active_version": 1, "keys": {"01": "aa" * 32}},
            {"active_version": 1, "keys": {"1": "aa" * 32}, "extra": True},
        ]
        for value in invalid:
            with self.subTest(value=value), self.assertRaises(RecoveryConfigError):
                parse_fingerprint_keyring(json.dumps(value))

    def test_abuse_limits_are_explicit_and_duplicate_pairs_rejected(self):
        raw = json.dumps([
            {"action": "RecoveryRequest", "subject_kind": "Ip",
             "max_attempts": 5, "window_seconds": 600},
            {"action": "SmsDispatch", "subject_kind": "Phone",
             "max_attempts": 3, "window_seconds": 3600},
        ])
        limits = parse_abuse_limits(raw)
        self.assertEqual(len(limits), 2)
        self.assertEqual(limits[0].max_attempts, 5)
        self.assertEqual(limits[0].window, timedelta(seconds=600))
        self.assertEqual(parse_abuse_limits("[]"), ())
        duplicate = json.dumps([
            {"action": "RecoveryRequest", "subject_kind": "Ip",
             "max_attempts": 5, "window_seconds": 600},
            {"action": "RecoveryRequest", "subject_kind": "Ip",
             "max_attempts": 6, "window_seconds": 900},
        ])
        with self.assertRaises(RecoveryConfigError):
            parse_abuse_limits(duplicate)

    def test_abuse_limits_reject_boolean_fractional_and_unknown_values(self):
        cases = [
            [{"action": "RecoveryRequest", "subject_kind": "Ip",
              "max_attempts": True, "window_seconds": 60}],
            [{"action": "RecoveryRequest", "subject_kind": "Ip",
              "max_attempts": 5, "window_seconds": 1.5}],
            [{"action": "unknown", "subject_kind": "Ip",
              "max_attempts": 5, "window_seconds": 60}],
            [{"action": "RecoveryRequest", "subject_kind": "Ip",
              "max_attempts": 5, "window_seconds": 10 ** 1000}],
        ]
        for value in cases:
            with self.subTest(value=value), self.assertRaises(RecoveryConfigError):
                parse_abuse_limits(json.dumps(value))


    def test_requester_subject_builder_expands_every_retained_key_version(self):
        keyring = parse_fingerprint_keyring(json.dumps({
            "active_version": 2,
            "keys": {"1": "11" * 32, "2": "22" * 32},
        }))
        subjects = requester_abuse_subjects(
            keyring, "192.0.2.10", "+4915112345678", "https://auth.moysrv.ru/", "oidc-sub"
        )
        self.assertEqual(len(subjects), 6)
        self.assertEqual(
            [subject.kind.value for subject in subjects],
            ["Ip", "Ip", "Phone", "Phone", "Account", "Account"],
        )
        self.assertEqual(
            [subject.fingerprint.key_version for subject in subjects],
            [1, 2, 1, 2, 1, 2],
        )


if __name__ == "__main__":
    unittest.main()
