<?php

/**
 * Подсказки IDE по событиям модуля landing.
 * При обычной регистрации D7 передаёт объект Event.
 * Методы регистрации Compatible передают значения его параметров отдельными аргументами.
 *
 * @link https://dev.1c-bitrix.ru/api_d7/bitrix/landing/dinamic_block/registration.php
 */
class _CEventsLanding
{

	/**
	 * Источник: ../install/components/bitrix/landing.demo/class.php. Ключи параметров: id, code.
	 */
	public static function onAfterDemoCreate(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/block.php. Ключи параметров: SOURCE_IDS.
	 */
	public static function OnBeforeDynamicBlockCache(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/landing.php. Ключи параметров: id, delete.
	 */
	public static function onBeforeLandingRecycle(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/block.php. Ключи параметров: block, outputContent.
	 */
	public static function onBlockEditView(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/block/blockrepo.php. Ключи параметров: blocks.
	 */
	public static function onBlockGetRepository(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/block.php. Ключи параметров: block, outputContent.
	 */
	public static function onBlockPublicView(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/block/blockrepo.php. Параметры отсутствуют.
	 */
	public static function onBlockRepoSetFilters(\Bitrix\Main\Event $event) {}

	/**
	 * Имя по умолчанию. Его можно переопределить настройкой SOURCE_EVENT_ID.
	 * Источник: ../lib/source/selector.php. Ключи параметров: SELECTOR, RESTRICTIONS.
	 */
	public static function OnBuildSourceList(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../install/components/bitrix/landing.demo/class.php. Параметры отсутствуют.
	 */
	public static function onBuildTemplatePreviewUrl(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../install/components/bitrix/landing.demo/class.php. Ключи параметров: data.
	 */
	public static function onDemosGetRepository(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/node/type.php. Ключи параметров: type.
	 */
	public static function onGetNodeClass(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/site/type.php. Ключи параметров: scope, path.
	 */
	public static function onGetScopePublicationPath(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/hook/page/theme.php. Ключи параметров: colors.
	 */
	public static function onGetThemeColors(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/landing.php. Ключи параметров: id.
	 */
	public static function onLandingAfterUnPublication(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/mutator.php. Ключи параметров: id, blockId, tplCode.
	 */
	public static function onLandingPublication(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/mutator.php. Ключи параметров: id, blockId, siteId.
	 */
	public static function onLandingStartPublication(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/syspage.php. Ключи параметров: types.
	 */
	public static function onLandingSyspageRetrieve(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/landing.php. Ключи параметров: options.
	 */
	public static function onLandingView(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/publicaction.php. Ключи параметров: result, action.
	 */
	public static function onSuccessRest(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/site.php. Параметры: id, delete.
	 */
	public static function onBeforeSiteRecycle(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/site.php. Параметры: id, delete.
	 */
	public static function onBeforeFolderRecycle(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../install/components/bitrix/landing.pub/class.php. Параметры: code.
	 */
	public static function onPubHttpStatus(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../install/components/bitrix/landing.demo_preview/class.php. Параметры: code, uri.
	 */
	public static function onBuildTemplateCreateUrl(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/hook.php. Параметры отсутствуют.
	 */
	public static function onHookExec(\Bitrix\Main\Event $event) {}
}
