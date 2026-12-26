<?php
/**
 * MOYSRV verified-phone profile plugin service provider.
 * SPDX-License-Identifier: GPL-2.0-or-later
 */
defined('_JEXEC') or die;

use Joomla\CMS\Extension\PluginInterface;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\DI\Container;
use Joomla\DI\ServiceProviderInterface;
use Joomla\Event\DispatcherInterface;
use MOYSRV\Plugin\User\Moysrvphones\Extension\Moysrvphones;

return new class implements ServiceProviderInterface
{
    public function register(Container $container): void
    {
        $container->set(
            PluginInterface::class,
            static function (Container $container): PluginInterface {
                return new Moysrvphones(
                    $container->get(DispatcherInterface::class),
                    (array) PluginHelper::getPlugin('user', 'moysrvphones')
                );
            }
        );
    }
};
