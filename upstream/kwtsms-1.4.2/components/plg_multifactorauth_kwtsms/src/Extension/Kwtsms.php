<?php
/**
 * FILE:      src/plg_multifactorauth_kwtsms/src/Extension/Kwtsms.php
 * AUTHOR:    kwtSMS integration
 * WHAT:      Joomla multi-factor authentication method "SMS code": the user registers a mobile number
 *            (confirmed with a code), and at login a 6-digit code is sent by SMS and must be entered.
 * WHY:       Free SMS two-step login for Joomla 4.2 to 6, built on the core MFA framework (modelled on
 *            plugins/multifactorauth/email). Codes are sent through the one kwtSMS send service.
 * USAGE:     Enable the plugin; a user adds "SMS code (kwtSMS)" in the profile Multi-factor Authentication page.
 * DEPENDS:   com_kwtsms (OtpSender, OtpService, SmsService, settings), Joomla 4.2+ MFA events.
 *
 * @package     kwtSMS for Joomla
 * @copyright   Copyright (C) 2025 kwtSMS. All rights reserved.
 * @license     GNU General Public License version 2 or later; see LICENSE
 */

namespace KwtSMS\Plugin\Multifactorauth\Kwtsms\Extension;

defined('_JEXEC') or die;

use Joomla\CMS\Event\MultiFactor\Captive;
use Joomla\CMS\Event\MultiFactor\GetMethod;
use Joomla\CMS\Event\MultiFactor\GetSetup;
use Joomla\CMS\Event\MultiFactor\SaveSetup;
use Joomla\CMS\Event\MultiFactor\Validate;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\Component\Users\Administrator\DataShape\CaptiveRenderOptions;
use Joomla\Component\Users\Administrator\DataShape\MethodDescriptor;
use Joomla\Component\Users\Administrator\DataShape\SetupRenderOptions;
use Joomla\Event\SubscriberInterface;
use Joomla\Utilities\IpHelper;
use KwtSMS\Component\Kwtsms\Administrator\Service\OtpPolicy;
use KwtSMS\Component\Kwtsms\Administrator\Service\OtpSender;

final class Kwtsms extends CMSPlugin implements SubscriberInterface
{
    protected $allowLegacyListeners = false;

    protected $autoloadLanguage = true;

    private const METHOD  = 'kwtsms';
    private const SESSION = 'plg_multifactorauth_kwtsms.setup';

    /**
     * @return string[]
     */
    #[\Override]
    public static function getSubscribedEvents(): array
    {
        return [
            'onUserMultifactorGetMethod' => 'onUserMultifactorGetMethod',
            'onUserMultifactorCaptive'   => 'onUserMultifactorCaptive',
            'onUserMultifactorGetSetup'  => 'onUserMultifactorGetSetup',
            'onUserMultifactorSaveSetup' => 'onUserMultifactorSaveSetup',
            'onUserMultifactorValidate'  => 'onUserMultifactorValidate',
        ];
    }

    /**
     * Identity of this MFA method.
     */
    public function onUserMultifactorGetMethod(GetMethod $event): void
    {
        $event->addResult(
            new MethodDescriptor(
                [
                    'name'      => self::METHOD,
                    'display'   => Text::_('PLG_MULTIFACTORAUTH_KWTSMS_LBL_DISPLAYEDAS'),
                    'shortinfo' => Text::_('PLG_MULTIFACTORAUTH_KWTSMS_LBL_SHORTINFO'),
                    'image'     => 'media/plg_multifactorauth_kwtsms/images/kwtsms.svg',
                ]
            )
        );
    }

    /**
     * Login page: send a code (unless one was sent recently) and ask for it.
     */
    public function onUserMultifactorCaptive(Captive $event): void
    {
        $record = $event['record'];

        if ($record->method != self::METHOD) {
            return;
        }

        $phone  = (string) (($record->options ?? [])['phone'] ?? '');
        $notice = '';
        $sender = OtpSender::fromJoomla();

        if ($phone === '' || $sender === null) {
            $notice = Text::_('PLG_MULTIFACTORAUTH_KWTSMS_ERR_UNAVAILABLE');
        } else {
            $result = $sender->send('login', (int) $record->user_id, $phone, IpHelper::getIp(), $this->locale());

            if ($result['ok']) {
                $notice = Text::sprintf('PLG_MULTIFACTORAUTH_KWTSMS_MSG_LOGIN_SENT', OtpSender::mask($phone), (int) ($result['minutes'] ?? 0));
            } elseif (($result['error'] ?? '') === 'wait') {
                // A code went out a moment ago (also hit on page reload or after a wrong code): do not resend.
                $notice = Text::sprintf('PLG_MULTIFACTORAUTH_KWTSMS_MSG_LOGIN_WAIT', OtpSender::mask($phone), (int) ($result['wait'] ?? 0));
            } else {
                $notice = $this->errorText($result);
            }
        }

        $event->addResult(
            new CaptiveRenderOptions(
                [
                    'pre_message'      => htmlspecialchars($notice, ENT_QUOTES, 'UTF-8'),
                    'field_type'       => 'input',
                    'input_type'       => 'text',
                    'input_attributes' => [
                        'pattern' => '[0-9]{6}', 'maxlength' => '6', 'inputmode' => 'numeric', 'required' => 'true',
                        'autocomplete' => 'one-time-code', 'aria-autocomplete' => 'none',
                    ],
                    'placeholder'        => Text::_('PLG_MULTIFACTORAUTH_KWTSMS_LBL_CODE_PLACEHOLDER'),
                    'label'              => Text::_('PLG_MULTIFACTORAUTH_KWTSMS_LBL_CODE'),
                    'html'               => '',
                    'post_message'       => '',
                    'hide_submit'        => false,
                    'allowEntryBatching' => false,
                ]
            )
        );
    }

