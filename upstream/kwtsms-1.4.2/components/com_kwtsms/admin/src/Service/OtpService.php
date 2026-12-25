<?php
/**
 * FILE:      src/com_kwtsms/admin/src/Service/OtpService.php
 * AUTHOR:    kwtSMS integration
 * WHAT:      Issues and verifies SMS codes and enforces the send limits. Stores one row per code in
 *            #__kwtsms_otp: hashed code, expiry, wrong tries, lockout. Rules come from OtpPolicy.
 * WHY:       SMS login codes (and any later code flow) must be hashed, expire, work once, and be limited
 *            per phone and per IP so nobody can drain the SMS balance or guess a code.
 * USAGE:     $otp = OtpService::fromSettings($settings, $db, $secret);
 *            $r = $otp->issue('login', $userId, $normalizedPhone, $ip);   // ['ok' => true, 'code' => '123456', ...]
 *            $v = $otp->verify('login', $userId, $normalizedPhone, $submitted); // 'ok' | 'invalid' | 'expired' | 'locked' | 'none'
 * DEPENDS:   OtpPolicy, SettingsService, table #__kwtsms_otp (install SQL and sql/updates/mysql/1.4.0.sql).
 *
 * @package     kwtSMS for Joomla
 * @copyright   Copyright (C) 2025 kwtSMS. All rights reserved.
 * @license     GNU General Public License version 2 or later; see LICENSE
 */

namespace KwtSMS\Component\Kwtsms\Administrator\Service;

defined('_JEXEC') or die;

use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

final class OtpService
{
    private const TABLE = '#__kwtsms_otp';

    private const ORDER_SMS_PER_DAY = 20;

    private const ORDER_REPEAT_SECONDS = 600;

    /**
     * @param array<string, int> $limits from OtpPolicy::normalizeLimits()
     */
    public function __construct(
        private readonly DatabaseInterface $db,
        private readonly string $secret,
        private readonly array $limits
    ) {
    }

    public static function fromSettings(SettingsService $settings, DatabaseInterface $db, string $secret): self
    {
        $raw = [];

        foreach (array_keys(OtpPolicy::DEFAULTS) as $key) {
            $raw[$key] = $settings->get('otp_' . $key, null);
        }

        return new self($db, $secret, OtpPolicy::normalizeLimits($raw));
    }

    public function limits(): array
    {
        return $this->limits;
    }

    /**
     * Check the limits and, when allowed, create a new code row (older unused codes for the same
     * user, purpose and phone are retired).
     *
     * @return array{ok: bool, code?: string, id?: int, minutes?: int, error?: string, wait?: int}
     */
    public function issue(string $purpose, int $userId, string $phone, string $ip, ?int $now = null): array
    {
        $now       = $now ?? time();
        $phoneHash = OtpPolicy::hashPhone($phone, $this->secret);

        $state  = $this->sendState($phoneHash, $ip, $now, $userId);

        // Login codes go to the number already confirmed on the account and need the password first: the daily
        // user and site caps would only lock real users out, so they apply to setup codes and notices.
        if ($purpose === 'login') {
            $state['user_count'] = 0;
            $state['site_count'] = 0;
        }

        $reason = OtpPolicy::checkSend($state, $this->limits, $now);

        if ($reason !== null) {
            return [
                'ok'    => false,
                'error' => $reason,
                'wait'  => $reason === OtpPolicy::ERR_WAIT ? OtpPolicy::waitSeconds($state['last_send'], $this->limits, $now) : 0,
            ];
        }

        $this->retire($purpose, $userId, $phoneHash);

        $code      = OtpPolicy::generateCode();
        $codeHash  = OtpPolicy::hashCode($code, $purpose . ':' . $userId, $this->secret);
        $expires   = gmdate('Y-m-d H:i:s', $now + $this->limits['expiry_minutes'] * 60);
        $created   = gmdate('Y-m-d H:i:s', $now);
        $ip        = substr($ip, 0, 45);
        $zero      = 0;
        $table     = $this->db->quoteName(self::TABLE);

        $query = $this->db->getQuery(true)
            ->insert($table)
            ->columns($this->db->quoteName(['purpose', 'user_id', 'phone_hash', 'ip', 'code_hash', 'expires', 'tries', 'used', 'created']))
            ->values(':purpose, :uid, :phash, :ip, :chash, :expires, :tries, :used, :created')
            ->bind(':purpose', $purpose, ParameterType::STRING)
            ->bind(':uid', $userId, ParameterType::INTEGER)
            ->bind(':phash', $phoneHash, ParameterType::STRING)
            ->bind(':ip', $ip, ParameterType::STRING)
            ->bind(':chash', $codeHash, ParameterType::STRING)
            ->bind(':expires', $expires, ParameterType::STRING)
            ->bind(':tries', $zero, ParameterType::INTEGER)
            ->bind(':used', $zero, ParameterType::INTEGER)
            ->bind(':created', $created, ParameterType::STRING);
        $this->db->setQuery($query)->execute();

        $this->purgeOld($now);

        return ['ok' => true, 'code' => $code, 'id' => (int) $this->db->insertid(), 'minutes' => $this->limits['expiry_minutes']];
    }

