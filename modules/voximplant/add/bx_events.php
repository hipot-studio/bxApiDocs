<?php

/**
 * Подсказки IDE по событиям модуля voximplant.
 * При обычной регистрации D7 передаёт объект Event.
 * Методы регистрации Compatible передают значения его параметров отдельными аргументами.
 */
class _CEventsVoximplant
{

	/**
	 * Источник: ../classes/general/vi_history.php. Ключи параметров: statisticId, participants, initiatorId.
	 */
	public static function OnAfterStatisticAdd(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../classes/general/vi_history.php. Ключи параметров: RESULT, CODE, REASON.
	 */
	public static function OnAiCallResult(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../classes/general/vi_history.php.
	 */
	public static function onCallEnd($argument1) {}

	/**
	 * Источник: ../classes/general/vi_crm_helper.php. Параметры: $crmEventData.
	 */
	public static function onCallRegisteredInCrm(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../classes/general/vi_main.php.
	 */
	public static function onCallStart($argument1) {}

	/**
	 * Источник: ../lib/rest/helper.php. Параметры: $eventFields.
	 */
	public static function onExternalCallBackStart(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/rest/helper.php. Параметры: $eventFields.
	 */
	public static function onExternalCallStart(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../classes/general/vi_history.php. Ключи параметров: RESULT, CODE, REASON.
	 */
	public static function OnInfoCallResult(\Bitrix\Main\Event $event) {}
}
