<?php
/**
 * MOYSRV SMS user phone view.
 *
 * SPDX-License-Identifier: GPL-2.0-or-later
 */
declare(strict_types=1);

namespace MOYSRV\Sms\Site\View\Phone;

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\Database\DatabaseInterface;
use MOYSRV\Sms\Security\PhoneCrypto;
use Throwable;

final class HtmlView extends BaseHtmlView
{
    public bool $authenticated = false;
    public array $phones = [];
    public ?string $registryError = null;
    public string $challengeId = '';
    public string $challengePhone = '';

    public function display($tpl = null): void
    {
        $app = Factory::getApplication();
        $identity = $app->getIdentity();
        $this->authenticated = !$identity->guest;

        if ($this->authenticated) {
            $session = $app->getSession();
            $challengeUser = (int) $session->get('com_moysrv_sms.challenge_user', 0);
            if ($challengeUser === (int) $identity->id) {
                $this->challengeId = (string) $session->get('com_moysrv_sms.challenge_id', '');
                $this->challengePhone = (string) $session->get('com_moysrv_sms.challenge_phone', '');
            }

            try {
                $db = Factory::getContainer()->get(DatabaseInterface::class);
                $crypto = Factory::getContainer()->get(PhoneCrypto::class);
                $table = $db->quoteName($db->replacePrefix('#__moysrv_sms_phones'));
                $rows = $db->setQuery(
                    'SELECT id, phone_ciphertext, is_primary, verified_at, created_at FROM ' . $table
                    . ' WHERE user_id = ' . (int) $identity->id
                    . ' AND verified_at IS NOT NULL ORDER BY is_primary DESC, id ASC'
                )->loadAssocList();

                foreach ($rows as $row) {
                    $this->phones[] = [
                        'id' => (int) $row['id'],
                        'phone' => $crypto->decryptPhone((string) $row['phone_ciphertext']),
                        'primary' => (int) $row['is_primary'] === 1,
                        'verified_at' => (string) $row['verified_at'],
                    ];
                }
            } catch (Throwable $e) {
                $this->registryError = 'Не удалось прочитать реестр ваших телефонов.';
                $this->phones = [];
            }
        }

        parent::display($tpl);
    }
}
