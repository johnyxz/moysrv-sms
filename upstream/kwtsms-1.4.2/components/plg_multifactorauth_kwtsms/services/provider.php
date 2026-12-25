<?php
/**
 * FILE:      src/plg_multifactorauth_kwtsms/services/provider.php
 * AUTHOR:    kwtSMS integration
 * WHAT:      Service provider that builds the kwtSMS MFA plugin.
 * WHY:       Joomla 4+ plugins are created through a service provider.
 * USAGE:     Loaded by Joomla when the plugin is enabled.
 * DEPENDS:   Same pattern as plg_system_kwtsms/services/provider.php.
 *
 * @package     kwtSMS for Joomla
 * @copyright   Copyright (C) 2025 kwtSMS. All rights reserved.
 * @license     GNU General Public License version 2 or later; see LICENSE
 */

defined('_JEXEC') or die;

use Joomla\CMS\Extension\PluginInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\DI\Container;
use Joomla\DI\ServiceProviderInterface;
use Joomla\Event\DispatcherInterface;
use KwtSMS\Plugin\Multifactorauth\Kwtsms\Extension\Kwtsms;

return new class implements ServiceProviderInterface {

    public function register(Container $container): void
    {
        $container->set(
            PluginInterface::class,
            function (Container $container): PluginInterface {
                $dispatcher = $container->get(DispatcherInterface::class);
                $plugin     = new Kwtsms(
                    $dispatcher,
                    (array) PluginHelper::getPlugin('multifactorauth', 'kwtsms')
                );
                $plugin->setApplication(Factory::getApplication());

                return $plugin;
            }
        );
    }
};
