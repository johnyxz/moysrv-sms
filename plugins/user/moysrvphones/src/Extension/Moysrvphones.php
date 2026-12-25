<?php
/**
 * Adds verified phone management to the standard Joomla user profile form.
 * SPDX-License-Identifier: GPL-2.0-or-later
 */
declare(strict_types=1);

namespace MOYSRV\Plugin\User\Moysrvphones\Extension;

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Form\FormHelper;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Event\Model\PrepareFormEvent;
use Joomla\CMS\Event\Plugin\AjaxEvent;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Log\Log;
use Joomla\Event\DispatcherInterface;
use Joomla\Event\Priority;
use Joomla\Event\SubscriberInterface;
use MOYSRV\Sms\Security\PhoneCryptoFactory;
use MOYSRV\Sms\Security\PhoneRegistryService;
use MOYSRV\Sms\Security\OtpChallengeService;
use MOYSRV\Sms\Security\PhoneVerificationService;
use MOYSRV\Sms\Transport\HuaweiSmsTransport;
use Joomla\Database\DatabaseInterface;
use Throwable;

final class Moysrvphones extends CMSPlugin implements SubscriberInterface
{
    private const SESSION_CHALLENGE = 'plg_user_moysrvphones.challenge_id';
    private const SESSION_PHONE = 'plg_user_moysrvphones.challenge_phone';
    private const SESSION_USER = 'plg_user_moysrvphones.challenge_user';
    private const SESSION_RESEND_AT = 'plg_user_moysrvphones.resend_at';

    public static function getSubscribedEvents(): array
    {
        return [
            'onContentPrepareForm' => ['onContentPrepareForm', Priority::MIN],
            'onUserAfterSave' => 'onUserAfterSave',
            'onAjaxMoysrvphones' => 'onAjaxMoysrvphones',
        ];
    }

    public function __construct(DispatcherInterface $dispatcher, array $config)
    {
        parent::__construct($dispatcher, $config);

        Log::addLogger(['text_file' => 'moysrv_sms.php'], Log::ALL, ['com_moysrv_sms']);

        // These classes are supplied by the MOYSRV SMS component.
        $base = JPATH_ADMINISTRATOR . '/components/com_moysrv_sms/src';
        foreach ([
            '/Security/PhoneCrypto.php',
            '/Security/PhoneCryptoFactory.php',
            '/Security/PhoneRegistryService.php',
            '/Security/OtpPolicy.php',
            '/Security/OtpChallengeService.php',
            '/Security/PhoneVerificationService.php',
            '/Transport/HuaweiSmsResult.php',
            '/Transport/HuaweiSmsTransport.php',
        ] as $file) {
            require_once $base . $file;
        }
    }

    public function onContentPrepareForm(PrepareFormEvent $event): void
    {
        $form = $event->getForm();
        $formName = $form->getName();
        if (!in_array($formName, ['com_users.profile', 'com_users.registration'], true)) {
            return;
        }

        // The legacy Joomla phone field must remain usable during registration.
        // It is profile-only legacy data and is never treated as a verified phone.
        if ($formName === 'com_users.registration') {
            if ($form->getField('phone', 'com_fields')) {
                $form->setFieldAttribute('phone', 'disabled', 'false', 'com_fields');
                $form->setFieldAttribute('phone', 'readonly', 'false', 'com_fields');
                $form->setFieldAttribute('phone', 'required', 'true', 'com_fields');
            }
            return;
        }

        // The registry is available only to the authenticated owner in profile editing.
        $identity = Factory::getApplication()->getIdentity();
        if ($identity->guest) {
            return;
        }

        // The legacy Joomla custom user field is not a verified number.
        if ($form->getField('phone', 'com_fields')) {
            $form->setFieldAttribute('phone', 'type', 'hidden', 'com_fields');
            $form->setFieldAttribute('phone', 'required', 'false', 'com_fields');
        }

        FormHelper::addFieldPrefix('MOYSRV\\Plugin\\User\\Moysrvphones\\Field');
        $xml = '<form><fields name="moysrv_sms"><fieldset name="moysrv_sms"'
            . ' label="Подтверждённые номера MOYSRV">'
            . '<field name="phone_manager" type="moysrvphones"'
            . ' label="Управление подтверждёнными номерами" /></fieldset></fields></form>';
        $form->load($xml);
    }

