<?php
/**
 * MOYSRV SMS — transactional, account-bound OTP challenge service.
 *
 * This service creates and verifies challenges. It deliberately does not send
 * SMS itself: callers must pass the returned code to the configured transport
 * and invalidate the challenge if the transport rejects the request.
 *
 * Standalone SMS login is intentionally excluded until phone-to-account
 * resolution has its own reviewed flow.
 *
 * SPDX-License-Identifier: GPL-2.0-or-later
 */
declare(strict_types=1);

namespace MOYSRV\Sms\Security;

use Joomla\Database\DatabaseInterface;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use MOYSRV\Sms\Transport\HuaweiSmsTransport;
use MOYSRV\Sms\Transport\HuaweiSmsResult;

final class OtpChallengeService
{
    private const CHALLENGE_TABLE = '#__moysrv_sms_challenges';
    private const LIMIT_TABLE = '#__moysrv_sms_rate_limits';
    private const AUDIT_TABLE = '#__moysrv_sms_audit';
    private const PURPOSES = ['phone_verify', 'mfa'];

    public function __construct(
        private readonly DatabaseInterface $db,
        private readonly PhoneCrypto $crypto,
        private readonly array $limits = []
    ) {
    }

    /**
     * Create an account-bound OTP challenge.
     *
     * The returned code exists only in this process and must never be logged
     * or persisted. This method does not send an SMS.
     *
     * @return array{status:string,reason?:string,challenge_id?:string,code?:string,expires_at?:string}
     */
    public function issue(int $userId, string $phone, string $ipAddress, string $purpose): array
    {
        if ($userId < 1 || !in_array($purpose, self::PURPOSES, true)) {
            throw new InvalidArgumentException('OTP account or purpose is invalid.');
        }

        $normalizedPhone = HuaweiSmsTransport::normalizePhone($phone);
        $phoneHash = $this->crypto->phoneHash($normalizedPhone);
        $ipHash = $this->crypto->ipHash($ipAddress);
        $policy = OtpPolicy::normalizeLimits($this->limits);
        $now = time();
        $nowSql = gmdate('Y-m-d H:i:s', $now);
        $hourStart = gmdate('Y-m-d H:00:00', $now);
        $dayStart = gmdate('Y-m-d 00:00:00', $now);
        $accountHash = hash('sha256', "moysrv-sms:account\0" . $userId);
        $globalHash = hash('sha256', 'moysrv-sms:global');

        $this->db->transactionStart();

        try {
            // Increment fixed UTC buckets before checking limits. The unique
            // primary key serializes concurrent requests for the same scope.
            $phoneCount = $this->incrementCounter('phone', $phoneHash, $hourStart, $nowSql);
            $ipCount = $this->incrementCounter('ip', $ipHash, $hourStart, $nowSql);
            $accountCount = $this->incrementCounter('account', $accountHash, $dayStart, $nowSql);
            $globalCount = $this->incrementCounter('global', $globalHash, $dayStart, $nowSql);

            $blockedUntil = max(
                $this->getBlock('phone', $phoneHash),
                $this->getBlock('ip', $ipHash),
                $this->getBlock('account', $accountHash)
            );

            $lastSent = $this->getLastSentAt($phoneHash, $purpose);
            $denial = OtpPolicy::sendDenial(
                [
                    'phone_hour' => max(0, $phoneCount - 1),
                    'ip_hour' => max(0, $ipCount - 1),
                    'account_day' => max(0, $accountCount - 1),
                    'global_day' => max(0, $globalCount - 1),
                ],
                $policy,
                ['blocked_until' => $blockedUntil, 'last_sent_at' => $lastSent],
                $now
            );

            if ($denial !== null) {
                $this->audit('otp_issue_denied', $userId, $phoneHash, $ipHash, 'denied', ['reason' => $denial], $nowSql);
                $this->db->transactionCommit();

                return ['status' => 'denied', 'reason' => $denial];
            }

            $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            $challengeId = self::uuidV4();
            $expiresAt = gmdate('Y-m-d H:i:s', $now + $policy['expiry_seconds']);
            $codeHash = $this->crypto->otpHash($code, $purpose, $userId);

            $sql = 'INSERT INTO ' . $this->table(self::CHALLENGE_TABLE)
                . ' (id, user_id, phone_hash, ip_hash, purpose, code_hash, dispatch_status, attempts, max_attempts, expires_at, consumed_at, locked_until, created_at)'
                . ' VALUES (' . implode(', ', [
                    $this->db->quote($challengeId),
                    (string) $userId,
                    $this->db->quote($phoneHash),
                    $this->db->quote($ipHash),
                    $this->db->quote($purpose),
                    $this->db->quote($codeHash),
                    $this->db->quote('pending'),
                    '0',
                    (string) $policy['max_attempts'],
                    $this->db->quote($expiresAt),
                    'NULL',
                    'NULL',
                    $this->db->quote($nowSql),
                ]) . ')';
            $this->db->setQuery($sql)->execute();

            $this->audit('otp_issued', $userId, $phoneHash, $ipHash, 'created', ['purpose' => $purpose], $nowSql);
            $this->db->transactionCommit();

            return [
                'status' => 'created',
                'challenge_id' => $challengeId,
                'code' => $code,
                'expires_at' => $expiresAt,
            ];
        } catch (Throwable $e) {
            $this->db->transactionRollback();
            throw new RuntimeException('Unable to create OTP challenge.', 0, $e);
        }
    }

