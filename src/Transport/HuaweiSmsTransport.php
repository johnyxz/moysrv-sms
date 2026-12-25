<?php
/**
 * MOYSRV SMS — Huawei HiLink helper transport.
 *
 * Calls the pre-existing host helper with an argument vector.
 * It never constructs a shell command and never retries.
 *
 * MOYSRV modifications Copyright (C) 2026 MOYSRV.
 * SPDX-License-Identifier: GPL-2.0-or-later
 */
declare(strict_types=1);

namespace MOYSRV\Sms\Transport;

use InvalidArgumentException;
use Joomla\\CMS\\Log\\Log;

final class HuaweiSmsTransport
{
    private static bool $loggerConfigured = false;

    private string $helper;
    private int $timeoutSeconds;
    private string $defaultCountryCode;

    public function __construct(
        string $helper = '/usr/local/bin/huawei-sms',
        int $timeoutSeconds = 20,
        string $defaultCountryCode = '7'
    ) {
        if ($timeoutSeconds < 1 || $timeoutSeconds > 120) {
            throw new InvalidArgumentException('Timeout must be between 1 and 120 seconds.');
        }

        $this->helper = $helper;
        $this->timeoutSeconds = $timeoutSeconds;
        $country = preg_replace('/\\D+/', '', $defaultCountryCode);
        if (!is_string($country) || $country === '' || strlen($country) > 3) {
            throw new InvalidArgumentException('Default country code is invalid.');
        }
        $this->defaultCountryCode = $country;
    }

    /**
     * Normalize a phone number to E.164 digits, without the leading plus.
     * This deliberately supports only the configured default country code.
     */
    public static function normalizePhone(string $phone, string $defaultCountryCode = '7'): string
    {
        $digits = preg_replace('/\D+/', '', trim($phone));
        if (!is_string($digits) || $digits === '') {
            throw new InvalidArgumentException('Phone number is empty.');
        }

        $country = preg_replace('/\D+/', '', $defaultCountryCode);
        if (!is_string($country) || $country === '' || strlen($country) > 3) {
            throw new InvalidArgumentException('Default country code is invalid.');
        }

        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        } elseif (strlen($digits) === 10) {
            $digits = $country . $digits;
        } elseif (strlen($digits) === 11 && $country === '7' && $digits[0] === '8') {
            $digits = '7' . substr($digits, 1);
        }

        if (!preg_match('/^[1-9][0-9]{7,14}$/', $digits)) {
            throw new InvalidArgumentException('Phone number is not a valid E.164 number.');
        }

