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
        $fieldName = 'jform[moysrv_sms]';

        if ($challengeId !== '' && $challengeUser === (int) $identity->id) {
            $html[] = '<h3>Подтверждение номера</h3>';
            $html[] = '<p>Код отправлен на <strong>'
                . htmlspecialchars($challengePhone, ENT_QUOTES, 'UTF-8')
                . '</strong>. Введите шестизначный код и нажмите «Сохранить профиль».</p>';
            $html[] = '<input type="hidden" name="' . $fieldName . '[action]" value="confirm">';
            $html[] = '<input type="hidden" name="' . $fieldName . '[challenge_id]" value="'
                . htmlspecialchars($challengeId, ENT_QUOTES, 'UTF-8') . '">';
            $html[] = '<label class="form-label" for="moysrv-sms-otp">Код из SMS</label>';
            $html[] = '<input class="form-control" id="moysrv-sms-otp" name="'
                . $fieldName . '[code]" type="text" inputmode="numeric" pattern="[0-9]{6}"'
                . ' minlength="6" maxlength="6" autocomplete="one-time-code" required>';
        } elseif (count($rows) < 5) {
            $html[] = '<h3>Добавить номер</h3>';
            $html[] = '<label class="form-label" for="moysrv-sms-phone">Номер телефона в международном формате</label>';
            $html[] = '<input class="form-control" id="moysrv-sms-phone" name="'
                . $fieldName . '[phone]" type="tel" autocomplete="tel" maxlength="40"'
                . ' placeholder="+79991234567">';
            $html[] = '<button class="btn btn-outline-primary mt-2" type="submit"'
                . ' name="' . $fieldName . '[action]" value="request">Отправить код подтверждения</button>';
        } else {
            $html[] = '<div class="alert alert-info">Достигнут лимит в пять подтверждённых номеров.</div>';
        }

        return implode("\n", $html);
    }
}
