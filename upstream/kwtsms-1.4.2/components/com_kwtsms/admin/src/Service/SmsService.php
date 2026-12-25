<?php
/**
 * FILE:      src/com_kwtsms/admin/src/Service/SmsService.php
 * AUTHOR:    kwtSMS integration
 * WHAT:      Thin wiring helper: builds the settings, logger, template resolver and API client from the
 *            Joomla container and sends template messages through KwtSmsApiClient::send().
 * WHY:       The system, VirtueMart and MFA plugins all need to send SMS. There must be one sender
 *            (KwtSmsApiClient::send() with its gateway, balance, coverage and test-mode guards), so the
 *            plugins share this wiring instead of each building their own.
 * USAGE:     $sms = SmsService::fromJoomla(); $sms?->sendTemplate('user_registration', $locale, [...], [$phone], 'customer');
 * DEPENDS:   SettingsService, KwtSmsApiClient, TemplateResolver, LogService, Joomla Factory (only in fromJoomla()).
 *
 * @package     kwtSMS for Joomla
 * @copyright   Copyright (C) 2025 kwtSMS. All rights reserved.
 * @license     GNU General Public License version 2 or later; see LICENSE
 */

namespace KwtSMS\Component\Kwtsms\Administrator\Service;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;

final class SmsService
{
    public function __construct(
        private readonly SettingsService $settings,
        private readonly KwtSmsApiClient $client,
        private readonly TemplateResolver $resolver,
        private readonly ?LogService $log = null
    ) {
    }

    /**
     * Build the service from the Joomla container. Returns null when the site secret or the
     * database is unavailable, so callers can skip quietly.
     */
    public static function fromJoomla(): ?self
    {
        try {
            $db     = Factory::getContainer()->get(DatabaseInterface::class);
            $secret = (string) Factory::getApplication()->get('secret', '');

            if ($secret === '') {
                return null;
            }

            $settings = new SettingsService($db, $secret);
            $creds    = $settings->getCredentials();

            return new self(
                $settings,
                new KwtSmsApiClient($creds['username'], $creds['password']),
                new TemplateResolver($db),
                new LogService($db, $settings->get('debug_logging', '0') === '1')
            );
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function settings(): SettingsService
    {
        return $this->settings;
    }

    public function client(): KwtSmsApiClient
    {
        return $this->client;
    }

    /**
     * Sender ID from settings. Install seeds sender_id as '' so the default must be applied with ?: .
     */
    public function sender(): string
    {
        return (string) ($this->settings->get('sender_id', 'KWT-SMS') ?: 'KWT-SMS');
    }

    /**
     * Split a stored list of numbers (comma, semicolon or line separated) into digits-only numbers.
     * Spaces inside a number are kept together ("+965 1234 5678" is one number).
     *
     * @return string[]
     */
    public static function parseNumberList(string $list): array
    {
        $parts = preg_split('/[,;\r\n]+/', $list, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_filter(
            array_map(static fn(string $p): string => preg_replace('/\D/', '', $p) ?? '', $parts),
            static fn(string $p): bool => $p !== ''
        )));
    }

    /**
     * Admin alert recipients from the admin_phone setting (one or several numbers).
     *
     * @return string[]
     */
    public function adminRecipients(): array
    {
        return self::parseNumberList((string) $this->settings->get('admin_phone', ''));
    }

    /**
     * Resolve a stored template (falling back to $fallback when the row is missing) and send it.
     *
     * @param string[] $recipients Phone numbers in any format
     *
     * @return array Result of KwtSmsApiClient::send(), or ['result' => 'SKIPPED', ...] when nothing to send
     */
    public function sendTemplate(
        string $templateKey,
        string $locale,
        array $placeholders,
        array $recipients,
        string $recipientType,
        string $fallback = ''
    ): array {
        if ($recipients === []) {
            return ['result' => 'SKIPPED', 'reason' => 'No recipients.'];
        }

        $message = $this->resolver->resolve($templateKey, $locale, $placeholders);

        if ($message === '' && $fallback !== '') {
            $message = TemplateResolver::render($fallback, $placeholders);
        }

        if ($message === '') {
            return ['result' => 'SKIPPED', 'reason' => 'Template not found: ' . $templateKey];
        }

        return $this->client->send($recipients, $message, $this->sender(), $this->settings, $this->log, $recipientType);
    }

    /**
     * Read one stored setting, for plugins that have to check their switches.
     */
    public function setting(string $key, string $default = ''): string
    {
        return (string) $this->settings->get($key, $default);
    }

    /**
     * Send a template to the admin numbers from settings. Skips when none are configured.
     */
    public function notifyAdmins(string $templateKey, string $locale, array $placeholders, string $fallback = ''): array
    {
        return $this->sendTemplate($templateKey, $locale, $placeholders, $this->adminRecipients(), 'admin', $fallback);
    }
}
