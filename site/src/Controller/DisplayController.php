<?php
/**
 * MOYSRV SMS site display controller.
 *
 * SPDX-License-Identifier: GPL-2.0-or-later
 */
declare(strict_types=1);

namespace MOYSRV\Sms\Site\Controller;

\defined('_JEXEC') or die;

use Joomla\CMS\MVC\Controller\BaseController;

final class DisplayController extends BaseController
{
    public function display($cachable = false, $urlparams = []): void
    {
        $view = $this->getView('phone', 'html');
        $view->display();
    }
}
