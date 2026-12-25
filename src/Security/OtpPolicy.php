<?php
/**
 * MOYSRV SMS — pure OTP and abuse-limit policy.
 *
 * Database locking and persistence belong to OtpChallengeRepository; this class
 * only validates settings and makes deterministic policy decisions.
 *
 * MOYSRV modifications Copyright (C) 2026 MOYSRV.
 * SPDX-License-Identifier: GPL-2.0-or-later
 */
declare(strict_types=1);

namespace MOYSRV\\Sms\\Security;

final class OtpPolicy
{
    public const DEFAULTS = [
        'expiry_seconds' => 300,
        'resend_seconds' => 60,
        'phone_per_hour' => 5,
        'ip_per_hour' => 20,
        'account_per_day' => 10,
        'global_per_day' => 200,
        'max_attempts' => 5,
        'lockout_seconds' => 3600,
    ];

    /** @param array<string,mixed> $raw
     *  @return array<string,int>
     */
    public static function normalizeLimits(array $raw): array
    {
        $bounds = [
            'expiry_seconds' => [60, 900],
            'resend_seconds' => [10, 600],
            'phone_per_hour' => [1, 50],
            'ip_per_hour' => [1, 500],
            'account_per_day' => [1, 100],
            'global_per_day' => [1, 100000],
            'max_attempts' => [1, 10],
            'lockout_seconds' => [60, 86400],
        ];

        $limits = [];
        foreach ($bounds as $name => [$min, $max]) {
            $value = isset($raw[$name]) && is_numeric($raw[$name])
                ? (int) $raw[$name]
                : self::DEFAULTS[$name];
            $limits[$name] = max($min, min($max, $value));
        }

        return $limits;
    }

    /**
     * @param array<string,int> $counts phone_hour, ip_hour, account_day, global_day
     * @param array<string,int> $limits normalized policy
     * @param array<string,int> $state blocked_until, last_sent_at
     */
    public static function sendDenial(
        array $counts,
        array $limits,
        array $state,
        int $now
    ): ?string {
        if (($state['blocked_until'] ?? 0) > $now) {
            return 'blocked';
        }

        $lastSent = $state['last_sent_at'] ?? 0;
        if ($lastSent > 0 && $now - $lastSent < $limits['resend_seconds']) {
            return 'resend_wait';
        }

        foreach ([
            'phone_hour' => 'phone_limit',
            'ip_hour' => 'ip_limit',
            'account_day' => 'account_limit',
            'global_day' => 'global_limit',
        ] as $counter => $reason) {
            if (($counts[$counter] ?? 0) >= $limits[str_replace(
                ['phone_hour', 'ip_hour', 'account_day', 'global_day'],
                ['phone_per_hour', 'ip_per_hour', 'account_per_day', 'global_per_day'],
                $counter
            )]) {
                return $reason;
            }
        }

        return null;
    }

    /** @return array{attempts:int,blocked_until:int} */
    public static function afterFailedAttempt(int $attempts, array $limits, int $now): array
    {
        $attempts++;
        return [
            'attempts' => $attempts,
            'blocked_until' => $attempts >= $limits['max_attempts']
                ? $now + $limits['lockout_seconds']
                : 0,
        ];
    }

    public static function isExpired(int $expiresAt, int $now): bool
    {
        return $now >= $expiresAt;
    }
}
