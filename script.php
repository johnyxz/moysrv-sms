<?php
/**
 * MOYSRV SMS component installer.
 *
 * SPDX-License-Identifier: GPL-2.0-or-later
 */
\defined('_JEXEC') or die;

// The extension namespace map is not guaranteed to be registered while the
// installer is executing from its temporary package directory.
require_once __DIR__ . '/src/Security/PhoneCrypto.php';
require_once __DIR__ . '/src/Security/PhoneCryptoFactory.php';

use Joomla\CMS\Installer\InstallerAdapter;
use Joomla\CMS\Installer\InstallerScriptInterface;
use Joomla\Database\DatabaseInterface;
use MOYSRV\Sms\Security\PhoneCryptoFactory;

return new class () implements InstallerScriptInterface {
    public function install(InstallerAdapter $adapter): bool
    {
        // Joomla runs the manifest install SQL before this callback.
        $this->initializeCrypto();
        return true;
    }

    public function update(InstallerAdapter $adapter): bool
    {
        // Validate existing key only; updates never generate or rotate it.
        $this->loadExistingCrypto();
        return true;
    }

    public function uninstall(InstallerAdapter $adapter): bool
    {
        // The manifest uninstall SQL removes component data, including key.
        return true;
    }

    public function preflight(string $type, InstallerAdapter $adapter): bool
    {
        return true;
    }

    public function postflight(string $type, InstallerAdapter $adapter): bool
    {
        return true;
    }

    private function initializeCrypto(): void
    {
        $db = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);
        (new PhoneCryptoFactory($db))->initialize();
    }

    private function loadExistingCrypto(): void
    {
        $db = \Joomla\CMS\Factory::getContainer()->get(DatabaseInterface::class);
        (new PhoneCryptoFactory($db))->create();
    }
};
