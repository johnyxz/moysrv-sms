<?php
/**
 * Own-account verified phone registry operations.
 * SPDX-License-Identifier: GPL-2.0-or-later
 */
declare(strict_types=1);

namespace MOYSRV\Sms\Security;

\defined('_JEXEC') or die;

use Joomla\Database\DatabaseInterface;
use RuntimeException;
use Throwable;

final class PhoneRegistryService
{
    public function __construct(private readonly DatabaseInterface $db)
    {
    }

    public function setPrimary(int $userId, int $phoneId): array
    {
        if ($userId < 1 || $phoneId < 1) {
            return ['status' => 'invalid'];
        }

        $this->db->transactionStart();
        try {
            $this->lockUser($userId);
            $row = $this->findPhone($userId, $phoneId);
            if ($row === null) {
                $this->db->transactionCommit();
                return ['status' => 'not_found'];
            }

            $table = $this->table('#__moysrv_sms_phones');
            $now = $this->db->quote(gmdate('Y-m-d H:i:s'));
            $this->db->setQuery(
                'UPDATE ' . $table . ' SET is_primary = 0, updated_at = ' . $now
                . ' WHERE user_id = ' . $userId . ' AND verified_at IS NOT NULL'
            )->execute();
            $this->db->setQuery(
                'UPDATE ' . $table . ' SET is_primary = 1, updated_at = ' . $now
                . ' WHERE id = ' . $phoneId . ' AND user_id = ' . $userId
            )->execute();

            $this->audit('phone_primary_changed', $userId, (string) $row['phone_hash'], 'success', $phoneId);
            $this->db->transactionCommit();

            return ['status' => 'updated'];
        } catch (Throwable $e) {
            $this->db->transactionRollback();
            throw new RuntimeException('Unable to change primary phone.', 0, $e);
        }
    }

    public function remove(int $userId, int $phoneId): array
    {
        if ($userId < 1 || $phoneId < 1) {
            return ['status' => 'invalid'];
        }

        $this->db->transactionStart();
        try {
            $this->lockUser($userId);
            $row = $this->findPhone($userId, $phoneId);
            if ($row === null) {
                $this->db->transactionCommit();
                return ['status' => 'not_found'];
            }

            $table = $this->table('#__moysrv_sms_phones');
            $count = (int) $this->db->setQuery(
                'SELECT COUNT(*) FROM ' . $table
                . ' WHERE user_id = ' . $userId . ' AND verified_at IS NOT NULL'
            )->loadResult();

            if ($count <= 1) {
                $this->db->transactionCommit();
                return ['status' => 'last_phone'];
            }

            $this->db->setQuery(
                'DELETE FROM ' . $table . ' WHERE id = ' . $phoneId . ' AND user_id = ' . $userId
            )->execute();

            if ((int) $row['is_primary'] === 1) {
                $next = $this->db->setQuery(
                    'SELECT id FROM ' . $table . ' WHERE user_id = ' . $userId
                    . ' AND verified_at IS NOT NULL ORDER BY verified_at ASC, id ASC LIMIT 1 FOR UPDATE'
                )->loadResult();

                if ($next !== null && $next !== false) {
                    $this->db->setQuery(
                        'UPDATE ' . $table . ' SET is_primary = 1, updated_at = '
                        . $this->db->quote(gmdate('Y-m-d H:i:s'))
                        . ' WHERE id = ' . (int) $next . ' AND user_id = ' . $userId
                    )->execute();
                }
            }

            $this->audit('phone_removed', $userId, (string) $row['phone_hash'], 'success', $phoneId);
            $this->db->transactionCommit();

            return ['status' => 'removed'];
        } catch (Throwable $e) {
            $this->db->transactionRollback();
            throw new RuntimeException('Unable to remove verified phone.', 0, $e);
        }
    }

    private function lockUser(int $userId): void
    {
        $this->db->setQuery(
            'SELECT id FROM ' . $this->table('#__users')
            . ' WHERE id = ' . $userId . ' FOR UPDATE'
        )->loadResult();
    }

    private function findPhone(int $userId, int $phoneId): ?array
    {
        $row = $this->db->setQuery(
            'SELECT id, phone_hash, is_primary FROM ' . $this->table('#__moysrv_sms_phones')
            . ' WHERE id = ' . $phoneId . ' AND user_id = ' . $userId
            . ' AND verified_at IS NOT NULL LIMIT 1 FOR UPDATE'
        )->loadAssoc();

        return is_array($row) ? $row : null;
    }

    private function audit(string $event, int $userId, string $phoneHash, string $result, int $phoneId): void
    {
        $details = json_encode(['phone_id' => $phoneId], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $this->db->setQuery(
            'INSERT INTO ' . $this->table('#__moysrv_sms_audit')
            . ' (event_type, user_id, phone_hash, ip_hash, result, details_json, created_at) VALUES ('
            . $this->db->quote($event) . ', ' . $userId . ', '
            . $this->db->quote($phoneHash) . ', NULL, '
            . $this->db->quote($result) . ', '
            . $this->db->quote($details) . ', '
            . $this->db->quote(gmdate('Y-m-d H:i:s')) . ')'
        )->execute();
    }

    private function table(string $name): string
    {
        return $this->db->quoteName($this->db->replacePrefix($name));
    }
}
