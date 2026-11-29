<?php

/**
 * Подсказки IDE по событиям модуля dav.
 * При обычной регистрации D7 передаёт объект Event.
 * Методы регистрации Compatible передают значения его параметров отдельными аргументами.
 */
class _CEventsDav
{

	/**
	 * Источник: ../classes/general/calendar2handler.php. Ключи параметров: id, agent.
	 */
	public static function OnDavCalendarProperties(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../classes/general/exchangecalendar2.php. Ключи параметров: userId, shouldClearCache, lastError.
	 */
	public static function OnExchandeCalendarDataSync(\Bitrix\Main\Event $event) {}
}
