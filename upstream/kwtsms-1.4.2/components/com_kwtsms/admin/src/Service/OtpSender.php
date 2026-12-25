<?php
/**
 * FILE:      src/com_kwtsms/admin/src/Service/OtpSender.php
 * AUTHOR:    kwtSMS integration
 * WHAT:      Sends an SMS code: checks the limits and creates the code (OtpService), then sends it with
 *            the otp_code template through SmsService (KwtSmsApiClient::send()). Verifies codes.
 * WHY:       One place for the "issue, send, roll back if the send fails" sequence, shared by the MFA plugin
 *            and any later code flow, so there is still only one sender.
 * USAGE:     $s = OtpSender::fromJoomla(); $r = $s?->send('login', $userId, $phone, $ip, $locale);
 * DEPENDS:   OtpService, SmsService, Joomla Factory (fromJoomla() only).
 *
 * @package     kwtSMS for Joomla
 * @copyright   Copyright (C) 2025 kwtSMS. All rights reserved.
 * @license     GNU General Public License version 2 or later; see LICENSE
 */

namespace KwtSMS\Component\Kwtsms\Administrator\Service;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;

final class OtpSender
{
    /** Built-in text used when the otp_code template row is missing. ASCII only (GSM-7). */
    public const FALLBACK = 'Your {shop_name} verification code is {code}. It is valid for {minutes} minutes. Do not share it.';

    public function __construct(
        private readonly SmsService $sms,
        private readonly OtpService $otp
    ) {
    }

    public static function fromJoomla(): ?self
    {
        $sms = SmsService::fromJoomla();

        if ($sms === null) {
            return null;
        }

        try {
            $db     = Factory::getContainer()->get(DatabaseInterface::class);
            $secret = (string) Factory::getApplication()->get('secret', '');

            return new self($sms, OtpService::fromSettings($sms->settings(), $db, $secret));
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function sms(): SmsService
    {
        return $this->sms;
    }

    public function limits(): array
    {
        return $this->otp->limits();
    }

    /**
     * Issue and send a code.
     *
     * @return array{ok: bool, error?: string, wait?: int, minutes?: int}
     *         error: locked | wait | phone_limit | ip_limit | gateway | send_failed
     */
    public function send(string $purpose, int $userId, string $phone, string $ip, string $locale): array
    {
        if (!$this->sms->settings()->isGatewayReady()) {
            return ['ok' => false, 'error' => 'gateway'];
        }

        $issued = $this->otp->issue($purpose, $userId, $phone, $ip);

        if (!$issued['ok']) {
            return $issued;
        }

        $result = $this->sms->sendTemplate('otp_code', $locale, [
            'code'      => $issued['code'],
            'minutes'   => (string) $issued['minutes'],
            'shop_name' => (string) Factory::getApplication()->get('sitename', ''),
        ], [$phone], 'otp', self::FALLBACK);

        if (!in_array($result['result'] ?? '', ['OK', 'BULK'], true)) {
            $this->otp->discard($issued['id']);

            return ['ok' => false, 'error' => 'send_failed'];
        }

        return ['ok' => true, 'minutes' => $issued['minutes']];
    }

    /**
     * @return string 'ok' | 'invalid' | 'expired' | 'locked' | 'none'
     */
    public function verify(string $purpose, int $userId, string $phone, string $submitted): string
    {
        return $this->otp->verify($purpose, $userId, $phone, $submitted);
    }

    /**
     * Mask a number for display: 965XXXXXXXX becomes 965*****XX style, keeping the first 3 and last 2 digits.
     */
    public static function mask(string $phone): string
    {
        $len = strlen($phone);

        if ($len <= 5) {
            return str_repeat('*', $len);
        }

        return substr($phone, 0, 3) . str_repeat('*', $len - 5) . substr($phone, -2);
    }
}
