<?php
declare(strict_types=1);

require_once __DIR__ . '/../../src/Security/PhoneCrypto.php';
require_once __DIR__ . '/../../src/Security/OtpPolicy.php';
require_once __DIR__ . '/../../src/Security/OtpChallengeService.php';
require_once __DIR__ . '/../../src/Transport/HuaweiSmsResult.php';
require_once __DIR__ . '/../../src/Transport/HuaweiSmsTransport.php';

use MOYSRV\Sms\Transport\HuaweiSmsTransport;

function challengeExpect(bool $condition, string $label): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    echo "PASS: {$label}\n";
}

challengeExpect(HuaweiSmsTransport::normalizePhone('+7 (921) 123-45-67') === '79211234567', 'normalize international Russian phone');
challengeExpect(HuaweiSmsTransport::normalizePhone('8 921 123-45-67') === '79211234567', 'normalize Russian domestic trunk prefix');
challengeExpect(HuaweiSmsTransport::normalizePhone('9211234567') === '79211234567', 'normalize ten-digit default-country phone');
challengeExpect(HuaweiSmsTransport::normalizePhone('00442079460000') === '442079460000', 'normalize international 00 prefix');

try {
    HuaweiSmsTransport::normalizePhone('not-a-phone');
    challengeExpect(false, 'reject invalid phone input');
} catch (InvalidArgumentException) {
    challengeExpect(true, 'reject invalid phone input');
}