    /**
     * com_ajax endpoint. The account ID is always taken from the authenticated
     * Joomla identity; a caller cannot request an SMS for another account.
     */
    public function onAjaxMoysrvphones(AjaxEvent $event): void
    {
        $app = Factory::getApplication();
        $identity = $app->getIdentity();
        Log::add(
            'Profile SMS AJAX entered; method=' . strtoupper((string) $app->input->getMethod())
                . '; authenticated=' . ($identity->guest ? 'no' : 'yes'),
            Log::INFO,
            'com_moysrv_sms'
        );

        if (strtoupper((string) $app->input->getMethod()) !== 'POST') {
            $event->addResult(['status' => 'error', 'message' => 'Разрешён только POST-запрос.']);
            return;
        }

        if ($identity->guest) {
            $event->addResult(['status' => 'unauthorized', 'message' => 'Войдите в аккаунт заново.']);
            return;
        }

        if (!Session::checkToken('post')) {
            $event->addResult(['status' => 'csrf', 'message' => 'Сессия формы устарела. Обновите страницу профиля.']);
            return;
        }

        $phone = trim((string) $app->input->post->getString('phone', ''));
        if ($phone === '' || strlen($phone) > 40) {
            $event->addResult(['status' => 'invalid', 'message' => 'Укажите корректный номер телефона.']);
            return;
        }

        try {
            $userId = (int) $identity->id;
            $session = $app->getSession();
            $currentChallenge = (string) $session->get(self::SESSION_CHALLENGE, '');
            $currentUser = (int) $session->get(self::SESSION_USER, 0);
            $resendAt = (int) $session->get(self::SESSION_RESEND_AT, 0);

            // A two-minute resend cooldown is enforced server-side as well as
            // displayed in the profile. It does not change OTP policy or limits.
            if ($currentChallenge !== '' && $currentUser === $userId && $resendAt > time()) {
                $remaining = $resendAt - time();
                $event->addResult([
                    'status' => 'resend_wait',
                    'retry_after' => $remaining,
                    'message' => 'Повторная отправка будет доступна через ' . $remaining . ' сек.',
                ]);
                return;
            }

            $result = $this->phoneVerificationService()->request(
                $userId,
                $phone,
                (string) $app->input->server->getString('REMOTE_ADDR', '')
            );
            $status = (string) ($result['status'] ?? 'error');
            Log::add(
                'Profile SMS request completed; status=' . $status
                    . '; dispatch_recorded=' . (!empty($result['dispatch_recorded']) ? 'yes' : 'no'),
                $status === 'accepted' ? Log::INFO : Log::WARNING,
                'com_moysrv_sms'
            );

            if (in_array($status, ['accepted', 'unknown'], true) && !empty($result['challenge_id'])) {
                $nextResendAt = time() + 120;
                $session->set(self::SESSION_CHALLENGE, (string) $result['challenge_id']);
                $session->set(self::SESSION_PHONE, $phone);
                $session->set(self::SESSION_USER, $userId);
                $session->set(self::SESSION_RESEND_AT, $nextResendAt);

                $event->addResult([
                    'status' => $status,
                    'challenge_id' => (string) $result['challenge_id'],
                    'resend_at' => $nextResendAt,
                    'message' => $status === 'accepted'
                        ? 'Ожидаем SMS. Модем принял запрос, доставка на телефон ещё не подтверждена.'
                        : 'Результат отправки неизвестен. Если SMS пришло, введите код. Повторный запрос будет доступен через две минуты.',
                ]);
                return;
            }

            $event->addResult([
                'status' => $status,
                'message' => self::requestMessage($status),
            ]);
        } catch (Throwable $e) {
            Log::add(
                'Profile SMS AJAX failed; exception=' . get_class($e),
                Log::ERROR,
                'com_moysrv_sms'
            );
            $event->addResult([
                'status' => 'error',
                'message' => 'Не удалось выполнить запрос SMS. Проверьте состояние MOYSRV SMS.',
            ]);
        }
    }