    /**
     * Verify and consume a challenge exactly once.
     *
     * @return array{status:string,remaining_attempts?:int}
     */
    public function recordDispatchResult(string $challengeId, int $userId, string $status): array
    {
        $allowed = [HuaweiSmsResult::ACCEPTED, HuaweiSmsResult::REJECTED, HuaweiSmsResult::UNKNOWN, HuaweiSmsResult::DISABLED];
        if ($userId < 1 || !in_array($status, $allowed, true)) {
            return ['status' => 'invalid'];
        }

        $this->db->transactionStart();
        try {
            $query = 'SELECT phone_hash, ip_hash, dispatch_status, consumed_at FROM '
                . $this->table(self::CHALLENGE_TABLE)
                . ' WHERE id = ' . $this->db->quote($challengeId)
                . ' AND user_id = ' . $userId . ' FOR UPDATE';
            $row = $this->db->setQuery($query)->loadAssoc();
            if (!is_array($row) || $row['dispatch_status'] !== 'pending' || $row['consumed_at'] !== null) {
                $this->db->transactionCommit();
                return ['status' => 'invalid'];
            }

            $nowSql = gmdate('Y-m-d H:i:s');
            $terminal = in_array($status, [HuaweiSmsResult::REJECTED, HuaweiSmsResult::DISABLED], true);
            $update = 'UPDATE ' . $this->table(self::CHALLENGE_TABLE)
                . ' SET dispatch_status = ' . $this->db->quote($status)
                . ($terminal ? ', consumed_at = ' . $this->db->quote($nowSql) : '')
                . ' WHERE id = ' . $this->db->quote($challengeId);
            $this->db->setQuery($update)->execute();

            $this->audit(
                'otp_dispatch_' . $status,
                $userId,
                (string) $row['phone_hash'],
                (string) $row['ip_hash'],
                $status,
                [],
                $nowSql
            );
            $this->db->transactionCommit();

            return ['status' => $status];
        } catch (Throwable $e) {
            $this->db->transactionRollback();
            throw new RuntimeException('Unable to record OTP dispatch result.', 0, $e);
        }
    }

    public function verify(string $challengeId, int $userId, string $code, string $purpose): array
    {
        return $this->verifyInternal($challengeId, $userId, $code, $purpose, null);
    }

    public function verifyAndRegisterPhone(
        string $challengeId,
        int $userId,
        string $code,
        string $phone
    ): array {
        $normalizedPhone = HuaweiSmsTransport::normalizePhone($phone);
        return $this->verifyInternal($challengeId, $userId, $code, 'phone_verify', $normalizedPhone);
    }

