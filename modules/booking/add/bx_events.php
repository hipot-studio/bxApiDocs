<?php

/**
 * Подсказки IDE по событиям модуля booking.
 * При обычной регистрации D7 передаёт объект Event.
 * Методы регистрации Compatible передают значения его параметров отдельными аргументами.
 */
class _CEventsBooking
{

	/**
	 * Источник: ../lib/Internals/Service/Notifications/DummyMessageSender.php. Ключи параметров: MESSAGE_BODY.
	 * Источник: ../lib/Internals/Service/Notifications/MessageSender/DummyBaseMessageSender.php. Параметры: см. вызов в исходнике.
	 * Источник: ../lib/Internals/Service/Notifications/MessageSender/DummyMessageSender.php. Параметры: см. вызов в исходнике.
	 */
	public static function onDummyMessageSenderSendMessage(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/Internals/Service/ProviderManager.php. Параметры отсутствуют.
	 */
	public static function onGetProvider(\Bitrix\Main\Event $event) {}
}
