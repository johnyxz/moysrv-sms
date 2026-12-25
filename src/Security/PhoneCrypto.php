<?php
/**
 * MOYSRV SMS — authenticated phone-data encryption and blind indexes.
 *
 * The Joomla configuration secret is key material only; purpose-specific keys
 * are derived with HKDF so encryption and lookup hashes are cryptographically
 * separated. No secret is stored in this repository or database.
 *
 * MOYSRV modifications Copyright (C) 2026 MOYSRV.
 * SPDX-License-Identifier: GPL-2.0-or-later
 */
declare(strict_types=1);

namespace MOYSRV\\Sms\\Security;

use InvalidArgumentException;
use RuntimeException;

final class PhoneCrypto
{
    private const CIPHER = 'aes-256-gcm';
    private const NONCE_BYTES = 12;
    private const TAG_BYTES = 16;

    private string $encryptionKey;
    private string $lookupKey;

    public function __construct(string $masterSecret)
    {
        if (strlen($masterSecret) < 32) {
            throw new InvalidArgumentException('Master secret must contain at least 32 bytes.');
        }

        $this->encryptionKey = hash_hkdf('sha256', $masterSecret, 32, 'moysrv-sms/phone-encryption/v1');
        $this->lookupKey = hash_hkdf('sha256', $masterSecret, 32, 'moysrv-sms/phone-lookup/v1');
    }

    /**
     * Encrypt a phone number using AES-256-GCM.
     * Format: v1:<base64(nonce || tag || ciphertext)>.
     */
    public function encryptPhone(string $phone): string
    {
        if ($phone === '') {
            throw new InvalidArgumentException('Phone number must not be empty.');
        }

        $nonce = random_bytes(self::NONCE_BYTES);
        $tag = '';
        $ciphertext = openssl_encrypt(
            $phone,
            self::CIPHER,
            $this->encryptionKey,
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            'moysrv-sms:phone:v1',
            self::TAG_BYTES
        );

        if ($ciphertext === false || strlen($tag) !== self::TAG_BYTES) {
            throw new RuntimeException('Phone encryption failed.');
        }

        return 'v1:' . base64_encode($nonce . $tag . $ciphertext);
    }

    /**
     * Decrypt a v1 phone ciphertext. Invalid or modified data throws; it never
     * silently becomes an empty phone number.
     */
    public function decryptPhone(string $encoded): string
    {
        if (!str_starts_with($encoded, 'v1:')) {
            throw new InvalidArgumentException('Unsupported phone ciphertext version.');
        }

        $raw = base64_decode(substr($encoded, 3), true);
        if ($raw === false || strlen($raw) < self::NONCE_BYTES + self::TAG_BYTES + 1) {
            throw new InvalidArgumentException('Malformed phone ciphertext.');
        }

        $nonce = substr($raw, 0, self::NONCE_BYTES);
        $tag = substr($raw, self::NONCE_BYTES, self::TAG_BYTES);
        $ciphertext = substr($raw, self::NONCE_BYTES + self::TAG_BYTES);

        $phone = openssl_decrypt(
            $ciphertext,
            self::CIPHER,
            $this->encryptionKey,
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            'moysrv-sms:phone:v1'
        );

        if ($phone === false) {
            throw new RuntimeException('Phone ciphertext authentication failed.');
        }

        return $phone;
    }

    /** Stable keyed lookup hash; the plaintext phone is never needed for lookup. */
    public function phoneHash(string $normalizedPhone): string
    {
        if ($normalizedPhone === '') {
            throw new InvalidArgumentException('Normalized phone must not be empty.');
        }

        return hash_hmac('sha256', "phone\0" . $normalizedPhone, $this->lookupKey);
    }

    /** Stable keyed hash for an IP address used in abuse controls and audit. */
    public function ipHash(string $ipAddress): string
    {
        if (filter_var($ipAddress, FILTER_VALIDATE_IP) === false) {
            throw new InvalidArgumentException('IP address is invalid.');
        }

        return hash_hmac('sha256', "ip\0" . $ipAddress, $this->lookupKey);
    }

    /** Purpose- and account-bound OTP hash; never store the numeric code itself. */
    public function otpHash(string $code, string $purpose, int $accountId): string
    {
        if (!preg_match('/^[0-9]{6}$/D', $code) || $purpose === '' || $accountId < 1) {
            throw new InvalidArgumentException('OTP context or code is invalid.');
        }

        return hash_hmac(
            'sha256',
            "otp\0" . $purpose . "\0" . $accountId . "\0" . $code,
            $this->lookupKey
        );
    }

    public function verifyOtp(string $code, string $purpose, int $accountId, string $storedHash): bool
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $storedHash)) {
            return false;
        }

        try {
            return hash_equals($storedHash, $this->otpHash($code, $purpose, $accountId));
        } catch (InvalidArgumentException) {
            return false;
        }
    }
}
