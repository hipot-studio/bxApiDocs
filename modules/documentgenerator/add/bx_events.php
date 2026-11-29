<?php

/**
 * Подсказки IDE по событиям модуля documentgenerator.
 * При обычной регистрации D7 передаёт объект Event.
 * Методы регистрации Compatible передают значения его параметров отдельными аргументами.
 */
class _CEventsDocumentgenerator
{

	/**
	 * Источник: ../lib/document.php. Ключи параметров: document.
	 */
	public static function onBeforeProcessDocument(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/document.php. Ключи параметров: document.
	 */
	public static function onCreateDocument(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/dataprovidermanager.php. Параметры отсутствуют.
	 */
	public static function onDataProviderManagerFillSubstitutionProviders(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/model/template.php. Ключи параметров: templateId.
	 */
	public static function onDeleteTemplate(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/integration/transformermanager.php. Ключи параметров: documentId, data.
	 */
	public static function onDocumentTransformationComplete(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/driver.php. Параметры отсутствуют.
	 */
	public static function onDriverCollectClasses(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/controller/template.php. Ключи параметров: templateId, customFields.
	 */
	public static function onModifyCustomFields(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../install/components/bitrix/documentgenerator.view/class.php. Ключи параметров: document, isFirstTime.
	 */
	public static function onPublicView(\Bitrix\Main\Event $event) {}
}
