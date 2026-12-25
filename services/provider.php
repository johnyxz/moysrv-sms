<?php
/**
 * MOYSRV SMS Joomla component service provider.
 *
 * SPDX-License-Identifier: GPL-2.0-or-later
 */
\\defined('_JEXEC') or die;

// Joomla's component PSR-4 map covers the Administrator namespace only.
// These shared domain classes use the root MOYSRV\\Sms namespace, so load
// them explicitly from the installed component directory.
$sharedSource = dirname(__DIR__) . '/src';
foreach ([
    '/Security/PhoneCrypto.php',
    '/Security/PhoneCryptoFactory.php',
    '/Security/PhoneRegistryService.php',
    '/Security/OtpPolicy.php',
    '/Security/OtpChallengeService.php',
    '/Security/PhoneVerificationService.php',
    '/Transport/HuaweiSmsResult.php',
    '/Transport/HuaweiSmsTransport.php',
] as $sharedFile) {
    require_once $sharedSource . $sharedFile;
}

use Joomla\\CMS\\Dispatcher\\ComponentDispatcherFactoryInterface;
use Joomla\\CMS\\Extension\\ComponentInterface;
use Joomla\\CMS\\Extension\\MVCComponent;
use Joomla\\CMS\\Extension\\Service\\Provider\\ComponentDispatcherFactory as ComponentDispatcherFactoryProvider;
use Joomla\\CMS\\Extension\\Service\\Provider\\MVCFactory as MVCFactoryProvider;
use Joomla\\CMS\\MVC\\Factory\\MVCFactoryInterface;
use Joomla\\Database\\DatabaseInterface;
use Joomla\\DI\\Container;
use Joomla\\DI\\ServiceProviderInterface;
use MOYSRV\\Sms\\Security\\PhoneCrypto;
use MOYSRV\\Sms\\Security\\PhoneCryptoFactory;
use MOYSRV\\Sms\\Security\\PhoneRegistryService;
use MOYSRV\\Sms\\Security\\OtpChallengeService;
use MOYSRV\\Sms\\Security\\PhoneVerificationService;
use MOYSRV\\Sms\\Transport\\HuaweiSmsTransport;

return new class () implements ServiceProviderInterface {
    public function register(Container $container): void
    {
        $componentNamespace = '\\\\MOYSRV\\\\Sms';

        $container->registerServiceProvider(new MVCFactoryProvider($componentNamespace));
        $container->registerServiceProvider(new ComponentDispatcherFactoryProvider($componentNamespace));

        $container->set(
            PhoneCryptoFactory::class,
            static fn (Container $container): PhoneCryptoFactory =>
                new PhoneCryptoFactory($container->get(DatabaseInterface::class))
        );

        // Runtime resolution only loads the persisted key. It never creates
        // a replacement if the crypto row is missing.
        $container->set(
            PhoneCrypto::class,
            static fn (Container $container): PhoneCrypto =>
                $container->get(PhoneCryptoFactory::class)->create()
        );

        $container->set(
            PhoneRegistryService::class,
            static fn (Container $container): PhoneRegistryService =>
                new PhoneRegistryService($container->get(DatabaseInterface::class))
        );

        $container->set(
            HuaweiSmsTransport::class,
            static fn (): HuaweiSmsTransport => new HuaweiSmsTransport(
                lockFile: JPATH_CACHE . '/moysrv-sms-huawei.lock'
            )
        );

        $container->set(
            OtpChallengeService::class,
            static fn (Container $container): OtpChallengeService =>
                new OtpChallengeService(
                    $container->get(DatabaseInterface::class),
                    $container->get(PhoneCrypto::class)
                )
        );

        $container->set(
            PhoneVerificationService::class,
            static fn (Container $container): PhoneVerificationService =>
                new PhoneVerificationService(
                    $container->get(OtpChallengeService::class),
                    $container->get(HuaweiSmsTransport::class)
                )
        );

        $container->set(
            ComponentInterface::class,
            static function (Container $container): MVCComponent {
                $component = new MVCComponent(
                    $container->get(ComponentDispatcherFactoryInterface::class)
                );
                $component->setMVCFactory($container->get(MVCFactoryInterface::class));

                return $component;
            }
        );
    }
};
