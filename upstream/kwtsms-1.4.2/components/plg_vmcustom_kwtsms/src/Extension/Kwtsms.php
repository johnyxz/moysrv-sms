<?php
/**
 * @package     kwtSMS for Joomla
 * @copyright   Copyright (C) 2025 kwtSMS. All rights reserved.
 * @license     GNU General Public License version 2 or later; see LICENSE
 */

namespace KwtSMS\Plugin\Vmcustom\Kwtsms\Extension;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\LanguageFactoryInterface;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\Database\DatabaseInterface;
use Joomla\Event\Event;
use Joomla\Event\SubscriberInterface;
use KwtSMS\Component\Kwtsms\Administrator\Service\NameCleaner;
use KwtSMS\Component\Kwtsms\Administrator\Service\OtpService;
use KwtSMS\Component\Kwtsms\Administrator\Service\SmsService;

/**
 * kwtSMS VirtueMart plugin.
 * Sends SMS notifications for new orders and order status changes.
 */
class Kwtsms extends CMSPlugin implements SubscriberInterface
{
    private const THREE_DECIMALS = ['BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND'];

    /** Orders a day that send an admin alert, so a flood of fake orders cannot use up the credits. */
    private const ADMIN_ALERTS_PER_DAY = 200;

    /** True once this request is placing an order that gets its own "order received" SMS. */
    private bool $inCheckout = false;

    /** @var array<int, array{old: string, status: string, data: object}> Status changes of this request, by order. */
    private array $pending = [];

    private ?SmsService $service = null;

    /**
     * The names are the ones VirtueMart triggers. A subscriber only hears what it lists here.
     *
     * @return array<string, string>
     */
    #[\Override]
    public static function getSubscribedEvents(): array
    {
        return [
            'plgVmOnUserOrder'          => 'onCreateOrder',
            'plgVmConfirmedOrder'       => 'onConfirmedOrder',
            'plgVmOnUpdateOrderPayment' => 'onStatusUpdate',
        ];
    }

    /**
     * VirtueMart is about to save a checkout order.
     */
    public function onCreateOrder(Event $event): void
    {
        try {
            $this->inCheckout = $this->isOn('integration_vm_order_new_enabled') && $this->isOn('integration_vm_notify_customer', '1');
        } catch (\Throwable $e) {
            // Never break the checkout.
        }
    }

    /**
     * New order. Arguments: cart, order array.
     */
    public function onConfirmedOrder(Event $event): void
    {
        try {
            $order = $event->getArgument(1);
            $bt    = $order['details']['BT'] ?? null;

            // Orders started by staff in the back end are still empty at this point.
            if ($bt === null || $this->isAdminRequest() || !$this->isOn('integration_vm_order_new_enabled')) {
                return;
            }
        } catch (\Throwable $e) {
            return;
        }

        // Separate blocks: a failed admin alert must not stop the customer SMS.
        try {
            if ($this->isOn('integration_vm_notify_admin') && $this->claim((int) ($bt->virtuemart_order_id ?? 0), 'new', '')) {
                $locale = $this->currentLocale();
                $this->deliver('admin_order_new', $locale, $this->placeholders($bt), [], 'admin');
            }
        } catch (\Throwable $e) {
            // Never break the checkout.
        }

        try {
            $phone = $this->phoneOf($bt);

            if (
                $phone !== '' && $this->isOn('integration_vm_notify_customer', '1')
                && $this->claim((int) ($bt->virtuemart_order_id ?? 0), 'new', $phone)
            ) {
                $locale = (string) ($bt->order_language ?? '') ?: $this->currentLocale();
                $this->deliver('order_new', $locale, $this->placeholders($bt), [$phone], 'customer');
            }
        } catch (\Throwable $e) {
            // Never break the checkout.
        }
    }