    /**
     * Verification and phone insertion share one DB transaction. A successful
     * OTP is consumed only if the verified phone can also be committed.
     *
     * @return array{status:string,remaining_attempts?:int,phone_id?:int}
     */
    private function verifyInternal(
        string $challengeId,
        int $userId,
        string $code,
        string $purpose,
        ?string $phoneToRegister
    ): array {
        if ($userId < 1 || !in_array($purpose, self::PURPOSES, true)
            || !preg_match('/^[0-9]{6}$/D', $code)) {
            return ['status' => 'invalid'];
        }

        $this->db->transactionStart();
        try {
            $sql = 'SELECT id, user_id, phone_hash, ip_hash, purpose, code_hash, dispatch_status, attempts, max_attempts,'
                . ' expires_at, consumed_at, locked_until FROM ' . $this->table(self::CHALLENGE_TABLE)
                . ' WHERE id = ' . $this->db->quote($challengeId) . ' FOR UPDATE';
            $row = $this->db->setQuery($sql)->loadAssoc();

            if (!is_array($row)
                || (int) $row['user_id'] !== $userId
                || !hash_equals((string) $row['purpose'], $purpose)) {
                $this->db->transactionCommit();
                return ['status' => 'invalid'];
            }

            if (!in_array((string) $row['dispatch_status'], [HuaweiSmsResult::ACCEPTED, HuaweiSmsResult::UNKNOWN], true)) {
                $this->db->transactionCommit();
                return ['status' => 'dispatch_not_accepted'];
            }

            $now = time();
            $nowSql = gmdate('Y-m-d H:i:s', $now);
            $lockedUntil = $row['locked_until'] === null ? 0 : self::parseUtc((string) $row['locked_until']);
            $accountHash = hash('sha256', "moysrv-sms:account\0" . $userId);
            $persistentBlock = max(
                $this->getBlock('phone', (string) $row['phone_hash']),
                $this->getBlock('ip', (string) $row['ip_hash']),
                $this->getBlock('account', $accountHash)
            );
            if ($lockedUntil > $now || $persistentBlock > $now) {
                $this->db->transactionCommit();
                return ['status' => 'locked'];
            }

            if ($row['consumed_at'] !== null) {
                $this->db->transactionCommit();
                return ['status' => 'consumed'];
            }

            $expiresAt = self::parseUtc((string) $row['expires_at']);
            if ($expiresAt === 0 || OtpPolicy::isExpired($expiresAt, $now)) {
                $this->db->transactionCommit();
                return ['status' => 'expired'];
            }

            if (!$this->crypto->verifyOtp($code, $purpose, $userId, (string) $row['code_hash'])) {
                $attempts = (int) $row['attempts'];
                $policy = OtpPolicy::normalizeLimits($this->limits);
                $policy['max_attempts'] = max(1, (int) $row['max_attempts']);
                $failure = OtpPolicy::afterFailedAttempt($attempts, $policy, $now);
                $newLock = $failure['blocked_until'] > 0
                    ? gmdate('Y-m-d H:i:s', $failure['blocked_until'])
                    : null;
                $update = 'UPDATE ' . $this->table(self::CHALLENGE_TABLE)
                    . ' SET attempts = ' . $failure['attempts']
                    . ', locked_until = ' . ($newLock === null ? 'NULL' : $this->db->quote($newLock))
                    . ', consumed_at = ' . ($newLock === null ? 'consumed_at' : $this->db->quote($nowSql))
                    . ' WHERE id = ' . $this->db->quote($challengeId);
                $this->db->setQuery($update)->execute();

                if ($failure['blocked_until'] > 0) {
                    $this->persistBlock('phone', (string) $row['phone_hash'], $failure['blocked_until'], $nowSql);
                    $this->persistBlock('ip', (string) $row['ip_hash'], $failure['blocked_until'], $nowSql);
                    $this->persistBlock('account', $accountHash, $failure['blocked_until'], $nowSql);
                }

                $this->audit('otp_verify_failed', $userId, (string) $row['phone_hash'], (string) $row['ip_hash'], 'failure', ['attempts' => $failure['attempts']], $nowSql);
                $this->db->transactionCommit();

                return [
                    'status' => $failure['blocked_until'] > 0 ? 'locked' : 'wrong_code',
                    'remaining_attempts' => max(0, (int) $row['max_attempts'] - $failure['attempts']),
                ];
            }

            $phoneId = null;
            if ($phoneToRegister !== null) {
                $phoneHash = $this->crypto->phoneHash($phoneToRegister);
                if (!hash_equals((string) $row['phone_hash'], $phoneHash)) {
                    $this->db->transactionCommit();
                    return ['status' => 'phone_mismatch'];
                }

                $phonesTable = $this->table('#__moysrv_sms_phones');
                // Serialize phone additions for the same Joomla account, including
                // the first phone when the registry has no rows yet.
                $usersTable = $this->table('#__users');
                $this->db->setQuery(
                    'SELECT id FROM ' . $usersTable . ' WHERE id = ' . $userId . ' FOR UPDATE'
                )->loadResult();
                $countSql = 'SELECT COUNT(*) FROM ' . $phonesTable
                    . ' WHERE user_id = ' . $userId . ' AND verified_at IS NOT NULL';
                $phoneCount = (int) $this->db->setQuery($countSql)->loadResult();
                if ($phoneCount >= 5) {
                    // The OTP has already been proven valid. Consume it even
                    // though the account cannot accept another phone number.
                    $consume = 'UPDATE ' . $this->table(self::CHALLENGE_TABLE)
                        . ' SET consumed_at = ' . $this->db->quote($nowSql)
                        . ' WHERE id = ' . $this->db->quote($challengeId) . ' AND consumed_at IS NULL';
                    $this->db->setQuery($consume)->execute();
                    $this->audit(
                        'phone_limit_reached',
                        $userId,
                        (string) $row['phone_hash'],
                        (string) $row['ip_hash'],
                        'limit_reached',
                        ['limit' => 5],
                        $nowSql
                    );
                    $this->db->transactionCommit();
                    return ['status' => 'phone_limit'];
                }

                $existingSql = 'SELECT user_id FROM ' . $phonesTable
                    . ' WHERE phone_hash = ' . $this->db->quote($phoneHash) . ' LIMIT 1 FOR UPDATE';
                $existingUser = $this->db->setQuery($existingSql)->loadResult();
                if ($existingUser !== null && $existingUser !== false) {
                    $update = 'UPDATE ' . $this->table(self::CHALLENGE_TABLE)
                        . ' SET consumed_at = ' . $this->db->quote($nowSql)
                        . ' WHERE id = ' . $this->db->quote($challengeId) . ' AND consumed_at IS NULL';
                    $this->db->setQuery($update)->execute();
                    $sameAccount = (int) $existingUser === $userId;
                    $this->audit(
                        $sameAccount ? 'phone_already_registered' : 'phone_registration_conflict',
                        $userId,
                        (string) $row['phone_hash'],
                        (string) $row['ip_hash'],
                        $sameAccount ? 'already_registered' : 'unavailable',
                        [],
                        $nowSql
                    );
                    $this->db->transactionCommit();
                    return ['status' => $sameAccount ? 'already_registered' : 'phone_unavailable'];
                }

                $primary = $phoneCount === 0 ? 1 : 0;
                $insert = 'INSERT INTO ' . $phonesTable
                    . ' (user_id, phone_ciphertext, phone_hash, is_primary, verified_at, created_at, updated_at) VALUES ('
                    . $userId . ', '
                    . $this->db->quote($this->crypto->encryptPhone($phoneToRegister)) . ', '
                    . $this->db->quote($phoneHash) . ', '
                    . $primary . ', '
                    . $this->db->quote($nowSql) . ', '
                    . $this->db->quote($nowSql) . ', '
                    . $this->db->quote($nowSql) . ')';
                $this->db->setQuery($insert)->execute();
                $phoneId = (int) $this->db->insertid();
            }

            $update = 'UPDATE ' . $this->table(self::CHALLENGE_TABLE)
                . ' SET consumed_at = ' . $this->db->quote($nowSql)
                . ' WHERE id = ' . $this->db->quote($challengeId) . ' AND consumed_at IS NULL';
            $this->db->setQuery($update)->execute();

            $this->audit(
                $phoneToRegister === null ? 'otp_verified' : 'phone_verified',
                $userId,
                (string) $row['phone_hash'],
                (string) $row['ip_hash'],
                'success',
                ['purpose' => $purpose],
                $nowSql
            );
            $this->db->transactionCommit();

            return $phoneId === null
                ? ['status' => 'verified']
                : ['status' => 'verified', 'phone_id' => $phoneId];
        } catch (Throwable $e) {
            $this->db->transactionRollback();
            throw new RuntimeException('Unable to verify OTP challenge.', 0, $e);
        }
    }

