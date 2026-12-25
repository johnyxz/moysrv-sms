<?php
declare(strict_types=1);

require_once __DIR__ . '/../../src/Security/OtpPolicy.php';

use MOYSRV\\Sms\\Security\\OtpPolicy;

function policyExpect(bool $condition, string $label): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    echo "PASS: {$label}\n";
}

$limits = OtpPolicy::normalizeLimits([]);
policyExpect($limits['expiry_seconds'] === 300, 'OTP expiry default');
policyExpect(OtpPolicy::normalizeLimits(['max_attempts' => 999])['max_attempts'] === 10, 'attempt limit is clamped');

$counts = ['phone_hour' => 0, 'ip_hour' => 0, 'account_day' => 0, 'global_day' => 0];
policyExpect(OtpPolicy::sendDenial($counts, $limits, [], 1000) === null, 'send allowed below limits');
policyExpect(OtpPolicy::sendDenial(['phone_hour' => 5], $limits, [], 1000) === 'phone_limit', 'phone hourly limit enforced');
policyExpect(OtpPolicy::sendDenial(['ip_hour' => 20], $limits, [], 1000) === 'ip_limit', 'IP hourly limit enforced');
policyExpect(OtpPolicy::sendDenial(['account_day' => 10], $limits, [], 1000) === 'account_limit', 'account daily limit enforced');
policyExpect(OtpPolicy::sendDenial(['global_day' => 200], $limits, [], 1000) === 'global_limit', 'global daily limit enforced');
policyExpect(OtpPolicy::sendDenial($counts, $limits, ['last_sent_at' => 950], 1000) === 'resend_wait', 'resend delay enforced');
policyExpect(OtpPolicy::sendDenial($counts, $limits, ['blocked_until' => 1001], 1000) === 'blocked', 'persistent block respected');

$failed = OtpPolicy::afterFailedAttempt(4, $limits, 1000);
policyExpect($failed['attempts'] === 5 && $failed['blocked_until'] === 4600, 'failed attempts trigger timed lock');
policyExpect(OtpPolicy::isExpired(1000, 1000), 'expiry boundary is inclusive');
