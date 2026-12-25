<?php
namespace MOYSRV\Sms\Administrator\View\Dashboard;

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Log\Log;
use Joomla\Database\DatabaseInterface;
use MOYSRV\Sms\Administrator\Service\Diagnostics;
use MOYSRV\Sms\Administrator\Service\PhoneRegistry;
use MOYSRV\Sms\Security\PhoneCrypto;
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
            $this->phones = (new PhoneRegistry($db, $container->get(PhoneCrypto::class)))->listRecent();
        } catch (\Throwable $e) {
            Log::add(
                'MOYSRV SMS phone registry initialization failed: '
                . $e::class . ': ' . $e->getMessage(),
                Log::ERROR,
                'com_moysrv_sms'
            );

            $this->phones = [
                'rows' => [],
                'error' => 'Не удалось загрузить криптографический ключ. Подробности записаны в журнал Joomla.',
            ];
        }

        parent::display($tpl);
    }
}