    private function incrementCounter(string $scope, string $hash, string $windowStart, string $now): int
    {
        $table = $this->table(self::LIMIT_TABLE);
        $sql = 'INSERT INTO ' . $table
            . ' (scope_type, scope_hash, window_started_at, hit_count, blocked_until, updated_at) VALUES ('
            . $this->db->quote($scope) . ', '
            . $this->db->quote($hash) . ', '
            . $this->db->quote($windowStart) . ', 1, NULL, '
            . $this->db->quote($now) . ') ON DUPLICATE KEY UPDATE hit_count = hit_count + 1, updated_at = VALUES(updated_at)';
        $this->db->setQuery($sql)->execute();

        $since = $scope === 'account' || $scope === 'global'
            ? gmdate('Y-m-d 00:00:00', time())
            : gmdate('Y-m-d H:00:00', time());
        $query = 'SELECT COALESCE(SUM(hit_count), 0) FROM ' . $table
            . ' WHERE scope_type = ' . $this->db->quote($scope)
            . ' AND scope_hash = ' . $this->db->quote($hash)
            . ' AND window_started_at >= ' . $this->db->quote($since);
        return (int) $this->db->setQuery($query)->loadResult();
    }

    private function getBlock(string $scope, string $hash): int
    {
        $query = 'SELECT MAX(blocked_until) FROM ' . $this->table(self::LIMIT_TABLE)
            . ' WHERE scope_type = ' . $this->db->quote($scope)
            . ' AND scope_hash = ' . $this->db->quote($hash);
        $value = $this->db->setQuery($query)->loadResult();

        return is_string($value) && $value !== '' ? self::parseUtc($value) : 0;
    }

