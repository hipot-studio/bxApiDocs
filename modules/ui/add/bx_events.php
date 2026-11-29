<?php

/**
 * Подсказки IDE по событиям модуля ui.
 * При обычной регистрации D7 передаёт объект Event.
 * Методы регистрации Compatible передают значения его параметров отдельными аргументами.
 */
class _CEventsUi
{

	/**
	 * Источник: ../lib/form/configurationchangeevent.php. Ключи параметров: CATEGORY_NAME, CONFIG_ID, SCOPE, USER_SCOPE_ID, USER_IDS, KIND, EVENT_ID.
	 */
	public static function onUIFormConfigurationChange(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../install/components/bitrix/ui.form/class.php. Ключи параметров: TEMPLATE.
	 */
	public static function onUIFormInitialize(\Bitrix\Main\Event $event) {}
}