    /**
     * rate gate for SMS that carry no code (welcome SMS, new-user admin alert): the same phone, IP, user and
     * site caps as codes, and a used row so the attempt counts. A bot signing up in a loop with a victim's number
     * no longer sends without limit. $phone '' skips the phone cap (admin alerts)
     */
    public function allowNotice(string $purpose, int $userId, string $phone, string $ip, ?int $now = null): bool
    {
        $now       = $now ?? time();
        $phoneHash = $phone !== '' ? OtpPolicy::hashPhone($phone, $this->secret) : '';
        $state     = $this->sendState($phoneHash, $ip, $now, $userId);
        $state['locked_until'] = 0;
        $state['last_send']    = 0;

        if ($phoneHash === '') {
            $state['phone_count'] = 0;
        }

        if (OtpPolicy::checkSend($state, $this->limits, $now) !== null) {
            return false;
        }

        $created = gmdate('Y-m-d H:i:s', $now);
        $ip      = substr($ip, 0, 45);
        $empty   = '';
        $zero    = 0;
        $one     = 1;
        $query   = $this->db->getQuery(true)
            ->insert($this->db->quoteName(self::TABLE))
            ->columns($this->db->quoteName(['purpose', 'user_id', 'phone_hash', 'ip', 'code_hash', 'expires', 'tries', 'used', 'created']))
            ->values(':purpose, :uid, :phash, :ip, :chash, :expires, :tries, :used, :created')
            ->bind(':purpose', $purpose, ParameterType::STRING)
            ->bind(':uid', $userId, ParameterType::INTEGER)
            ->bind(':phash', $phoneHash, ParameterType::STRING)
            ->bind(':ip', $ip, ParameterType::STRING)
            ->bind(':chash', $empty, ParameterType::STRING)
            ->bind(':expires', $created, ParameterType::STRING)
            ->bind(':tries', $zero, ParameterType::INTEGER)
            ->bind(':used', $one, ParameterType::INTEGER)
            ->bind(':created', $created, ParameterType::STRING);
        $this->db->setQuery($query)->execute();
        $this->purgeOld($now);

        return true;
    }

