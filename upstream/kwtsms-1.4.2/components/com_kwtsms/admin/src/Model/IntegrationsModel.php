<?php
/**
 * @package     kwtSMS for Joomla
 * @copyright   Copyright (C) 2025 kwtSMS. All rights reserved.
 * @license     GNU General Public License version 2 or later; see LICENSE
 */

namespace KwtSMS\Component\Kwtsms\Administrator\Model;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Filter\InputFilter;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;
use KwtSMS\Component\Kwtsms\Administrator\Service\SettingsService;
use KwtSMS\Component\Kwtsms\Administrator\Service\UserPhone; // phone field name cleaning

/**
 * Integrations model for com_kwtsms.
 */
final class IntegrationsModel extends BaseDatabaseModel
{
	/**
	 * Get integration configuration for all supported integrations.
	 *
	 * @return array<string, mixed>
	 */
	public function getIntegrations(): array
	{
		try {
			$settings = new SettingsService($this->getDatabase(), Factory::getApplication()->get('secret', ''));

			return [
				'virtuemart' => [
					'enabled'    => $settings->get('integration_vm_enabled', '0') === '1',
					'events'     => [
						'order_new'           => $settings->get('integration_vm_order_new_enabled', '0') === '1',
						'order_status_update' => $settings->get('integration_vm_order_status_enabled', '0') === '1',
					],
					'recipients' => [
						'customer' => $settings->get('integration_vm_notify_customer', '1') === '1',
						'admin'    => $settings->get('integration_vm_notify_admin', '0') === '1',
					],
				],
				// Joomla users card (welcome SMS, admin alert, phone field name)
				'users' => [
					'welcome'     => $settings->get('integration_user_welcome', '0') === '1',
					'notify_admin' => $settings->get('integration_user_notify_admin', '0') === '1',
					'phone_field' => $settings->get('integration_user_phone_field', 'phone') ?: 'phone',
				],
			];
		} catch (\Throwable $e) {
			return [
				'virtuemart' => [
					'enabled'    => false,
					'events'     => ['order_new' => false, 'order_status_update' => false],
					'recipients' => ['customer' => true, 'admin' => false],
				],
				'users' => ['welcome' => false, 'notify_admin' => false, 'phone_field' => 'phone'],
			];
		}
	}

	/**
	 * Save integration settings.
	 *
	 * @param array<string, mixed> $data Raw POST data
	 */
	public function saveIntegrations(array $data): bool
	{
		try {
			$filter   = InputFilter::getInstance();
			$settings = new SettingsService($this->getDatabase(), Factory::getApplication()->get('secret', ''));

			$settings->set('integration_vm_enabled', ($data['integration_vm_enabled'] ?? 0) ? '1' : '0');
			$settings->set('integration_vm_order_new_enabled', ($data['integration_vm_order_new'] ?? 0) ? '1' : '0');
			$settings->set('integration_vm_order_status_enabled', ($data['integration_vm_order_status'] ?? 0) ? '1' : '0');
			$settings->set('integration_vm_notify_customer', ($data['integration_vm_customer'] ?? 0) ? '1' : '0');
			$settings->set('integration_vm_notify_admin', ($data['integration_vm_admin'] ?? 0) ? '1' : '0');
			// Joomla users card settings
			$settings->set('integration_user_welcome', ($data['integration_user_welcome'] ?? 0) ? '1' : '0');
			$settings->set('integration_user_notify_admin', ($data['integration_user_notify_admin'] ?? 0) ? '1' : '0');
			$settings->set('integration_user_phone_field', UserPhone::cleanFieldName((string) ($data['integration_user_phone_field'] ?? 'phone')));

			return true;
		} catch (\Throwable $e) {
			return false;
		}
	}
}
