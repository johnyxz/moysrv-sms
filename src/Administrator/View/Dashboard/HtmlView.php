<?php
/**
 * MOYSRV SMS administrator dashboard view.
 *
 * SPDX-License-Identifier: GPL-2.0-or-later
 */
namespace MOYSRV\\Sms\\Administrator\\View\\Dashboard;

\\defined('_JEXEC') or die;

use Joomla\\CMS\\Factory;
use Joomla\\CMS\\MVC\\View\\HtmlView as BaseHtmlView;
use Joomla\\Database\\DatabaseInterface;
use MOYSRV\\Sms\\Administrator\\Service\\Diagnostics;
use RuntimeException;

final class HtmlView extends BaseHtmlView
{
    /** @var array<string, mixed> */
    protected $report = [];

    public function display($tpl = null): void
    {
        $app = Factory::getApplication();
        if (!$app->getIdentity()->authorise('core.manage', 'com_moysrv_sms')) {
            throw new RuntimeException('Недостаточно прав для управления MOYSRV SMS.', 403);
        }

        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $this->report = (new Diagnostics($db))->getReport();

        parent::display($tpl);
    }
}
