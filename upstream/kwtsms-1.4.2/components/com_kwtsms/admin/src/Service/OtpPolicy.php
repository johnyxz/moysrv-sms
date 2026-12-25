<?php
/**
 * FILE:      src/com_kwtsms/admin/src/Service/OtpPolicy.php
 * AUTHOR:    kwtSMS integration
 * WHAT:      Pure logic for SMS codes: code generation, hashing, verification, expiry, send limits
 *            (per phone, per IP, resend wait, lockout) and wrong-try counting. No database, no Joomla.
 * WHY:       Keeps the security rules in one small, unit-testable class. OtpService only stores and loads rows.
 * USAGE:     OtpPolicy::generateCode(); OtpPolicy::hashCode($code, 'login:7', $secret); OtpPolicy::checkSend($state, $limits, time());
 * DEPENDS:   PHP 8.1 only.
 *
 * @package     kwtSMS for Joomla
 * @copyright   Copyright (C) 2025 kwtSMS. All rights reserved.
 * @license     GNU General Public License version 2 or later; see LICENSE
 */

namespace KwtSMS\Component\Kwtsms\Administrator\Service;

defined('_JEXEC') or die;

final class OtpPolicy
{
    public const CODE_LENGTH = 6;

    /** Safe defaults, also the values seeded into the settings table. */
    public const DEFAULTS = [
        'expiry_minutes'  => 5,
        'phone_per_hour'  => 5,
        'ip_per_hour'     => 20,
        'resend_seconds'  => 60,
        'max_tries'       => 5,
        'lockout_minutes' => 15,
        // per user and site-wide daily caps
        'user_per_day'    => 10,
        'site_per_day'    => 200,
    ];

    /** Reasons returned by checkSend(). */
    public const ERR_LOCKED      = 'locked';
    public const ERR_WAIT        = 'wait';
    public const ERR_PHONE_LIMIT = 'phone_limit';
    public const ERR_IP_LIMIT    = 'ip_limit';
    public const ERR_USER_LIMIT  = 'user_limit';
    public const ERR_SITE_LIMIT  = 'site_limit';

    /**
     * Random numeric code with leading zeros kept, from the system CSPRNG.
     */
    public static function generateCode(int $length = self::CODE_LENGTH): string
    {
        $length = max(4, min(10, $length));
        $code   = '';

        for ($i = 0; $i < $length; $i++) {
            $code .= (string) random_int(0, 9);
        }

        return $code;
    }

    /**
     * Keyed hash of a code, bound to a context (purpose and user) so a hash cannot be reused elsewhere.
     */
    public static function hashCode(string $code, string $context, string $secret): string
    {
        return hash_hmac('sha256', $context . '|' . $code, $secret);
    }

    /**
     * Hash of a phone number for the counters, so the table never holds the raw number.
     */
    public static function hashPhone(string $normalizedPhone, string $secret): string
    {
        return hash_hmac('sha256', 'phone|' . $normalizedPhone, $secret);
    }

    /**
     * Constant-time check of a submitted code against a stored hash.
     */
    public static function verifyCode(string $submitted, string $storedHash, string $context, string $secret): bool
    {
        $submitted = self::cleanCode($submitted);

        if ($submitted === '' || $storedHash === '') {
            return false;
        }

        return hash_equals($storedHash, self::hashCode($submitted, $context, $secret));
    }

    /**
     * Keep digits only (users paste codes with spaces; Arabic-Indic digits are converted).
     */
    public static function cleanCode(string $code): string
    {
        $code = strtr($code, [
            "\u{0660}" => '0', "\u{0661}" => '1', "\u{0662}" => '2', "\u{0663}" => '3', "\u{0664}" => '4',
            "\u{0665}" => '5', "\u{0666}" => '6', "\u{0667}" => '7', "\u{0668}" => '8', "\u{0669}" => '9',
        ]);

        return preg_replace('/\D/', '', $code) ?? '';
    }

    public static function isExpired(int $expiresAt, int $now): bool
    {
        return $now >= $expiresAt;
    }

    /**
     * Clamp raw settings (strings from the database, possibly missing) to sane integer limits.
     *
     * @param array<string, mixed> $raw
     *
     * @return array<string, int>
     */
    public static function normalizeLimits(array $raw): array
    {
        $bounds = [
            // 3-10 so the Arabic template's دقائق is always correct
            'expiry_minutes'  => [3, 10],
            'phone_per_hour'  => [1, 50],
            'ip_per_hour'     => [1, 500],
            'resend_seconds'  => [10, 600],
            'max_tries'       => [1, 20],
            'lockout_minutes' => [1, 1440],
            'user_per_day'    => [1, 100],
            'site_per_day'    => [1, 100000],
        ];
        $out = [];

        foreach ($bounds as $key => [$min, $max]) {
            $value = isset($raw[$key]) && is_numeric($raw[$key]) ? (int) $raw[$key] : self::DEFAULTS[$key];
            $out[$key] = max($min, min($max, $value));
        }

        return $out;
    }

    /**
     * Decide whether a new code may be sent. Returns null when allowed, else an ERR_* reason.
     *
     * @param array{locked_until?: int, last_send?: int, phone_count?: int, ip_count?: int} $state
     *        locked_until: unix time the phone is locked until (0 = not locked)
     *        last_send:    unix time of the last code sent to this phone (0 = never)
     *        phone_count:  codes sent to this phone in the last hour
     *        ip_count:     codes sent from this IP in the last hour
     * @param array<string, int> $limits from normalizeLimits()
     */
    public static function checkSend(array $state, array $limits, int $now): ?string
    {
        if (($state['locked_until'] ?? 0) > $now) {
            return self::ERR_LOCKED;
        }

        $last = $state['last_send'] ?? 0;

        if ($last > 0 && $now - $last < $limits['resend_seconds']) {
            return self::ERR_WAIT;
        }

        if (($state['phone_count'] ?? 0) >= $limits['phone_per_hour']) {
            return self::ERR_PHONE_LIMIT;
        }

        if (($state['ip_count'] ?? 0) >= $limits['ip_per_hour']) {
            return self::ERR_IP_LIMIT;
        }

        // user_count = SMS for this user in 24 h, site_count = all SMS of this kind in 24 h
        if (($state['user_count'] ?? 0) >= ($limits['user_per_day'] ?? self::DEFAULTS['user_per_day'])) {
            return self::ERR_USER_LIMIT;
        }

        if (($state['site_count'] ?? 0) >= ($limits['site_per_day'] ?? self::DEFAULTS['site_per_day'])) {
            return self::ERR_SITE_LIMIT;
        }

        return null;
    }

    /**
     * Seconds the caller must still wait before the next send (for the ERR_WAIT message).
     */
    public static function waitSeconds(int $lastSend, array $limits, int $now): int
    {
        return max(0, $limits['resend_seconds'] - ($now - $lastSend));
    }

    /**
     * Apply one wrong try. Returns the new try count and, when the maximum is reached, the lockout end.
     *
     * @return array{tries: int, locked_until: int}
     */
    public static function afterWrongTry(int $tries, array $limits, int $now): array
    {
        $tries++;

        return [
            'tries'        => $tries,
            'locked_until' => $tries >= $limits['max_tries'] ? $now + $limits['lockout_minutes'] * 60 : 0,
        ];
    }
}
