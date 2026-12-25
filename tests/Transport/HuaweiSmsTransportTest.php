<?php
declare(strict_types=1);

require_once __DIR__ . '/../../src/Transport/HuaweiSmsResult.php';
require_once __DIR__ . '/../../src/Transport/HuaweiSmsTransport.php';

use MOYSRV\Sms\Transport\HuaweiSmsTransport;
use MOYSRV\Sms\Transport\HuaweiSmsResult;

function expectSame(string $expected, string $actual, string $label): void
{
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL: {$label}; expected {$expected}, got {$actual}\n");
        exit(1);
    }
    echo "PASS: {$label}\n";
}

expectSame('79211234567', HuaweiSmsTransport::normalizePhone('+7 921 123-45-67'), 'E.164 formatted +7');
expectSame('79211234567', HuaweiSmsTransport::normalizePhone('9211234567'), '10-digit Russian mobile');
expectSame('79211234567', HuaweiSmsTransport::normalizePhone('8 (921) 123-45-67'), 'Russian trunk prefix');
expectSame('14155552671', HuaweiSmsTransport::normalizePhone('4155552671', '1'), 'generic default country code');

$transport = new HuaweiSmsTransport('/path/that/does/not/exist', 20, '1');
$result = $transport->send('4155552671', 'test', true, true);
expectSame(HuaweiSmsResult::ACCEPTED, $result->status, 'test mode validates without sending');

$result = $transport->send('+7 921 123-45-67', 'test', false, false);
expectSame(HuaweiSmsResult::DISABLED, $result->status, 'disabled gateway does not send');

try {
    HuaweiSmsTransport::normalizePhone('123');
    fwrite(STDERR, "FAIL: invalid phone rejected\n");
    exit(1);
} catch (InvalidArgumentException) {
    echo "PASS: invalid phone rejected\n";
}
