<?php
/**
 * Read-only administrator phone registry.
 *
 * SPDX-License-Identifier: GPL-2.0-or-later
 */
declare(strict_types=1);

namespace MOYSRV\Sms\Administrator\Service;

use Joomla\Database\DatabaseInterface;
use MOYSRV\Sms\Security\PhoneCrypto;
use Throwable;

final class PhoneRegistry
{
    public function __construct(
        private readonly DatabaseInterface $db,
        private readonly PhoneCrypto $crypto
    ) {
    }

    /** @return array{rows:array<int,array<string,mixed>>,error:?string} */
    public function listRecent(int $limit = 100): array
    {
        $table = $this->db->quoteName($this->db->replacePrefix('#__moysrv_sms_phones'));
        try {
            $rows = $this->db->setQuery(
                'SELECT id, user_id, phone_ciphertext, is_primary, verified_at, created_at, updated_at '
                . 'FROM ' . $table . ' ORDER BY id DESC',
                0,
                max(1, min(250, $limit))
            )->loadAssocList();

            foreach ($rows as &$row) {
                try {
                    $row['phone_display'] = $this->crypto->decryptPhone((string) $row['phone_ciphertext']);
                    $row['decrypt_error'] = false;
                } catch (Throwable $e) {
                    $row['phone_display'] = 'Ошибка расшифровки';
                    $row['decrypt_error'] = true;
                }
                unset($row['phone_ciphertext']);
            }
            unset($row);

            return ['rows' => $rows, 'error' => null];
        } catch (Throwable $e) {
            return ['rows' => [], 'error' => 'Не удалось прочитать реестр телефонов. Проверьте таблицу и журнал Joomla.'];
        }
    }
}
