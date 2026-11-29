<?php

/**
 * Подсказки IDE по событиям модуля sender.
 * При обычной регистрации D7 передаёт объект Event.
 * Методы регистрации Compatible передают значения его параметров отдельными аргументами.
 */
class _CEventsSender
{

	/**
	 * Источник: ../lib/mailingmanager.php. Параметры: array($eventData).
	 */
	public static function OnAfterMailingChainSend(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/integration/eventhandler.php. Параметры: [$eventData, $letter].
	 */
	public static function OnAfterPostingSendRecipient(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/postingmanager.php. Параметры: [$eventData].
	 */
	public static function OnAfterRecipientClick(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/subscription.php. Параметры: array($eventData).
	 */
	public static function OnAfterRecipientUnsub(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/mailingmanager.php. Ключи параметров: LETTER_ID.
	 */
	public static function onBeforeChainSend(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/mailingmanager.php. Ключи параметров: chain.
	 */
	public static function onBeforeMailingChainSend(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/mailingmanager.php. Ключи параметров: chain.
	 */
	public static function onBeforeMailingPeriodChainSend(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/posting/sender.php. Параметры: [$eventSendParams].
	 */
	public static function OnBeforePostingSendRecipient(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/connector/manager.php. Параметры: array($data).
	 */
	public static function OnConnectorList(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/integration/sender/mail/transportmail.php. Параметры: [$eventMailParams].
	 */
	public static function OnPostingSendRecipientEmail(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/preset/mailblock.php. Параметры отсутствуют.
	 */
	public static function OnPresetMailBlockList(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/mailing.php. Параметры отсутствуют.
	 */
	public static function OnPresetMailingList(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/templates/selector.php. Параметры: $parameters.
	 */
	public static function OnPresetTemplateList(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/trigger/manager.php. Параметры: array($data).
	 */
	public static function OnTriggerList(\Bitrix\Main\Event $event) {}
}
