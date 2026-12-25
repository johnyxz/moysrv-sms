<?php
/**
 * FILE:      src/com_kwtsms/admin/src/Service/NameCleaner.php
 * AUTHOR:    kwtSMS integration
 * WHAT:      Makes a name typed by a visitor plain text for an SMS: no link, no markup, one line, 30 characters.
 * WHY:       The SMS goes out under the site's Sender ID.
 * USAGE:     $name = NameCleaner::person($user['name']);
 * DEPENDS:   mbstring (or Joomla's polyfill).
 *
 * @package     kwtSMS for Joomla
 * @copyright   Copyright (C) 2025 kwtSMS. All rights reserved.
 * @license     GNU General Public License version 2 or later; see LICENSE
 */

namespace KwtSMS\Component\Kwtsms\Administrator\Service;

defined('_JEXEC') or die;

final class NameCleaner
{
    public static function person(string $name): string
    {
        $name = trim((string) preg_replace('~[<>/\\\\:.;#\s\p{Z}\p{Cc}]+~u', ' ', self::undisguise($name)));

        return trim(mb_substr($name, 0, 30));
    }

    /**
     * Decode entities and drop invisible characters, as the gateway does.
     *
     * @param string $value
     * @return string
     */
    private static function undisguise(string $value): string
    {
        $value = preg_match('/^.{0,500}/us', $value, $match) ? $match[0] : '';
        do {
            $before = $value;
            $value = (string) preg_replace('/[\p{Cf}\p{So}\x{80}-\x{9F}\x{FE00}-\x{FE0F}\x{20E3}\x{2600}-\x{27BF}\x{1F000}-\x{1FAFF}]+/u', '', $value);
            $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        } while ($value !== $before);
        $value = (string) preg_replace('/[\x{3002}\x{FF0E}\x{FF61}\x{2024}]/u', '.', $value);

        return (string) preg_replace('/&(?=#|amp;|$)/i', ' ', $value);
    }
}
