<?php
/**
 * MOYSRV SMS — Joomla database-backed phone crypto initialization.
 *
 * The singleton SMS master secret is created once and kept in the component
 * table. It is never regenerated when a row already exists.
 *
 * MOYSRV Copyright (C) 2026 MOYSRV.
 * SPDX-License-Identifier: GPL-2.0-or-later
 */
declare(strict_types=1);

namespace MOYSRV\\Sms\\Security;

use Joomla\\Database\\DatabaseInterface;
use RuntimeException;
use Throwable;

final class PhoneCryptoFactory
{
    private const TABLE = '#__moysrv_sms_crypto';
    private const ROW_ID = 1;
    private const FORMAT_VERSION = 1;

    public function __construct(private readonly DatabaseInterface $db)
    {
    }

    /**
     * Load the persistent master secret, creating it exactly once if absent.
     *
     * The table must have been created by the component's installation SQL.
     * INSERT IGNORE plus the singleton primary key makes concurrent first
     * requests safe: only one generated value can become persistent.
     */
    public function create(): PhoneCrypto
    {
        $table = $this->db->quoteName($this->db->replacePrefix(self::TABLE));
        $select = 'SELECT ' . $this->db->quoteName('secret_hex') . ', '
            . $this->db->quoteName('format_version')
            . ' FROM ' . $table
            . ' WHERE ' . $this->db->quoteName('id') . ' = ' . self::ROW_ID;

        $row = $this->readRow($select);

        if ($row === null) {
            $secretHex = bin2hex(random_bytes(32));
            $insert = 'INSERT IGNORE INTO ' . $table . ' ('
                . $this->db->quoteName('id') . ', '
                . $this->db->quoteName('secret_hex') . ', '
                . $this->db->quoteName('format_version') . ', '
                . $this->db->quoteName('created_at')
                . ') VALUES (' . self::ROW_ID . ', '
                . $this->db->quote($secretHex) . ', '
                . self::FORMAT_VERSION . ', CURRENT_TIMESTAMP)';

            $this->db->setQuery($insert)->execute();
            $row = $this->readRow($select);
        }

        if ($row === null) {
            throw new RuntimeException('MOYSRV SMS crypto secret could not be initialized.');
        }

        $version = (int) ($row['format_version'] ?? 0);
        if ($version !== self::FORMAT_VERSION) {
            throw new RuntimeException(
                'Unsupported MOYSRV SMS crypto key format version: ' . $version
            );
        }

        $secretHex = (string) ($row['secret_hex'] ?? '');
        if (!preg_match('/^[a-f0-9]{64}$/D', $secretHex)) {
            throw new RuntimeException('MOYSRV SMS crypto secret is missing or malformed; refusing to replace it.');
        }

        $secret = hex2bin($secretHex);
        if ($secret === false || strlen($secret) !== 32) {
            throw new RuntimeException('MOYSRV SMS crypto secret cannot be decoded.');
        }

        return new PhoneCrypto($secret);
    }

    /**
     * @return array{secret_hex:string,format_version:int}|null
     */
    private function readRow(string $select): ?array
    {
        try {
            $row = $this->db->setQuery($select)->loadAssoc();
        } catch (Throwable $e) {
            throw new RuntimeException(
                'Cannot read MOYSRV SMS crypto table. Ensure the component installation SQL was applied.',
                0,
                $e
            );
        }

        return is_array($row) ? $row : null;
    }
}