    /**
     * Order about to be saved with a status. Arguments: order table row, old status.
     * A payment plugin can still refuse the change, so the SMS waits until the request ends.
     */
    public function onStatusUpdate(Event $event): void
    {
        try {
            $data   = $event->getArgument(0);
            $old    = (string) $event->getArgument(1);
            $status = (string) ($data->order_status ?? '');

            // VirtueMart also triggers this when an order is saved without a status change.
            if ($status === '' || $status === $old) {
                return;
            }

            // The payment method moves a new order on during checkout; "order received" already covers that.
            if ($this->inCheckout && \in_array($status, ['P', 'U', 'C'], true)) {
                return;
            }

            if (!$this->isOn('integration_vm_order_status_enabled') || !$this->isOn('integration_vm_notify_customer', '1')) {
                return;
            }

            if ($this->pending === []) {
                $this->atRequestEnd(fn () => $this->sendPending());
            }

            $id                 = (int) $data->virtuemart_order_id;
            $this->pending[$id] = [
                'old'    => $this->pending[$id]['old'] ?? $old,
                'status' => $status,
                'data'   => clone $data,
            ];
        } catch (\Throwable $e) {
            // Never break order management.
        }
    }

    private function sendPending(): void
    {
        foreach ($this->pending as $id => $change) {
            $this->sendStatus($id, $change['old'], $change['status'], $change['data']);
        }

        $this->pending = [];
    }

    private function sendStatus(int $id, string $old, string $status, object $data): void
    {
        try {
            if ($status === $old || $this->storedStatus($id) !== $status) {
                return;
            }

            $bt    = $this->billingAddress($id);
            $phone = $bt === null ? '' : $this->phoneOf($bt);

            if ($phone === '' || !$this->claim($id, $status, $phone)) {
                return;
            }

            $locale = (string) ($data->order_language ?? '') ?: $this->currentLocale();
            $vars   = [
                'customer_name' => $this->nameOf($bt),
                'order_status'  => $this->statusName($status, str_starts_with(strtolower($locale), 'ar') ? $locale : 'en-GB'),
            ] + $this->placeholders($data);

            $this->deliver('order_status_update', $locale, $vars, [$phone], 'customer');
        } catch (\Throwable $e) {
            // Never break order management.
        }
    }

    /**
     * Placeholders shared by all order messages. $order carries the order columns (and, for new orders, the address).
     *
     * @return array<string, string>
     */
    private function placeholders(object $order): array
    {
        // order_number is what the customer sees on the site and in VirtueMart's e-mails.
        $number = (string) ($order->order_number ?? '') ?: (string) ($order->virtuemart_order_id ?? '');

        return [
            'customer_name' => $this->nameOf($order),
            'order_id'      => $number,
            'order_number'  => $number,
            'order_total'   => $this->formatTotal($order),
            'shop_name'     => $this->shopName(),
        ];
    }

    private function formatTotal(object $order): string
    {
        $total    = (float) ($order->order_total ?? 0);
        $currency = $this->currency((int) ($order->order_currency ?? 0));
        $code     = (string) ($currency->currency_code_3 ?? '');
        $decimals = \in_array($code, self::THREE_DECIMALS, true) ? 3 : (int) ($currency->currency_decimal_place ?? 2);

        return trim(number_format($total, $decimals, '.', '') . ' ' . $code);
    }

    private function phoneOf(object $bt): string
    {
        $phone = trim((string) ($bt->phone_1 ?? '')) ?: trim((string) ($bt->phone_2 ?? ''));

        return $phone === '' ? '' : $this->international($phone);
    }

    /**
     * Shoppers type a local number: the default country code from Settings is added. '' if it has no digits.
     */
    protected function international(string $phone): string
    {
        $sms = $this->sms();

        return $sms === null ? '' : $sms->client()->normalizeValidated($phone, $this->setting('default_country', '965') ?: '965')['normalized'];
    }

    private function nameOf(object $bt): string
    {
        $name = trim((string) ($bt->first_name ?? '') . ' ' . (string) ($bt->last_name ?? ''));

        // Shoppers type their own name: keep links and markup out of an SMS sent under the shop's Sender ID.
        return NameCleaner::person($name) ?: 'Customer';
    }

    protected function isOn(string $key, string $default = '0'): bool
    {
        // The VirtueMart master switch applies to every message.
        return $this->setting('integration_vm_enabled', '0') === '1' && $this->setting($key, $default) === '1';
    }