    /**
     * True once per order and event, and at most $perDay times a day for one phone. The lock makes two
     * parallel payment callbacks for the same order count as one. Order SMS never use up the code limits: the phone
     * hash is a different one and the row carries no IP address.
     */
    public function claimOrderSms(int $orderId, string $event, string $phone, int $perDay = self::ORDER_SMS_PER_DAY, ?int $now = null): bool
    {
        $now       = $now ?? time();
        $phoneHash = OtpPolicy::hashPhone('order:' . $phone, $this->secret);
        $lock      = $this->db->quote('kwtsms_' . substr($phoneHash, 0, 40));

        if ((int) $this->db->setQuery('SELECT GET_LOCK(' . $lock . ', 3)')->loadResult() !== 1) {
            return false;
        }

        try {
            $query = $this->db->getQuery(true)
                ->select($this->db->quoteName(['user_id', 'code_hash', 'created']))
                ->from($this->db->quoteName(self::TABLE))
                ->where($this->db->quoteName('phone_hash') . ' = ' . $this->db->quote($phoneHash))
                ->where($this->db->quoteName('created') . ' >= ' . $this->db->quote(gmdate('Y-m-d H:i:s', $now - 86400)));
            $rows  = $this->db->setQuery($query)->loadAssocList() ?: [];

            if (\count($rows) >= $perDay) {
                return false;
            }

            foreach ($rows as $row) {
                if ((int) $row['user_id'] === $orderId && $row['code_hash'] === $event && self::toTime((string) $row['created']) > $now - self::ORDER_REPEAT_SECONDS) {
                    return false;
                }
            }

            $row = (object) [
                'purpose'    => 'order',
                'user_id'    => $orderId,
                'phone_hash' => $phoneHash,
                'code_hash'  => $event,
                'expires'    => gmdate('Y-m-d H:i:s', $now),
                'used'       => 1,
                'created'    => gmdate('Y-m-d H:i:s', $now),
            ];
            $this->db->insertObject(self::TABLE, $row);
        } finally {
            $this->db->setQuery('SELECT RELEASE_LOCK(' . $lock . ')')->loadResult();
        }

        $this->purgeOld($now);

        return true;
    }

    /**
     * Kill a code row (used, or the SMS could not be sent). The row stays in the table so the hourly
     * counters still count the attempt.
     */
    public function discard(int $id): bool
    {
        // "AND used = 0" + affected rows: of two parallel requests only one consumes the code
        $query = $this->db->getQuery(true)
            ->update($this->db->quoteName(self::TABLE))
            ->set($this->db->quoteName('used') . ' = 1')
            ->where($this->db->quoteName('id') . ' = :id')
            ->where($this->db->quoteName('used') . ' = 0')
            ->bind(':id', $id, ParameterType::INTEGER);
        $this->db->setQuery($query)->execute();

        return $this->db->getAffectedRows() === 1;
    }

    /**
     * Verify a submitted code. Single use: a correct code is consumed. A wrong code counts a try; at the
     * maximum the code is killed and the phone is locked.
     *
     * @return string 'ok' | 'invalid' | 'expired' | 'locked' | 'none'
     */
    public function verify(string $purpose, int $userId, string $phone, string $submitted, ?int $now = null): string
    {
        $now       = $now ?? time();
        $phoneHash = OtpPolicy::hashPhone($phone, $this->secret);

        if ($this->lockedUntil($phoneHash, $now) > $now) {
            return 'locked';
        }

        $query = $this->db->getQuery(true)
            ->select($this->db->quoteName(['id', 'code_hash', 'expires', 'tries']))
            ->from($this->db->quoteName(self::TABLE))
            ->where($this->db->quoteName('purpose') . ' = :purpose')
            ->where($this->db->quoteName('user_id') . ' = :uid')
            ->where($this->db->quoteName('phone_hash') . ' = :phash')
            ->where($this->db->quoteName('used') . ' = 0')
            ->order($this->db->quoteName('id') . ' DESC')
            ->bind(':purpose', $purpose, ParameterType::STRING)
            ->bind(':uid', $userId, ParameterType::INTEGER)
            ->bind(':phash', $phoneHash, ParameterType::STRING);
        $row = $this->db->setQuery($query, 0, 1)->loadAssoc();

        if (!$row) {
            return 'none';
        }

        $id = (int) $row['id'];

        if (OtpPolicy::isExpired(self::toTime((string) $row['expires']), $now)) {
            $this->discard($id);

            return 'expired';
        }

        if (OtpPolicy::verifyCode($submitted, (string) $row['code_hash'], $purpose . ':' . $userId, $this->secret)) {
            return $this->discard($id) ? 'ok' : 'none';
        }

        return $this->recordWrongTry($id, $now);
    }

