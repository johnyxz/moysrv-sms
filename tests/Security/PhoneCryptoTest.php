<?php
declare(strict_types=1);

require_once __DIR__ . '/../../src/Security/PhoneCrypto.php';

use MOYSRV\\Sms\\Security\\PhoneCrypto;

function cryptoExpect(bool $condition, string $label): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    echo "PASS: {$label}\n";
}

$crypto = new PhoneCrypto(str_repeat('s', 48));
$phone = '+79211234567';
$ciphertext = $crypto->encryptPhone($phone);

cryptoExpect($ciphertext !== $phone && str_starts_with($ciphertext, 'v1:'), 'phone encrypted with versioned format');
cryptoExpect($crypto->decryptPhone($ciphertext) === $phone, 'phone decrypts to original value');
cryptoExpect($crypto->phoneHash($phone) === $crypto->phoneHash($phone), 'phone lookup hash is stable');
cryptoExpect($crypto->phoneHash($phone) !== (new PhoneCrypto(str_repeat('x', 48)))->phoneHash($phone), 'phone lookup hash is keyed');
cryptoExpect($crypto->ipHash('192.0.2.10') !== '192.0.2.10', 'IP address is stored as a keyed hash');

$otp = $crypto->otpHash('001234', 'phone_verify', 42);
cryptoExpect($crypto->verifyOtp('001234', 'phone_verify', 42, $otp), 'OTP verifies in matching account and purpose');
cryptoExpect(!$crypto->verifyOtp('001234', 'login', 42, $otp), 'OTP cannot be replayed across purposes');
cryptoExpect(!$crypto->verifyOtp('001234', 'phone_verify', 43, $otp), 'OTP cannot be replayed across accounts');
cryptoExpect(!$crypto->verifyOtp('991234', 'phone_verify', 42, $otp), 'wrong OTP rejected');

$tampered = substr($ciphertext, 0, -2) . 'AA';
try {
    $crypto->decryptPhone($tampered);
    cryptoExpect(false, 'tampered ciphertext rejected');
} catch (RuntimeException) {
    cryptoExpect(true, 'tampered ciphertext rejected');
}

try {
    new PhoneCrypto('short');
    cryptoExpect(false, 'short master secret rejected');
} catch (InvalidArgumentException) {
    cryptoExpect(true, 'short master secret rejected');
}
