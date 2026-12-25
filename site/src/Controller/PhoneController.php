<?php
/**
 * Authenticated phone ownership workflow.
 *
 * SPDX-License-Identifier: GPL-2.0-or-later
 */
declare(strict_types=1);

namespace MOYSRV\Sms\Site\Controller;

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use MOYSRV\Sms\Security\PhoneVerificationService;
use RuntimeException;
use Throwable;

final class PhoneController extends BaseController
{
    private const SESSION_CHALLENGE = 'com_moysrv_sms.challenge_id';
    private const SESSION_PHONE = 'com_moysrv_sms.challenge_phone';
    private const SESSION_USER = 'com_moysrv_sms.challenge_user';

    public function request(): void
    {
        $app = Factory::getApplication();
        $this->requirePostAndUser();

        $session = $app->getSession();
        // A new request supersedes any previous pending challenge in this session.
        $session->set(self::SESSION_CHALLENGE, '');
        $session->set(self::SESSION_PHONE, '');
        $session->set(self::SESSION_USER, 0);

        $phone = trim($app->input->post->getString('phone', ''));
        if ($phone === '' || strlen($phone) > 40) {
            $app->enqueueMessage('Укажите корректный номер телефона.', 'warning');
            $this->goBack();
            return;
        }

        try {
            $service = Factory::getContainer()->get(PhoneVerificationService::class);
            $result = $service->request(
                (int) $app->getIdentity()->id,
                $phone,
                (string) $app->input->server->getString('REMOTE_ADDR', '')
            );

            $status = (string) ($result['status'] ?? 'error');
            if (in_array($status, ['accepted', 'unknown'], true) && !empty($result['challenge_id'])) {
                $session = $app->getSession();
                $session->set(self::SESSION_CHALLENGE, (string) $result['challenge_id']);
                $session->set(self::SESSION_PHONE, $phone);
                $session->set(self::SESSION_USER, (int) $app->getIdentity()->id);

                $app->enqueueMessage(
                    $status === 'accepted'
                        ? 'Запрос принят модемом. Введите код из SMS; принятие модемом ещё не подтверждает доставку.'
                        : 'Результат отправки неизвестен. Если SMS пришло, введите код. Повторная отправка автоматически не выполняется.',
                    $status === 'accepted' ? 'message' : 'warning'
                );
            } else {
                $app->enqueueMessage(self::requestErrorMessage($status), 'warning');
            }
        } catch (Throwable $e) {
            $app->enqueueMessage('Не удалось создать запрос подтверждения. Проверьте состояние MOYSRV SMS.', 'error');
        }

        $this->goBack();
    }

    public function confirm(): void
    {
        $app = Factory::getApplication();
        $this->requirePostAndUser();

        $session = $app->getSession();
        $userId = (int) $app->getIdentity()->id;
        $challengeId = (string) $session->get(self::SESSION_CHALLENGE, '');
        $challengeUser = (int) $session->get(self::SESSION_USER, 0);
        $phone = (string) $session->get(self::SESSION_PHONE, '');
        $postedChallenge = $app->input->post->getString('challenge_id', '');
        $code = trim($app->input->post->getString('code', ''));

        if ($challengeId === '' || $challengeUser !== $userId
            || !hash_equals($challengeId, $postedChallenge)) {
            $app->enqueueMessage('Запрос подтверждения не найден. Начните добавление номера заново.', 'warning');
            $this->goBack();
            return;
        }

        try {
            $service = Factory::getContainer()->get(PhoneVerificationService::class);
            $result = $service->confirm($userId, $challengeId, $phone, $code);
            $status = (string) ($result['status'] ?? 'error');

            if ($status === 'verified') {
                $session->set(self::SESSION_CHALLENGE, '');
                $session->set(self::SESSION_PHONE, '');
                $session->set(self::SESSION_USER, 0);
                $app->enqueueMessage('Номер успешно подтверждён и сохранён в защищённом реестре.', 'message');
            } else {
                $app->enqueueMessage(self::confirmErrorMessage($status, $result), 'warning');
            }
        } catch (Throwable $e) {
            $app->enqueueMessage('Не удалось подтвердить номер. Попробуйте позже или проверьте журнал Joomla.', 'error');
        }

        $this->goBack();
    }

    private function requirePostAndUser(): void
    {
        $app = Factory::getApplication();

        if (strtoupper($app->input->getMethod()) !== 'POST') {
            throw new RuntimeException('Метод запроса не поддерживается.', 405);
        }

        if (!Session::checkToken('post')) {
            throw new RuntimeException('Недействительный или истёкший CSRF-токен.', 403);
        }

        if ($app->getIdentity()->guest) {
            throw new RuntimeException('Для управления телефоном необходимо войти в Joomla.', 401);
        }
    }

    private function goBack(): void
    {
        Factory::getApplication()->redirect(Route::_('index.php?option=com_moysrv_sms&view=phone', false));
    }

    private static function requestErrorMessage(string $status): string
    {
        return match ($status) {
            'denied' => 'Запрос отклонён ограничениями защиты от злоупотреблений. Попробуйте позже.',
            'rejected' => 'Модем отклонил отправку SMS.',
            'disabled' => 'Отправка SMS отключена в настройках транспорта.',
            default => 'Не удалось отправить запрос подтверждения.',
        };
    }

    private static function confirmErrorMessage(string $status, array $result): string
    {
        return match ($status) {
            'wrong_code' => 'Код не подошёл. Осталось попыток: ' . (int) ($result['remaining_attempts'] ?? 0) . '.',
            'locked' => 'Проверка временно заблокирована защитой от подбора.',
            'expired' => 'Срок действия кода истёк. Запросите новый код.',
            'phone_limit' => 'Достигнут лимит: не более пяти подтверждённых номеров на аккаунт.',
            'already_registered' => 'Этот номер уже добавлен в ваш аккаунт.',
            'phone_unavailable' => 'Этот номер уже связан с другим аккаунтом.',
            'phone_mismatch' => 'Номер не совпадает с номером, для которого был выдан код.',
            'dispatch_not_accepted' => 'Статус отправки не позволяет подтвердить этот код.',
            'consumed' => 'Этот код уже использован.',
            default => 'Не удалось подтвердить номер. Запросите новый код.',
        };
    }
}