    public function onUserAfterSave($event): void
    {
        $user = $event->getUser();
        $isNew = $event->getIsNew();
        $success = $event->getSavingResult();

        if (!$success || $isNew || !is_array($user) || (int) ($user['id'] ?? 0) < 1) {
            return;
        }

        $app = Factory::getApplication();
        $identity = $app->getIdentity();
        $userId = (int) $user['id'];

        // Only the signed-in user may manage their own verified numbers.
        if ($identity->guest || (int) $identity->id !== $userId) {
            return;
        }

        $jform = $app->input->post->get('jform', [], 'array');
        $payload = is_array($jform['moysrv_sms'] ?? null) ? $jform['moysrv_sms'] : [];
        $primaryId = (int) ($payload['primary_id'] ?? 0);
        $removeId = (int) ($payload['remove_id'] ?? 0);

        if ($primaryId > 0 || $removeId > 0) {
            try {
                $registry = $this->phoneRegistryService();
                if ($primaryId > 0) {
                    $result = $registry->setPrimary($userId, $primaryId);
                    $app->enqueueMessage(
                        ($result['status'] ?? '') === 'updated' ? 'Основной номер изменён.' : 'Не удалось изменить основной номер.',
                        ($result['status'] ?? '') === 'updated' ? 'message' : 'warning'
                    );
                } else {
                    $result = $registry->remove($userId, $removeId);
                    $status = (string) ($result['status'] ?? 'error');
                    $app->enqueueMessage(
                        match ($status) {
                            'removed' => 'Номер удалён из реестра.',
                            'last_phone' => 'Нельзя удалить последний подтверждённый номер. Сначала подтвердите другой номер.',
                            'not_found' => 'Номер не найден в вашем реестре.',
                            default => 'Не удалось удалить номер.',
                        },
                        $status === 'removed' ? 'message' : 'warning'
                    );
                }
            } catch (Throwable $e) {
                $app->enqueueMessage('Не удалось изменить реестр телефонов. Проверьте журнал Joomla.', 'error');
            }
            return;
        }

        $action = (string) ($payload['action'] ?? '');
        if ($action !== 'confirm') {
            return;
        }

        try {
            $session = $app->getSession();
            $challengeId = (string) $session->get(self::SESSION_CHALLENGE, '');
            $challengeUser = (int) $session->get(self::SESSION_USER, 0);
            $postedChallenge = (string) ($payload['challenge_id'] ?? '');
            $phone = (string) $session->get(self::SESSION_PHONE, '');
            $code = trim((string) ($payload['code'] ?? ''));

            if ($challengeId === '' || $challengeUser !== $userId
                || !hash_equals($challengeId, $postedChallenge)) {
                $app->enqueueMessage('Запрос подтверждения не найден. Начните добавление номера заново.', 'warning');
                return;
            }

            $result = $this->phoneVerificationService()->confirm($userId, $challengeId, $phone, $code);
            $status = (string) ($result['status'] ?? 'error');

            if ($status === 'verified') {
                $session->set(self::SESSION_CHALLENGE, '');
                $session->set(self::SESSION_PHONE, '');
                $session->set(self::SESSION_USER, 0);
                $session->set(self::SESSION_RESEND_AT, 0);
                $app->enqueueMessage('Номер подтверждён и добавлен в защищённый реестр.', 'message');
            } else {
                $app->enqueueMessage(self::confirmMessage($status, $result), 'warning');
            }
        } catch (Throwable $e) {
            $app->enqueueMessage('Не удалось выполнить операцию с телефоном. Проверьте журнал Joomla и состояние MOYSRV SMS.', 'error');
        }
    }

    private function phoneRegistryService(): PhoneRegistryService
    {
        return new PhoneRegistryService(Factory::getContainer()->get(DatabaseInterface::class));
    }

    private function phoneVerificationService(): PhoneVerificationService
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $crypto = (new PhoneCryptoFactory($db))->create();
        $challenges = new OtpChallengeService($db, $crypto);

        return new PhoneVerificationService($challenges, new HuaweiSmsTransport());
    }

    private static function requestMessage(string $status): string
    {
        return match ($status) {
            'denied' => 'Запрос отклонён ограничениями защиты от злоупотреблений. Попробуйте позже.',
            'resend_wait' => 'Подождите завершения двухминутного интервала перед повторной отправкой.',
            'rejected' => 'Модем отклонил отправку SMS.',
            'disabled' => 'Отправка SMS отключена в настройках транспорта.',
            'invalid' => 'Номер телефона имеет неверный формат.',
            default => 'Не удалось создать запрос подтверждения.',
        };
    }

    private static function confirmMessage(string $status, array $result): string
    {
        return match ($status) {
            'wrong_code' => 'Код не подошёл. Осталось попыток: ' . (int) ($result['remaining_attempts'] ?? 0) . '.',
            'locked' => 'Проверка временно заблокирована защитой от подбора.',
            'expired' => 'Срок действия кода истёк. Запросите новый код.',
            'phone_limit' => 'Достигнут лимит в пять подтверждённых номеров.',
            'already_registered' => 'Этот номер уже добавлен в ваш аккаунт.',
            'phone_unavailable' => 'Этот номер уже связан с другим аккаунтом.',
            'phone_mismatch' => 'Номер не совпадает с номером, для которого был выдан код.',
            'dispatch_not_accepted' => 'Статус отправки не позволяет подтвердить этот код.',
            'consumed' => 'Этот код уже использован.',
            default => 'Не удалось подтвердить номер. Запросите новый код.',
        };
    }
}