    /**
     * Setup page. Step 1 asks for the mobile number, step 2 (number pending in the session) asks for the code.
     */
    public function onUserMultifactorGetSetup(GetSetup $event): void
    {
        $record = $event['record'];

        if ($record->method != self::METHOD) {
            return;
        }

        $options = (array) ($record->options ?? []);
        $phone   = (string) ($options['phone'] ?? '');

        if ($phone !== '') {
            // Already set up: only the title or default flag can change.
            $event->addResult(
                new SetupRenderOptions(
                    [
                        'default_title' => Text::_('PLG_MULTIFACTORAUTH_KWTSMS_LBL_DISPLAYEDAS'),
                        'input_type'    => 'hidden',
                        'html'          => '',
                        'pre_message'   => htmlspecialchars(Text::sprintf('PLG_MULTIFACTORAUTH_KWTSMS_MSG_CONFIGURED', OtpSender::mask($phone)), ENT_QUOTES, 'UTF-8'),
                    ]
                )
            );

            return;
        }

        $pending = $this->getApplication()->getSession()->get(self::SESSION);

        if (is_array($pending) && ($pending['user_id'] ?? 0) == $record->user_id && !empty($pending['phone'])) {
            $event->addResult(
                new SetupRenderOptions(
                    [
                        'default_title'    => Text::_('PLG_MULTIFACTORAUTH_KWTSMS_LBL_DISPLAYEDAS'),
                        'hidden_data'      => ['phone' => (string) $pending['phone']],
                        'field_type'       => 'input',
                        'input_type'       => 'text',
                        'input_attributes' => [
                            'pattern' => '[0-9]{6}', 'maxlength' => '6', 'inputmode' => 'numeric', 'required' => 'true',
                            'autocomplete' => 'one-time-code', 'aria-autocomplete' => 'none',
                        ],
                        'input_value' => '',
                        'placeholder' => Text::_('PLG_MULTIFACTORAUTH_KWTSMS_LBL_CODE_PLACEHOLDER'),
                        'pre_message' => htmlspecialchars(Text::sprintf('PLG_MULTIFACTORAUTH_KWTSMS_MSG_SETUP_ENTER', OtpSender::mask((string) $pending['phone'])), ENT_QUOTES, 'UTF-8'),
                        'label'       => Text::_('PLG_MULTIFACTORAUTH_KWTSMS_LBL_CODE'),
                    ]
                )
            );

            return;
        }

        $html = '<div class="mb-3">'
            . '<label for="kwtsms-mfa-phone" class="form-label">' . htmlspecialchars(Text::_('PLG_MULTIFACTORAUTH_KWTSMS_LBL_PHONE'), ENT_QUOTES, 'UTF-8') . '</label>'
            . '<input type="tel" class="form-control" id="kwtsms-mfa-phone" name="phone" dir="ltr" required'
            . ' inputmode="tel" autocomplete="tel" placeholder="965XXXXXXXX">'
            . '<div class="form-text">' . htmlspecialchars(Text::_('PLG_MULTIFACTORAUTH_KWTSMS_LBL_PHONE_HINT'), ENT_QUOTES, 'UTF-8') . '</div>'
            . '</div>';

        $event->addResult(
            new SetupRenderOptions(
                [
                    'default_title' => Text::_('PLG_MULTIFACTORAUTH_KWTSMS_LBL_DISPLAYEDAS'),
                    'field_type'    => 'custom',
                    'html'          => $html,
                    'show_submit'   => true,
                ]
            )
        );
    }