    /**
     * @return array{locked_until: int, last_send: int, phone_count: int, ip_count: int}
     */
    private function sendState(string $phoneHash, string $ip, int $now, int $userId = 0): array
    {
        $since = gmdate('Y-m-d H:i:s', $now - 3600);
        $ip    = substr($ip, 0, 45);
        $t     = $this->db->quoteName(self::TABLE);

        $q = $this->db->getQuery(true)
            ->select('COUNT(*)')
            ->from($t)
            ->where($this->db->quoteName('phone_hash') . ' = :phash')
            ->where($this->db->quoteName('created') . ' >= :since')
            ->bind(':phash', $phoneHash, ParameterType::STRING)
            ->bind(':since', $since, ParameterType::STRING);
        $phoneCount = (int) $this->db->setQuery($q)->loadResult();

        $q = $this->db->getQuery(true)
            ->select('COUNT(*)')
            ->from($t)
            ->where($this->db->quoteName('ip') . ' = :ip')
            ->where($this->db->quoteName('created') . ' >= :since')
            ->bind(':ip', $ip, ParameterType::STRING)
            ->bind(':since', $since, ParameterType::STRING);
        $ipCount = (int) $this->db->setQuery($q)->loadResult();

        $q = $this->db->getQuery(true)
            ->select('MAX(' . $this->db->quoteName('created') . ')')
            ->from($t)
            ->where($this->db->quoteName('phone_hash') . ' = :phash')
            // a used code does not hold back the next one (MFA setup, then login right away
            // got "wait 60 s" for a code it never received). The hourly phone and IP limits still apply
            ->where($this->db->quoteName('used') . ' = 0')
            ->bind(':phash', $phoneHash, ParameterType::STRING);
        $last = (string) $this->db->setQuery($q)->loadResult();

        // 24 h counts per user and for the whole site
        $day = gmdate('Y-m-d H:i:s', $now - 86400);
        $q   = $this->db->getQuery(true)
            ->select('COUNT(*)')
            ->from($t)
            ->where($this->db->quoteName('created') . ' >= :day')
            ->where($this->db->quoteName('purpose') . ' NOT IN (' . $this->db->quote('login') . ', ' . $this->db->quote('order') . ')')
            ->bind(':day', $day, ParameterType::STRING);
        $siteCount = (int) $this->db->setQuery($q)->loadResult();
        $userCount = 0;

        if ($userId > 0) {
            $q = $this->db->getQuery(true)
                ->select('COUNT(*)')
                ->from($t)
                ->where($this->db->quoteName('user_id') . ' = :uid')
                ->where($this->db->quoteName('created') . ' >= :day')
                ->where($this->db->quoteName('purpose') . ' NOT IN (' . $this->db->quote('login') . ', ' . $this->db->quote('order') . ')')
                ->bind(':uid', $userId, ParameterType::INTEGER)
                ->bind(':day', $day, ParameterType::STRING);
            $userCount = (int) $this->db->setQuery($q)->loadResult();
        }

        return [
            'locked_until' => $this->lockedUntil($phoneHash, $now),
            'last_send'    => $last !== '' ? self::toTime($last) : 0,
            'phone_count'  => $phoneCount,
            'ip_count'     => $ipCount,
            'user_count'   => $userCount,
            'site_count'   => $siteCount,
        ];
    }

