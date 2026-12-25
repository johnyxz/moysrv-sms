<?php
/**
 * Inline verified-phone manager rendered inside com_users.profile.
 * SPDX-License-Identifier: GPL-2.0-or-later
 */
declare(strict_types=1);

namespace MOYSRV\Plugin\User\Moysrvphones\Field;

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Form\FormField;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\Database\DatabaseInterface;
use MOYSRV\Sms\Security\PhoneCryptoFactory;
use Throwable;

final class MoysrvphonesField extends FormField
{
    protected $type = 'Moysrvphones';

    protected function getInput(): string
    {
        $app = Factory::getApplication();
        $identity = $app->getIdentity();
        if ($identity->guest) {
            return '<p>Для управления номерами войдите в аккаунт.</p>';
        }

        $html = [];
        $html[] = '<div class="alert alert-info">Номер считается подтверждённым только после проверки кода из SMS. '
            . 'Обычное поле телефона Joomla само по себе подтверждением не является.</div>';

        try {
            $db = Factory::getContainer()->get(DatabaseInterface::class);
            $crypto = (new PhoneCryptoFactory($db))->create();
            $table = $db->quoteName($db->replacePrefix('#__moysrv_sms_phones'));
            $rows = $db->setQuery(
                'SELECT id, phone_ciphertext, is_primary, verified_at FROM ' . $table
                . ' WHERE user_id = ' . (int) $identity->id
                . ' AND verified_at IS NOT NULL ORDER BY is_primary DESC, id ASC'
            )->loadAssocList();

            $html[] = '<h3>Мои подтверждённые номера (' . count($rows) . '/5)</h3>';
            if (!$rows) {
                $html[] = '<p>Подтверждённых номеров пока нет.</p>';
            } else {
                $html[] = '<ul class="list-group mb-3">';
                foreach ($rows as $row) {
                    $phone = htmlspecialchars(
                        $crypto->decryptPhone((string) $row['phone_ciphertext']),
                        ENT_QUOTES,
                        'UTF-8'
                    );
                    $phoneId = (int) $row['id'];
                    $isPrimary = (int) $row['is_primary'] === 1;
                    $label = $isPrimary ? 'Основной' : 'Подтверждён';
                    $html[] = '<li class="list-group-item d-flex flex-wrap justify-content-between align-items-center gap-2">'
                        . '<span>' . $phone . ' <span class="badge bg-success">' . $label . '</span></span>';
                    $html[] = '<span class="d-flex flex-wrap gap-2">';
                    if (!$isPrimary) {
                        $html[] = '<button class="btn btn-sm btn-outline-primary" type="submit" name="jform[moysrv_sms][primary_id]" value="'
                            . $phoneId . '">Сделать основным</button>';
                    }
                    if (count($rows) > 1) {
                        $html[] = '<button class="btn btn-sm btn-outline-danger" type="submit" name="jform[moysrv_sms][remove_id]" value="'
                            . $phoneId . '" onclick="return confirm(\'Удалить этот подтверждённый номер?\')">Удалить</button>';
                    }
                    $html[] = '</span></li>';
                }
                $html[] = '</ul>';
            }
        } catch (Throwable $e) {
            return '<div class="alert alert-danger">Не удалось прочитать защищённый реестр телефонов. '
                . 'Добавление номера временно недоступно.</div>';
        }

        $session = $app->getSession();
        $challengeId = (string) $session->get('plg_user_moysrvphones.challenge_id', '');
        $challengePhone = (string) $session->get('plg_user_moysrvphones.challenge_phone', '');
        $challengeUser = (int) $session->get('plg_user_moysrvphones.challenge_user', 0);
        $resendAt = (int) $session->get('plg_user_moysrvphones.resend_at', 0);
        $hasChallenge = $challengeId !== '' && $challengeUser === (int) $identity->id;
        $fieldName = 'jform[moysrv_sms]';
        $token = Session::getFormToken();
        $ajaxUrl = Route::_('index.php?option=com_ajax&plugin=moysrvphones&group=user&format=json', false);

        if ($hasChallenge) {
            $html[] = '<h3>Подтверждение номера</h3>';
            $html[] = '<p>Ожидаем SMS для номера <strong>'
                . htmlspecialchars($challengePhone, ENT_QUOTES, 'UTF-8')
                . '</strong>. Если сообщение не придёт, повторный запрос можно будет отправить через две минуты после предыдущего.</p>';
        } elseif (count($rows) < 5) {
            $html[] = '<h3>Добавить номер</h3>';
        }

        if ($hasChallenge || count($rows) < 5) {
            $html[] = '<label class="form-label" for="moysrv-sms-phone">Номер телефона в международном формате</label>';
            $html[] = '<input class="form-control" id="moysrv-sms-phone" type="tel" autocomplete="tel" maxlength="40"'
                . ' value="' . htmlspecialchars($hasChallenge ? $challengePhone : '', ENT_QUOTES, 'UTF-8') . '"'
                . ' placeholder="+79991234567">';
            $html[] = '<button class="btn btn-outline-primary mt-2" id="moysrv-sms-request" type="button"'
                . ' data-has-challenge="' . ($hasChallenge ? '1' : '0') . '"'
                . ' data-resend-at="' . ($hasChallenge ? $resendAt : 0) . '"'
                . ' data-ajax-url="' . htmlspecialchars($ajaxUrl, ENT_QUOTES, 'UTF-8') . '">'
                . ($hasChallenge ? 'Отправить код повторно' : 'Отправить код подтверждения') . '</button>';
            $html[] = '<p id="moysrv-sms-countdown" class="form-text" role="status" aria-live="polite"'
                . ($hasChallenge ? '' : ' hidden') . '></p>';
            $html[] = '<div id="moysrv-sms-feedback" class="alert mt-2" role="status" aria-live="polite"'
                . ($hasChallenge ? '' : ' hidden') . '>'
                . ($hasChallenge ? 'Ожидаем SMS. Доставка сообщения пока не подтверждена.' : '') . '</div>';

            $disabled = $hasChallenge ? '' : ' disabled';
            $hidden = $hasChallenge ? '' : ' hidden';
            $html[] = '<div id="moysrv-sms-confirmation"' . $hidden . '>';
            $html[] = '<input type="hidden" name="' . $fieldName . '[action]" value="confirm"' . $disabled . '>';
            $html[] = '<input type="hidden" id="moysrv-sms-challenge" name="' . $fieldName . '[challenge_id]" value="'
                . ($hasChallenge ? htmlspecialchars($challengeId, ENT_QUOTES, 'UTF-8') : '') . '"' . $disabled . '>';
            $html[] = '<label class="form-label" for="moysrv-sms-otp">Код из SMS</label>';
            $html[] = '<input class="form-control" id="moysrv-sms-otp" name="'
                . $fieldName . '[code]" type="text" inputmode="numeric" pattern="[0-9]{6}"'
                . ' minlength="6" maxlength="6" autocomplete="one-time-code"'
                . ($hasChallenge ? ' required' : ' disabled') . '>';
            $html[] = '</div>';

            $script = <<<'JS'
(function () {
    const init = function () {
        const button = document.getElementById('moysrv-sms-request');
        if (!button || button.dataset.bound === '1') return;
        button.dataset.bound = '1';

        const phone = document.getElementById('moysrv-sms-phone');
        const feedback = document.getElementById('moysrv-sms-feedback');
        const confirmation = document.getElementById('moysrv-sms-confirmation');
        const challenge = document.getElementById('moysrv-sms-challenge');
        const otp = document.getElementById('moysrv-sms-otp');
        const countdown = document.getElementById('moysrv-sms-countdown');
        const tokenName = document.getElementById('moysrv-sms-token-name').value;
        const tokenValue = document.getElementById('moysrv-sms-token-value').value;
        let cooldownUntil = Number(button.dataset.resendAt || 0);

        const updateCountdown = function () {
            const remaining = Math.max(0, Math.ceil(cooldownUntil - Date.now() / 1000));
            if (remaining > 0) {
                button.disabled = true;
                countdown.hidden = false;
                const minutes = Math.floor(remaining / 60);
                const seconds = remaining % 60;
                countdown.textContent = 'Повторная отправка через '
                    + String(minutes).padStart(2, '0') + ':'
                    + String(seconds).padStart(2, '0');
            } else {
                button.disabled = false;
                if (button.dataset.hasChallenge === '1') {
                    countdown.hidden = false;
                    countdown.textContent = 'Две минуты прошли. Можно запросить новый код.';
                } else {
                    countdown.hidden = true;
                }
            }
        };

        updateCountdown();
        window.setInterval(updateCountdown, 1000);

        button.addEventListener('click', async function () {
            if (button.disabled) return;
            feedback.hidden = false;
            feedback.className = 'alert alert-info mt-2';
            feedback.textContent = 'Отправляем запрос…';

            if (!phone.value.trim() || phone.value.length > 40) {
                feedback.className = 'alert alert-warning mt-2';
                feedback.textContent = 'Укажите корректный номер телефона.';
                return;
            }

            button.disabled = true;
            const body = new FormData();
            body.append('phone', phone.value.trim());
            body.append(tokenName, tokenValue);

            try {
                const response = await fetch(button.dataset.ajaxUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {'X-Requested-With': 'XMLHttpRequest'},
                    body: body
                });
                const payload = await response.json();
                const result = Array.isArray(payload.data) ? payload.data[0] : payload.data;
                if (!response.ok || !result || typeof result.status !== 'string') {
                    throw new Error('Invalid AJAX response');
                }

                feedback.textContent = result.message || 'Запрос обработан.';
                if (result.status === 'accepted' || result.status === 'unknown') {
                    challenge.value = result.challenge_id || '';
                    if (!challenge.value) throw new Error('Challenge ID missing');
                    confirmation.hidden = false;
                    confirmation.querySelectorAll('input').forEach(function (input) {
                        input.disabled = false;
                    });
                    otp.required = true;
                    button.dataset.hasChallenge = '1';
                    button.textContent = 'Отправить код повторно';
                    phone.value = phone.value.trim();
                    cooldownUntil = Number(result.resend_at || (Date.now() / 1000 + 120));
                    button.dataset.resendAt = String(cooldownUntil);
                    countdown.hidden = false;
                    updateCountdown();
                    otp.focus();
                    feedback.className = result.status === 'accepted'
                        ? 'alert alert-info mt-2'
                        : 'alert alert-warning mt-2';
                } else {
                    if (Number(result.retry_after) > 0) {
                        cooldownUntil = Date.now() / 1000 + Number(result.retry_after);
                        updateCountdown();
                    } else {
                        button.disabled = false;
                    }
                    feedback.className = 'alert alert-warning mt-2';
                }
            } catch (error) {
                // Keep the current challenge usable and prevent a rapid duplicate
                // if the server processed the request but its response was lost.
                cooldownUntil = Math.max(cooldownUntil, Date.now() / 1000 + 120);
                button.dataset.resendAt = String(cooldownUntil);
                updateCountdown();
                feedback.className = 'alert alert-warning mt-2';
                feedback.textContent = 'Ответ сервера не получен. Запрос мог быть принят. Не отправляйте повторно раньше чем через две минуты; обновите профиль, чтобы восстановить состояние запроса.';
            }
        });
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init, {once: true});
    } else {
        init();
    }
})();
JS;
            $app->getDocument()->addScriptDeclaration($script);

            $html[] = '<input type="hidden" id="moysrv-sms-token-name" value="'
                . htmlspecialchars($token, ENT_QUOTES, 'UTF-8') . '">';
            $html[] = '<input type="hidden" id="moysrv-sms-token-value" value="1">';
        } else {
            $html[] = '<div class="alert alert-info">Достигнут лимит в пять подтверждённых номеров.</div>';
        }

        return implode("\n", $html);
    }
}