    /**
     * Save step. No code yet: validate the number, send a code and show the code page again (the
     * RuntimeException makes Joomla redisplay the setup form with the message). With a code: confirm and save.
     *
     * @throws \RuntimeException
     */
    public function onUserMultifactorSaveSetup(SaveSetup $event): void
    {
        $record = $event['record'];
        $input  = $event['input'];

        if ($record->method != self::METHOD) {
            return;
        }

        $options  = (array) ($record->options ?? []);
        $existing = (string) ($options['phone'] ?? '');
        $code     = OtpPolicy::cleanCode((string) $input->getString('code', ''));
        $posted   = trim((string) $input->getString('phone', ''));

        // Only the title or default flag changed on a configured method.
        if ($existing !== '' && $code === '' && $posted === '') {
            $event->addResult($options);

            return;
        }

        $sender = OtpSender::fromJoomla();

        if ($sender === null) {
            throw new \RuntimeException(Text::_('PLG_MULTIFACTORAUTH_KWTSMS_ERR_UNAVAILABLE'), 500);
        }

        $default = (string) $sender->sms()->settings()->get('default_country', '965');
        $check   = $sender->sms()->client()->normalizeValidated($posted, $default);

        if (!$check['valid']) {
            throw new \RuntimeException(Text::_('PLG_MULTIFACTORAUTH_KWTSMS_ERR_PHONE_INVALID'), 500);
        }

        $phone   = $check['normalized'];
        $userId  = (int) $record->user_id;
        $session = $this->getApplication()->getSession();

        if ($code === '') {
            $result = $sender->send('setup', $userId, $phone, IpHelper::getIp(), $this->locale());

            if (!$result['ok']) {
                throw new \RuntimeException($this->errorText($result), 500);
            }

            $session->set(self::SESSION, ['phone' => $phone, 'user_id' => $userId]);

            // Joomla shows the exception text as a red error; show the notice as a normal message instead and
            // throw an empty text (Joomla skips empty messages), which still sends the user back to the code page
            $this->getApplication()->enqueueMessage(Text::sprintf('PLG_MULTIFACTORAUTH_KWTSMS_MSG_SETUP_SENT', OtpSender::mask($phone)), 'message');

            throw new \RuntimeException('', 200);
        }

        $verdict = $sender->verify('setup', $userId, $phone, $code);

        if ($verdict !== 'ok') {
            if ($verdict !== 'invalid') {
                // Dead code (expired, locked, none): start again from the number.
                $session->set(self::SESSION, null);
            }

            throw new \RuntimeException($this->errorText(['error' => 'code_' . $verdict]), 500);
        }

        $session->set(self::SESSION, null);
        $event->addResult(['phone' => $phone]);
    }

    /**
     * Check the code typed on the login page.
     */
    public function onUserMultifactorValidate(Validate $event): void
    {
        $record = $event['record'];
        $user   = $event['user'];
        $code   = (string) $event['code'];

        if ($record->method != self::METHOD || $user->id != $record->user_id) {
            $event->addResult(false);

            return;
        }

        $phone  = (string) (($record->options ?? [])['phone'] ?? '');
        $sender = OtpSender::fromJoomla();

        if ($phone === '' || $sender === null) {
            $event->addResult(false);

            return;
        }

        $event->addResult($sender->verify('login', (int) $user->id, $phone, $code) === 'ok');
    }

    private function locale(): string
    {
        return (string) $this->getApplication()->getLanguage()->getTag();
    }

    /**
     * Translate an error reason from OtpSender into user text.
     *
     * @param array{error?: string, wait?: int} $result
     */
    private function errorText(array $result): string
    {
        $error = (string) ($result['error'] ?? '');

        return match ($error) {
            'wait'        => Text::sprintf('PLG_MULTIFACTORAUTH_KWTSMS_ERR_WAIT', (int) ($result['wait'] ?? 0)),
            'locked', 'code_locked' => Text::_('PLG_MULTIFACTORAUTH_KWTSMS_ERR_LOCKED'),
            'phone_limit', 'ip_limit', 'user_limit', 'site_limit' => Text::_('PLG_MULTIFACTORAUTH_KWTSMS_ERR_LIMIT'), // daily caps
            'gateway'     => Text::_('PLG_MULTIFACTORAUTH_KWTSMS_ERR_UNAVAILABLE'),
            'send_failed' => Text::_('PLG_MULTIFACTORAUTH_KWTSMS_ERR_SEND_FAILED'),
            'code_expired' => Text::_('PLG_MULTIFACTORAUTH_KWTSMS_ERR_EXPIRED'),
            'code_none'   => Text::_('PLG_MULTIFACTORAUTH_KWTSMS_ERR_NONE'),
            default       => Text::_('PLG_MULTIFACTORAUTH_KWTSMS_ERR_INVALID_CODE'),
        };
    }
}