    private function lockedUntil(string $phoneHash, int $now): int
    {
        $nowSql = gmdate('Y-m-d H:i:s', $now);
        $q      = $this->db->getQuery(true)
            ->select('MAX(' . $this->db->quoteName('locked_until') . ')')
            ->from($this->db->quoteName(self::TABLE))
            ->where($this->db->quoteName('phone_hash') . ' = :phash')
            ->where($this->db->quoteName('locked_until') . ' > :now')
            ->bind(':phash', $phoneHash, ParameterType::STRING)
            ->bind(':now', $nowSql, ParameterType::STRING);
        $value = (string) $this->db->setQuery($q)->loadResult();

        return $value !== '' ? self::toTime($value) : 0;
    }

    private function retire(string $purpose, int $userId, string $phoneHash): void
    {
        $q = $this->db->getQuery(true)
            ->update($this->db->quoteName(self::TABLE))
            ->set($this->db->quoteName('used') . ' = 1')
            ->where($this->db->quoteName('purpose') . ' = :purpose')
            ->where($this->db->quoteName('user_id') . ' = :uid')
            ->where($this->db->quoteName('phone_hash') . ' = :phash')
            ->where($this->db->quoteName('used') . ' = 0')
            ->bind(':purpose', $purpose, ParameterType::STRING)
            ->bind(':uid', $userId, ParameterType::INTEGER)
            ->bind(':phash', $phoneHash, ParameterType::STRING);
        $this->db->setQuery($q)->execute();
    }

    /**
     * one wrong try, counted in the database (tries = tries + 1) so parallel guesses each count; at the
     * maximum the code dies and the phone locks
     *
     * @return string 'invalid' | 'locked' | 'none'
     */
    private function recordWrongTry(int $id, int $now): string
    {
        $t = $this->db->quoteName(self::TABLE);
        $q = $this->db->getQuery(true)
            ->update($t)
            ->set($this->db->quoteName('tries') . ' = ' . $this->db->quoteName('tries') . ' + 1')
            ->where($this->db->quoteName('id') . ' = :id')
            ->where($this->db->quoteName('used') . ' = 0')
            ->bind(':id', $id, ParameterType::INTEGER);
        $this->db->setQuery($q)->execute();

        if ($this->db->getAffectedRows() !== 1) {
            return 'none';
        }

        $q = $this->db->getQuery(true)
            ->select($this->db->quoteName('tries'))
            ->from($t)
            ->where($this->db->quoteName('id') . ' = :id')
            ->bind(':id', $id, ParameterType::INTEGER);
        $tries = (int) $this->db->setQuery($q)->loadResult();

        if ($tries < $this->limits['max_tries']) {
            return 'invalid';
        }

        $lock = gmdate('Y-m-d H:i:s', $now + $this->limits['lockout_minutes'] * 60);
        $q    = $this->db->getQuery(true)
            ->update($t)
            ->set($this->db->quoteName('locked_until') . ' = :lock')
            ->set($this->db->quoteName('used') . ' = 1')
            ->where($this->db->quoteName('id') . ' = :id')
            ->bind(':lock', $lock, ParameterType::STRING)
            ->bind(':id', $id, ParameterType::INTEGER);
        $this->db->setQuery($q)->execute();

        return 'locked';
    }

    /**
     * Housekeeping: drop rows older than two days (about one call in twenty). The hourly counters need one hour only.
     */
    private function purgeOld(int $now): void
    {
        if (random_int(1, 20) !== 1) {
            return;
        }

        $before = gmdate('Y-m-d H:i:s', $now - 2 * 86400);
        $q      = $this->db->getQuery(true)
            ->delete($this->db->quoteName(self::TABLE))
            ->where($this->db->quoteName('created') . ' < :before')
            ->bind(':before', $before, ParameterType::STRING);
        $this->db->setQuery($q)->execute();
    }

    private static function toTime(string $sqlUtc): int
    {
        return (int) strtotime($sqlUtc . ' UTC');
    }
}
