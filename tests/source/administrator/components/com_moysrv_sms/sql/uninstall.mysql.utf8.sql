-- Destructive: Joomla runs this only when the component is fully uninstalled.
-- All component data, including the SMS master secret, is removed.
DROP TABLE IF EXISTS `#__moysrv_sms_crypto`;
DROP TABLE IF EXISTS `#__moysrv_sms_audit`;
DROP TABLE IF EXISTS `#__moysrv_sms_rate_limits`;
DROP TABLE IF EXISTS `#__moysrv_sms_challenges`;
DROP TABLE IF EXISTS `#__moysrv_sms_phones`;