    protected function setting(string $key, string $default): string
    {
        return $this->sms()?->setting($key, $default) ?? $default;
    }

    /**
     * @param array<string, string> $vars
     * @param string[]              $recipients Ignored for admin messages: the admin numbers are used.
     */
    protected function deliver(string $template, string $locale, array $vars, array $recipients, string $type): void
    {
        if ($type === 'admin') {
            $this->sms()?->notifyAdmins($template, $locale, $vars, 'New order #{order_id} ({order_total}) from {customer_name} at {shop_name}.');

            return;
        }

        $this->sms()?->sendTemplate($template, $locale, $vars, $recipients, $type);
    }

    private function sms(): ?SmsService
    {
        return $this->service ??= SmsService::fromJoomla();
    }

    protected function atRequestEnd(callable $send): void
    {
        register_shutdown_function($send);
    }

    /**
     * @param string $phone Customer number in international format, '' for the admin alert.
     */
    protected function claim(int $orderId, string $event, string $phone): bool
    {
        $sms = $this->sms();

        if ($sms === null) {
            return false;
        }

        $gate = OtpService::fromSettings(
            $sms->settings(),
            Factory::getContainer()->get(DatabaseInterface::class),
            (string) Factory::getApplication()->get('secret', '')
        );

        return $phone === ''
            ? $gate->claimOrderSms($orderId, $event, 'admin', self::ADMIN_ALERTS_PER_DAY)
            : $gate->claimOrderSms($orderId, $event, $phone);
    }

    protected function storedStatus(int $orderId): string
    {
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->getQuery(true)
            ->select($db->quoteName('order_status'))
            ->from($db->quoteName('#__virtuemart_orders'))
            ->where($db->quoteName('virtuemart_order_id') . ' = ' . $orderId);

        return (string) $db->setQuery($query)->loadResult();
    }

    protected function billingAddress(int $orderId): ?object
    {
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->getQuery(true)
            ->select($db->quoteName(['first_name', 'last_name', 'phone_1', 'phone_2']))
            ->from($db->quoteName('#__virtuemart_order_userinfos'))
            ->where($db->quoteName('virtuemart_order_id') . ' = ' . $orderId)
            ->where($db->quoteName('address_type') . ' = ' . $db->quote('BT'));

        return $db->setQuery($query)->loadObject();
    }

    protected function currency(int $currencyId): ?object
    {
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->getQuery(true)
            ->select($db->quoteName(['currency_code_3', 'currency_decimal_place']))
            ->from($db->quoteName('#__virtuemart_currencies'))
            ->where($db->quoteName('virtuemart_currency_id') . ' = ' . $currencyId);

        return $db->setQuery($query)->loadObject();
    }

    /**
     * Status name in the SMS language, English if VirtueMart has no translation, the code as a last resort.
     */
    protected function statusName(string $code, string $locale): string
    {
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->getQuery(true)
            ->select($db->quoteName('order_status_name'))
            ->from($db->quoteName('#__virtuemart_orderstates'))
            ->where($db->quoteName('order_status_code') . ' = ' . $db->quote($code));
        $key = (string) $db->setQuery($query)->loadResult();

        $language = Factory::getContainer()->get(LanguageFactoryInterface::class)->createLanguage($locale);
        // English first so a partial translation has no gaps; VirtueMart ships its files in either folder.
        foreach (['en-GB', $locale] as $tag) {
            foreach ([JPATH_SITE . '/components/com_virtuemart', JPATH_SITE] as $base) {
                $language->load('com_virtuemart_orders', $base, $tag, true);
            }
        }
        $name = $language->_($key);

        return $name === '' || str_starts_with($name, 'COM_VIRTUEMART_') ? $code : $name;
    }

    protected function currentLocale(): string
    {
        return (string) Factory::getLanguage()->getTag();
    }

    protected function shopName(): string
    {
        return (string) Factory::getApplication()->get('sitename', '');
    }

    protected function isAdminRequest(): bool
    {
        return Factory::getApplication()->isClient('administrator');
    }
}
