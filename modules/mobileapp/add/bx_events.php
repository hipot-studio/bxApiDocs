<?php

/**
 * Подсказки IDE по событиям модуля mobileapp.
 * При обычной регистрации D7 передаёт объект Event.
 * Методы регистрации Compatible передают значения его параметров отдельными аргументами.
 */
class _CEventsMobileapp
{

	/**
	 * Источник: ../classes/general/push.php.
	 */
	public static function OnAdminMobileGetPushSettings() {}

	/**
	 * Источник: ../classes/general/push.php.
	 */
	public static function OnBeforeAdminMobilePushOptsLoad($argument1, $path, &$arOptions) {}

	/**
	 * Источник: ../lib/janative/entity/component.php. Параметры отсутствуют.
	 */
	public static function onBuildEnvVariable(\Bitrix\Main\Event $event) {}
}