        return $digits;
    }

    public function send(string $phone, string $message, bool $enabled = true, bool $testMode = false): HuaweiSmsResult
    {
        if (!$enabled) {
            self::audit('transport_disabled', ['status' => HuaweiSmsResult::DISABLED]);
            return new HuaweiSmsResult(HuaweiSmsResult::DISABLED, 'SMS gateway is disabled.');
        }

        $number = self::normalizePhone($phone, $this->defaultCountryCode);
        $cleanMessage = trim(str_replace(["\0", "\r"], '', $message));
        if ($cleanMessage === '') {
            throw new InvalidArgumentException('SMS message is empty.');
        }
        if (strlen($cleanMessage) > 4000) {
            throw new InvalidArgumentException('SMS message is too long.');
        }

        if ($testMode) {
            self::audit('transport_test_mode', ['recipient' => self::maskPhone($number), 'status' => HuaweiSmsResult::ACCEPTED]);
            return new HuaweiSmsResult(
                HuaweiSmsResult::ACCEPTED,
                'TEST MODE: message validated but not sent.'
            );
        }

        if (!is_file($this->helper) || !is_executable($this->helper)) {
            self::audit('helper_unavailable', ['recipient' => self::maskPhone($number), 'status' => HuaweiSmsResult::REJECTED]);
            return new HuaweiSmsResult(HuaweiSmsResult::REJECTED, 'Huawei SMS helper is missing or not executable.');
        }

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        // Array command: arguments are passed directly; no shell interpolation.
        $startedAt = microtime(true);
        $process = @proc_open([$this->helper, '+' . $number, $cleanMessage], $descriptors, $pipes);
        if (!is_resource($process)) {
            self::audit('helper_start_failed', ['recipient' => self::maskPhone($number), 'status' => HuaweiSmsResult::REJECTED]);
            return new HuaweiSmsResult(HuaweiSmsResult::REJECTED, 'Unable to start Huawei SMS helper.');
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $stderr = '';
        $deadline = microtime(true) + $this->timeoutSeconds;
        $timedOut = false;
        $observedExitCode = null;

        try {
            while (true) {
                $status = proc_get_status($process);
                $stdout .= (string) stream_get_contents($pipes[1]);
                $stderr .= (string) stream_get_contents($pipes[2]);

                if (!$status['running']) {
                    $observedExitCode = is_int($status['exitcode']) && $status['exitcode'] >= 0
                        ? $status['exitcode']
                        : null;
                    break;
                }
                if (microtime(true) >= $deadline) {
                    $timedOut = true;
                    proc_terminate($process);
                    usleep(100000);
                    $status = proc_get_status($process);
                    if ($status['running']) {
                        proc_terminate($process, 9);
                    }
                    break;
                }
                usleep(50000);
            }

            $stdout .= (string) stream_get_contents($pipes[1]);
            $stderr .= (string) stream_get_contents($pipes[2]);
        } finally {
            fclose($pipes[1]);
            fclose($pipes[2]);
        }

        $closeCode = proc_close($process);
        if ($closeCode < 0 && $observedExitCode !== null) {
            $closeCode = $observedExitCode;
        }
        $diagnostics = [
            'recipient' => self::maskPhone($number),
            'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            'exit_code' => $closeCode,
            'stdout_bytes' => strlen($stdout),
            'stderr_bytes' => strlen($stderr),
            'stdout_has_huawei_ok' => str_contains($stdout, '<response>OK</response>'),
        ];

        if ($timedOut) {
            self::audit('helper_timeout', $diagnostics + ['status' => HuaweiSmsResult::UNKNOWN]);
            return new HuaweiSmsResult(
                HuaweiSmsResult::UNKNOWN,
                'Helper timed out; delivery outcome is unknown. Do not retry automatically.'
            );
        }

        if ($closeCode === 0) {
            self::audit('helper_finished', $diagnostics + ['status' => HuaweiSmsResult::ACCEPTED]);
            return new HuaweiSmsResult(
                HuaweiSmsResult::ACCEPTED,
                'Huawei helper accepted the request; handset delivery is not confirmed.',
                0
            );
        }

        if ($closeCode < 0) {
            self::audit('helper_exit_unknown', $diagnostics + ['status' => HuaweiSmsResult::UNKNOWN]);
            return new HuaweiSmsResult(
                HuaweiSmsResult::UNKNOWN,
                'Helper ended without a reliable exit status. Do not retry automatically.'
            );
        }

        self::audit('helper_rejected', $diagnostics + ['status' => HuaweiSmsResult::REJECTED]);
        return new HuaweiSmsResult(
            HuaweiSmsResult::REJECTED,
            'Huawei helper rejected the request (exit ' . $closeCode . ').',
            $closeCode
        );
    }

    /**
     * Write transport diagnostics without logging the phone, OTP or SMS body.
     *
     * @param array<string,int|string|bool|null> $context
     */
    private static function audit(string $event, array $context): void
    {
        if (!class_exists(Log::class)) {
            return;
        }

        try {
            if (!self::$loggerConfigured) {
                Log::addLogger(
                    ['text_file' => 'moysrv_sms.php'],
                    Log::ALL,
                    ['com_moysrv_sms']
                );
                self::$loggerConfigured = true;
            }

            $safe = ['event' => $event] + $context;
            Log::add(
                'SMS transport: ' . json_encode($safe, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                in_array($event, ['helper_rejected', 'helper_timeout', 'helper_start_failed', 'helper_unavailable'], true)
                    ? Log::WARNING
                    : Log::INFO,
                'com_moysrv_sms'
            );
        } catch (\\Throwable) {
            // Diagnostics must never interrupt an SMS operation.
        }
    }

    private static function maskPhone(string $digits): string
    {
        return '***' . substr($digits, -4);
    }
}
