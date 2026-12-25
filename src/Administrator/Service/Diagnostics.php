<?php
/**
 * Read-only diagnostics for the MOYSRV SMS administrator dashboard.
 *
 * SPDX-License-Identifier: GPL-2.0-or-later
 */
declare(strict_types=1);

namespace MOYSRV\\Sms\\Administrator\\Service;

use Joomla\\Database\\DatabaseInterface;
use Throwable;

final class Diagnostics
{
    private const HELPER = '/usr/local/bin/huawei-sms';

    public function __construct(private readonly DatabaseInterface $db)
    {
    }

    /** @return array<string, mixed> */
    public function getReport(): array
    {
        $tables = [
            'phones' => '#__moysrv_sms_phones',
            'challenges' => '#__moysrv_sms_challenges',
            'rate_limits' => '#__moysrv_sms_rate_limits',
            'audit' => '#__moysrv_sms_audit',
            'crypto' => '#__moysrv_sms_crypto',
        ];

        $existing = [];
        try {
            $existing = $this->db->getTableList();
        } catch (Throwable $e) {
            return [
                'database' => ['ok' => false, 'message' => 'Не удалось получить список таблиц БД.'],
                'php' => $this->phpStatus(),
                'helper' => $this->helperStatus(),
                'tables' => [],
                'crypto' => ['ok' => false, 'message' => 'Проверка недоступна из-за ошибки БД.'],
            ];
        }

        $tableStatus = [];
        foreach ($tables as $key => $logicalName) {
            $actualName = $this->db->replacePrefix($logicalName);
            $exists = in_array($actualName, $existing, true);
            $count = null;

            if ($exists && $key !== 'crypto') {
                try {
                    $count = (int) $this->db
                        ->setQuery('SELECT COUNT(*) FROM ' . $this->db->quoteName($actualName))
                        ->loadResult();
                } catch (Throwable $e) {
                    $count = null;
                }
            }

            $tableStatus[$key] = [
                'name' => $actualName,
                'exists' => $exists,
                'count' => $count,
            ];
        }

        $crypto = ['ok' => false, 'message' => 'Таблица ключа отсутствует.'];
        if ($tableStatus['crypto']['exists']) {
            try {
                // Deliberately never select or display secret_hex.
                $row = $this->db->setQuery(
                    'SELECT ' . $this->db->quoteName('format_version') . ', '
                    . $this->db->quoteName('created_at')
                    . ' FROM ' . $this->db->quoteName($tableStatus['crypto']['name'])
                    . ' WHERE ' . $this->db->quoteName('id') . ' = 1'
                )->loadAssoc();

                if (is_array($row) && (int) ($row['format_version'] ?? 0) === 1) {
                    $crypto = [
                        'ok' => true,
                        'message' => 'Мастер-секрет существует; значение ключа не отображается.',
                        'version' => (int) $row['format_version'],
                        'created_at' => (string) ($row['created_at'] ?? ''),
                    ];
                } else {
                    $crypto = ['ok' => false, 'message' => 'Строка ключа отсутствует или версия формата не поддерживается.'];
                }
            } catch (Throwable $e) {
                $crypto = ['ok' => false, 'message' => 'Не удалось прочитать состояние мастер-секрета.'];
            }
        }

        return [
            'database' => ['ok' => true, 'message' => 'Подключение к базе данных Joomla работает.'],
            'php' => $this->phpStatus(),
            'helper' => $this->helperStatus(),
            'tables' => $tableStatus,
            'crypto' => $crypto,
        ];
    }

    /** @return array{ok:bool,message:string,version:string,openssl:bool,proc_open:bool} */
    private function phpStatus(): array
    {
        $disabled = array_filter(array_map('trim', explode(',', (string) ini_get('disable_functions'))));
        $procOpen = function_exists('proc_open') && !in_array('proc_open', $disabled, true);
        $openssl = extension_loaded('openssl');

        return [
            'ok' => version_compare(PHP_VERSION, '8.1.0', '>=') && $openssl && $procOpen,
            'message' => 'PHP ' . PHP_VERSION,
            'version' => PHP_VERSION,
            'openssl' => $openssl,
            'proc_open' => $procOpen,
        ];
    }

    /** @return array{ok:bool,message:string,path:string,executable:bool} */
    private function helperStatus(): array
    {
        $exists = is_file(self::HELPER);
        $executable = $exists && is_executable(self::HELPER);

        return [
            'ok' => $executable,
            'message' => $executable
                ? 'Helper найден и доступен на исполнение. Связь с модемом и доставка SMS этим не подтверждаются.'
                : ($exists ? 'Helper найден, но не имеет права на исполнение.' : 'Helper не найден по ожидаемому пути.'),
            'path' => self::HELPER,
            'executable' => $executable,
        ];
    }
}
