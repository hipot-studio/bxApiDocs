<?php

/**
 * Подсказки IDE по событиям модуля recyclebin.
 * При обычной регистрации D7 передаёт объект Event.
 * Методы регистрации Compatible передают значения его параметров отдельными аргументами.
 */
class _CEventsRecyclebin
{

	/**
	 * Источник: ../lib/recyclebin.php. Параметры отсутствуют.
	 */
	public static function onAdditionalDataRequest(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/recyclebin.php. Параметры отсутствуют.
	 */
	public static function OnModuleSurvey(\Bitrix\Main\Event $event) {}
}
