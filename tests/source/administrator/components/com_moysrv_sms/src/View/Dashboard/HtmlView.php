<?php
namespace MOYSRV\Sms\Administrator\View\Dashboard;

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\Database\DatabaseInterface;
use MOYSRV\Sms\Administrator\Service\Diagnostics;
use MOYSRV\Sms\Administrator\Service\PhoneRegistry;
use MOYSRV\Sms\Security\PhoneCryptoFactory;
use RuntimeException;

final class HtmlView extends BaseHtmlView
{
    protected $report = [];
    protected $phones = [];

    public function display($tpl = null): void
    {
        $app = Factory::getApplication();
        if (!$app->getIdentity()->authorise('core.manage', 'com_moysrv_sms')) {
            throw new RuntimeException('Недостаточно прав для управления MOYSRV SMS.', 403);
        }

        $container = Factory::getContainer();
        $db = $container->get(DatabaseInterface::class);
        $this->report = (new Diagnostics($db))->getReport();
        try {
            // The component provider has its own service scope. Build the
            // crypto service from Joomla's application DB connection instead
            // of resolving it from the global container.
            $crypto = (new PhoneCryptoFactory($db))->create();
            $this->phones = (new PhoneRegistry($db, $crypto))->listRecent();
        } catch (\Throwable $e) {
            $this->phones = [
                'rows' => [],
                'error' => 'Не удалось инициализировать расшифровку реестра телефонов. Проверьте таблицу и мастер-секрет MOYSRV SMS.',
            ];
        }

        parent::display($tpl);
    }
}
