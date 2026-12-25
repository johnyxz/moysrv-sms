<?php
/**
 * FILE:      src/com_kwtsms/admin/src/Service/UserPhone.php
 * AUTHOR:    kwtSMS integration
 * WHAT:      Finds a user's mobile number. Joomla core has no phone field, so the site owner names one
 *            field (setting integration_user_phone_field, default "phone"): a com_fields custom field on
 *            Users, or a User Profile plugin field (profile.<name>).
 * WHY:       The registration SMS needs the number of the user who has just registered.
 * USAGE:     $raw = UserPhone::fromSubject($eventSubjectArray, 'phone') ?: UserPhone::lookup($db, $userId, 'phone');
 * DEPENDS:   Joomla database (lookup() only). fromSubject() is pure.
 *
 * @package     kwtSMS for Joomla
 * @copyright   Copyright (C) 2025 kwtSMS. All rights reserved.
 * @license     GNU General Public License version 2 or later; see LICENSE
 */

namespace KwtSMS\Component\Kwtsms\Administrator\Service;

defined('_JEXEC') or die;

use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

final class UserPhone
{
    /**
     * Keep only a safe field name (letters, digits, dash, underscore).
     */
    public static function cleanFieldName(string $name): string
    {
        $name = preg_replace('/[^A-Za-z0-9_-]/', '', $name) ?? '';

        // A field name needs at least one letter or digit.
        return preg_match('/[A-Za-z0-9]/', $name) === 1 ? $name : 'phone';
    }

    /**
     * Read the number from the data of the save event (the posted form is still in it, so this works even
     * before the Fields plugin has stored the value). Looks in com_fields, then profile, then a plain key.
     */
    public static function fromSubject(array $subject, string $field): string
    {
        $field = self::cleanFieldName($field);

        foreach (['com_fields', 'profile'] as $bag) {
            $value = $subject[$bag][$field] ?? null;

            if (is_scalar($value) && trim((string) $value) !== '') {
                return trim((string) $value);
            }
        }

        $value = $subject[$field] ?? null;

        return is_scalar($value) ? trim((string) $value) : '';
    }

    /**
     * Read the stored number from the database: custom field value first, then user profile.
     */
    public static function lookup(DatabaseInterface $db, int $userId, string $field): string
    {
        $field = self::cleanFieldName($field);
        $itemId = (string) $userId;
        $ctx    = 'com_users.user';

        try {
            $query = $db->getQuery(true)
                ->select($db->quoteName('v.value'))
                ->from($db->quoteName('#__fields_values', 'v'))
                ->join('INNER', $db->quoteName('#__fields', 'f'), $db->quoteName('f.id') . ' = ' . $db->quoteName('v.field_id'))
                ->where($db->quoteName('f.context') . ' = :ctx')
                ->where($db->quoteName('f.name') . ' = :name')
                ->where($db->quoteName('v.item_id') . ' = :item')
                ->bind(':ctx', $ctx, ParameterType::STRING)
                ->bind(':name', $field, ParameterType::STRING)
                ->bind(':item', $itemId, ParameterType::STRING);
            $value = trim((string) $db->setQuery($query, 0, 1)->loadResult());

            if ($value !== '') {
                return $value;
            }

            $key   = 'profile.' . $field;
            $query = $db->getQuery(true)
                ->select($db->quoteName('profile_value'))
                ->from($db->quoteName('#__user_profiles'))
                ->where($db->quoteName('user_id') . ' = :uid')
                ->where($db->quoteName('profile_key') . ' = :pkey')
                ->bind(':uid', $userId, ParameterType::INTEGER)
                ->bind(':pkey', $key, ParameterType::STRING);
            $raw = (string) $db->setQuery($query, 0, 1)->loadResult();
            // The Profile plugin stores values JSON-encoded.
            $decoded = json_decode($raw, true);

            return trim(is_scalar($decoded) ? (string) $decoded : $raw);
        } catch (\Throwable $e) {
            return '';
        }
    }
}
