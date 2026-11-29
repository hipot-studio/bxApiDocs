<?php

/**
 * Подсказки IDE по событиям модуля rest.
 * При обычной регистрации D7 передаёт объект Event.
 * Методы регистрации Compatible передают значения его параметров отдельными аргументами.
 */
class _CEventsRest
{

	/**
	 * Источник: ../lib/event/provideroffline.php.
	 */
	public static function onAfterOfflineEventCall($argument1) {}

	/**
	 * Источник: ../lib/Internal/Service/Application/ApplicationInstaller.php. Ключи параметров: integrationId, appId, userId.
	 */
	public static function onApplicationInstalled(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/application.php. Параметры отсутствуют.
	 */
	public static function onApplicationManagerInitialize(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/app.php. Ключи параметров: ID, CLEAN.
	 */
	public static function onBeforeApplicationUninstall(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/event/sender.php. Параметры отсутствуют.
	 */
	public static function onEventManagerInitialize(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../classes/general/rest.php.
	 */
	public static function onFindMethodDescription($argument1, $argument2) {}

	/**
	 * Источник: ../lib/Internal/Service/IncomingWebhook/OwnershipService.php. Ключи параметров: originalUserId, newUserId, updateWebhookIds.
	 */
	public static function onIncomingWebhookOwnerChanged(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/dictionary/remotedictionary.php. Ключи параметров: ID, DICTIONARY.
	 */
	public static function onRemoteDictionaryLoad(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../classes/general/rest_util.php.
	 */
	public static function OnRestAppDelete($arFields) {}

	/**
	 * Источник: ../classes/general/rest_provider.php.
	 */
	public static function OnRestAppInfo($server, &$res) {}

	/**
	 * Источник: ../lib/app.php.
	 */
	public static function OnRestAppInstall(&$eventFields) {}

	/**
	 * Источник: ../lib/configuration/controller.php. Ключи параметров: CODE, STEP, NEXT, CONTEXT, CONTEXT_USER, CLEAR_FULL, PREFIX_NAME, MANIFEST_CODE, IMPORT_MANIFEST, MANIFEST, SETTING, ADDITIONAL_OPTION, USER_ID.
	 */
	public static function OnRestApplicationConfigurationClear(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/configuration/controller.php. Параметры отсутствуют.
	 */
	public static function OnRestApplicationConfigurationEntity(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/configuration/controller.php. Ключи параметров: CODE, STEP, NEXT, MANIFEST, ITEM_CODE, SETTING, ADDITIONAL_OPTION, USER_ID.
	 */
	public static function OnRestApplicationConfigurationExport(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/configuration/controller.php. Параметры: $params.
	 */
	public static function OnRestApplicationConfigurationFinish(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/configuration/manifest.php. Параметры отсутствуют.
	 */
	public static function OnRestApplicationConfigurationGetManifest(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/configuration/manifest.php. Ключи параметров: CODE, MANIFEST, TYPE, CONTEXT, CONTEXT_USER, STEP, NEXT, ITEM_CODE, ADDITIONAL_OPTION, SETTING, USER_ID.
	 */
	public static function OnRestApplicationConfigurationGetManifestSetting(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/configuration/controller.php. Ключи параметров: CODE, CONTENT, RATIO, CONTEXT, CONTEXT_USER, SETTING, USER_ID, MANIFEST_CODE, IMPORT_MANIFEST, MANIFEST, ADDITIONAL_OPTION, APP_ID.
	 */
	public static function OnRestApplicationConfigurationImport(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/notifyim.php.
	 */
	public static function OnRestAppMethodConfirm($argument1) {}

	/**
	 * Источник: ../lib/api/event.php.
	 */
	public static function OnRestAppTest($argument1) {}

	/**
	 * Источник: ../classes/general/rest_util.php.
	 */
	public static function OnRestAppUpdate($arFields) {}

	/**
	 * Источник: ../classes/general/rest_util.php.
	 */
	public static function OnRestCheckAuth($query, $scope, &$res) {}

	/**
	 * Источник: ../classes/general/rest_provider.php.
	 */
	public static function onRestGetFeature($argument1) {}

	/**
	 * Источник: ../lib/preset/provider.php.
	 */
	public static function OnRestLocalAppSave($app, $argument2) {}

	/**
	 * Источник: ../classes/general/rest_provider.php.
	 */
	public static function OnRestServiceBuildDescription() {}

	/**
	 * Источник: ../lib/marketplace/client.php. Параметры отсутствуют.
	 */
	public static function onSubscriptionRenew(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/userfield/type.php. Параметры: см. вызов в исходнике.
	 */
	public static function OnUserFieldPlacementPrepareParams(\Bitrix\Main\Event $event) {}
}
