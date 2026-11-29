<?php

/**
 * Подсказки IDE по событиям модуля messageservice.
 * При обычной регистрации D7 передаёт объект Event.
 * Методы регистрации Compatible передают значения его параметров отдельными аргументами.
 */
class _CEventsMessageservice
{

	/**
	 * Источник: ../lib/message.php. Параметры: $eventFields.
	 */
	public static function messageUpdated(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/sender/sms/twilio.php. Параметры: $messageFields.
	 */
	public static function OnBeforeTwilioMessageSend(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/sender/smsmanager.php. Параметры отсутствуют.
	 */
	public static function onGetSmsSenders(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/sender/smsmanager.php. Ключи параметров: ID, ADDITIONAL_FIELDS.
	 */
	public static function OnMessageSuccessfullySent(\Bitrix\Main\Event $event) {}
}
