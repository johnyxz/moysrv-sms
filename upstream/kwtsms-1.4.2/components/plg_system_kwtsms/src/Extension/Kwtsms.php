<?php
/**
 * @package     kwtSMS for Joomla
 * @copyright   Copyright (C) 2025 kwtSMS. All rights reserved.
 * @license     GNU General Public License version 2 or later; see LICENSE
 */

namespace KwtSMS\Plugin\System\Kwtsms\Extension;

defined('_JEXEC') or die;

// Factory, DatabaseInterface, SmsService and UserPhone imports for onUserAfterSave
use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\Database\DatabaseInterface;
use Joomla\Event\Event;
use Joomla\Event\SubscriberInterface;
use Joomla\Utilities\IpHelper;
use KwtSMS\Component\Kwtsms\Administrator\Service\NameCleaner;
use KwtSMS\Component\Kwtsms\Administrator\Service\OtpService;
use KwtSMS\Component\Kwtsms\Administrator\Service\SmsService;
use KwtSMS\Component\Kwtsms\Administrator\Service\UserPhone;

/**
 * kwtSMS system plugin. Bootstraps the gateway guard on initialise.
 */
final class Kwtsms extends CMSPlugin implements SubscriberInterface
{
    /**
     * Track whether the gateway is ready so other plugins can query it.
     */
    private static bool $gatewayReady = false;

    /**
     * Returns subscribed event names.
     *
     * @return string[]
     */
    #[\Override]
    public static function getSubscribedEvents(): array
    {
        return [
            'onAfterInitialise' => 'onAfterInitialise',
            'onUserAfterSave'   => 'onUserAfterSave',
            'onUserAfterDelete' => 'onUserAfterDelete',
        ];
    }

    /**
     * Bootstrap: check gateway readiness and cache result for the request lifecycle.
     */
    public function onAfterInitialise(Event $event): void
    {
        // Gateway readiness check will be implemented when SettingsService
        // is loaded from the component container in Phase 2.
        // Phase 1: stub that loads the plugin and marks gateway as not yet checked.
        self::$gatewayReady = false;
    }

    /**
     * User registration hook: sends the welcome SMS (template user_registration) to a NEW user.
     *
     * implemented (was a Phase 1 stub). Uses SmsService, which goes through
     * KwtSmsApiClient::send() (gateway, balance, coverage and test-mode guards). Never throws into the
     * registration flow
     */
    public function onUserAfterSave(Event $event): void
    {
        try {
            // Joomla 4+ passes named arguments, older dispatch passes a positional list.
            $user       = $event->getArgument('subject', $event->getArgument(0));
            $isNew      = $event->getArgument('isNew', $event->getArgument(1));
            $successful = $event->getArgument('successful', $event->getArgument(2));

            if (!$isNew || !$successful || !is_array($user)) {
                return;
            }

            $sms = SmsService::fromJoomla();

            if ($sms === null || !$sms->settings()->isGatewayReady()) {
                return;
            }

            $settings = $sms->settings();
            // sign-up SMS share the code limits (per IP, phone, user, site per day): a bot signing up in a loop
            // with someone's number no longer sends without limit
            $db     = Factory::getContainer()->get(DatabaseInterface::class);
            $gate   = OtpService::fromSettings($settings, $db, (string) Factory::getApplication()->get('secret', ''));
            $ip     = (string) IpHelper::getIp();
            $userId = (int) ($user['id'] ?? 0);
            // names go into an SMS: no control characters, at most 30 characters
            $clean  = static fn ($v): string => NameCleaner::person((string) $v);

            // admin alert for a new registration (admin_phone numbers)
            // site sign-ups only, like the welcome SMS; a user made by an admin (backend, API, CLI) alerts nobody
            $isSite = Factory::getApplication()->isClient('site');
            if ($isSite && $settings->get('integration_user_notify_admin', '0') === '1' && $gate->allowNotice('admin_alert', $userId, '', $ip)) {
                try {
                    $sms->notifyAdmins(
                        'admin_user_registered',
                        (string) Factory::getLanguage()->getTag(),
                        [
                            'user_name' => $clean($user['name'] ?? ''),
                            'username'  => $clean($user['username'] ?? ''),
                            'shop_name' => (string) Factory::getApplication()->get('sitename', ''),
                        ],
                        'New user registered at {shop_name}: {user_name} ({username}).'
                    );
                } catch (\Throwable $e) {
                    // Admin alert must not stop the welcome SMS.
                }
            }

            // welcome SMS only for a sign-up on the site; a user made by an admin (backend, API, CLI)
            // gets none
            if ($settings->get('integration_user_welcome', '0') !== '1' || !$isSite) {
                return;
            }

            $field = UserPhone::cleanFieldName((string) $settings->get('integration_user_phone_field', 'phone'));
            $raw   = UserPhone::fromSubject($user, $field);

            if ($raw === '' && !empty($user['id'])) {
                $raw = UserPhone::lookup($db, (int) $user['id'], $field);
            }

            if ($raw === '') {
                return;
            }

            $check = $sms->client()->normalizeValidated($raw, (string) $settings->get('default_country', '965'));

            if (!$check['valid'] || !$gate->allowNotice('welcome', $userId, $check['normalized'], $ip)) {
                return;
            }

            $locale = (string) (json_decode((string) ($user['params'] ?? ''), true)['language'] ?? '') ?: (string) Factory::getLanguage()->getTag();

            $sms->sendTemplate('user_registration', $locale, [
                'customer_name' => $clean($user['name'] ?? ''),
                'shop_name'     => (string) Factory::getApplication()->get('sitename', ''),
            ], [$check['normalized']], 'customer');
        } catch (\Throwable $e) {
            // Never break registration because an SMS failed.
        }
    }

    /**
     * User delete hook: clean up any cached user data.
     */
    public function onUserAfterDelete(Event $event): void
    {
        // No user-specific cache to clear in Phase 1.
    }

    /**
     * Check if the kwtSMS gateway is ready for this request.
     */
    public static function isGatewayReady(): bool
    {
        return self::$gatewayReady;
    }
}