    private function persistBlock(string $scope, string $hash, int $until, string $now): void
    {
        $window = in_array($scope, ['account'], true)
            ? gmdate('Y-m-d 00:00:00', time())
            : gmdate('Y-m-d H:00:00', time());
        $sql = 'INSERT INTO ' . $this->table(self::LIMIT_TABLE)
            . ' (scope_type, scope_hash, window_started_at, hit_count, blocked_until, updated_at) VALUES ('
            . $this->db->quote($scope) . ', '
            . $this->db->quote($hash) . ', '
            . $this->db->quote($window) . ', 0, '
            . $this->db->quote(gmdate('Y-m-d H:i:s', $until)) . ', '
            . $this->db->quote($now) . ') ON DUPLICATE KEY UPDATE blocked_until = VALUES(blocked_until), updated_at = VALUES(updated_at)';
        $this->db->setQuery($sql)->execute();
    }

    private function getLastSentAt(string $phoneHash, string $purpose): int
    {
        $query = 'SELECT MAX(created_at) FROM ' . $this->table(self::CHALLENGE_TABLE)
            . ' WHERE phone_hash = ' . $this->db->quote($phoneHash)
            . ' AND purpose = ' . $this->db->quote($purpose);
        $value = $this->db->setQuery($query)->loadResult();

        return is_string($value) && $value !== '' ? self::parseUtc($value) : 0;
    }

    private function audit(
        string $event,
        int $userId,
        string $phoneHash,
        string $ipHash,
        string $result,
        array $details,
        string $createdAt
    ): void {
        $json = json_encode($details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $sql = 'INSERT INTO ' . $this->table(self::AUDIT_TABLE)
            . ' (event_type, user_id, phone_hash, ip_hash, result, details_json, created_at) VALUES ('
            . $this->db->quote($event) . ', '
            . $userId . ', '
            . $this->db->quote($phoneHash) . ', '
            . $this->db->quote($ipHash) . ', '
            . $this->db->quote($result) . ', '
            . $this->db->quote($json) . ', '
            . $this->db->quote($createdAt) . ')';
        $this->db->setQuery($sql)->execute();
    }

    private function table(string $name): string
    {
        return $this->db->quoteName($this->db->replacePrefix($name));
    }

    private static function parseUtc(string $value): int
    {
        $date = \DateTimeImmutable::createFromFormat(
            '!Y-m-d H:i:s',
            $value,
            new \DateTimeZone('UTC')
        );

        return $date === false ? 0 : $date->getTimestamp();
    }

    private static function uuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);

        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-'
            . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }
}

