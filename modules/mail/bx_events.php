<?php
/**
 * 
 * Класс-контейнер событий модуля <b>mail</b>
 * 
 */
/** @link https://dev.1c-bitrix.ru/api_help/mail/mail_events.php */
class _CEventsMail {
	/**
	 * при получении списка фильтров.
	 * 
	 * <i>Вызывается в методе:</i><br>
	 * CMailFilter::GetFilterList
	 * Источник: classes/general/mail.php.
	 */
	public static function OnGetFilterList(){}

	/**
	 * Источник: lib/messageusertype.php. Ключи параметров: mailbox_id, message_id, entity_uf_id, entity_type, entity_id.
	 */
	public static function onBeforeUserFieldSave(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: lib/helper/message.php. Ключи параметров: mailboxId, messageId, bodyArrived.
	 */
	public static function onMailMessageBodySynced(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: lib/mailmessageuid.php. Ключи параметров: MAIL_FIELDS_DATA, DELETED_BY_FILTER.
	 */
	public static function onMailMessageDeleted(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: lib/mailmessageuid.php. Ключи параметров: MAIL_FIELDS_DATA, UPDATED_FIELDS_VALUES, UPDATED_BY_FILTER.
	 */
	public static function onMailMessageModified(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: classes/general/mail.php. Ключи параметров: message, attachments, userId, icalAccess, isFreshArrival, deliveryOrigin, suppressBuiltInNotifications.
	 */
	public static function onMailMessageNew(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: lib/helper/messageeventmanager.php. Ключи параметров: user, hash, seen.
	 */
	public static function OnMessageModified(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: lib/helper/messageeventmanager.php. Ключи параметров: user, hash.
	 */
	public static function OnMessageObsolete(\Bitrix\Main\Event $event) {}
}
?>