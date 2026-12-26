<?php
/**
 * MOYSRV SMS — Joomla database-backed phone crypto initialization.
 *
 * One singleton master secret belongs to the component database. Installation
 * initializes it once; normal service resolution only loads an existing key.
 *
 * MOYSRV Copyright (C) 2026 MOYSRV.
 * SPDX-License-Identifier: GPL-2.0-or-later
 */
declare(strict_types=1);

namespace MOYSRV\Sms\Security;

use Joomla\Database\DatabaseInterface;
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

    /** Called by Joomla installer after install SQL; never overwrites a key. */
    public function initialize(): PhoneCrypto
    {
        $table = $this->tableName();
        $row = $this->readRow($this->selectSql($table));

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

            try {
                $this->db->setQuery($insert)->execute();
            } catch (Throwable $e) {
                throw new RuntimeException('MOYSRV SMS master secret could not be initialized.', 0, $e);
            }
        }

        // Re-read the winning row. The singleton primary key prevents a
        // concurrent installer from replacing the generated value.
        return $this->load();
    }

    /** Runtime service resolution: load only, never silently create a key. */
    public function create(): PhoneCrypto
    {
        return $this->load();
    }

    private function load(): PhoneCrypto
    {
        $row = $this->readRow($this->selectSql($this->tableName()));

        if ($row === null) {
            throw new RuntimeException(
                'MOYSRV SMS master secret is missing. Restore the component database backup; do not generate a replacement.'
            );
        }

        $version = (int) ($row['format_version'] ?? 0);
        if ($version !== self::FORMAT_VERSION) {
            throw new RuntimeException('Unsupported MOYSRV SMS crypto format version: ' . $version);
        }

        $secretHex = (string) ($row['secret_hex'] ?? '');
        if (!preg_match('/^[a-f0-9]{64}$/D', $secretHex)) {
            throw new RuntimeException('MOYSRV SMS master secret is malformed; refusing to replace it.');
        }

        $secret = hex2bin($secretHex);
        if ($secret === false || strlen($secret) !== 32) {
            throw new RuntimeException('MOYSRV SMS master secret cannot be decoded.');
        }

        return new PhoneCrypto($secret);
    }

    private function tableName(): string
    {
        return $this->db->quoteName($this->db->replacePrefix(self::TABLE));
    }

    private function selectSql(string $table): string
    {
        return 'SELECT ' . $this->db->quoteName('secret_hex') . ', '
            . $this->db->quoteName('format_version')
            . ' FROM ' . $table
            . ' WHERE ' . $this->db->quoteName('id') . ' = ' . self::ROW_ID;
    }

    /** @return array{secret_hex:string,format_version:int}|null */
    private function readRow(string $select): ?array
    {
        try {
            $row = $this->db->setQuery($select)->loadAssoc();
        } catch (Throwable $e) {
            throw new RuntimeException(
                'Cannot read MOYSRV SMS crypto table. Verify that component installation SQL was applied.',
                0,
                $e
            );
        }

        return is_array($row) ? $row : null;
    }
}
