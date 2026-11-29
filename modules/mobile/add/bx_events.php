<?php

/**
 * Подсказки IDE по событиям модуля mobile.
 * При обычной регистрации D7 передаёт объект Event.
 * Методы регистрации Compatible передают значения его параметров отдельными аргументами.
 */
class _CEventsMobile
{

	/**
	 * Источник: ../lib/Internal/Service/Deeplink/AuthLinkService.php. Ключи параметров: userId, hash, data.
	 */
	public static function onDeeplinkPayloadIssued(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/component/loglist/processor.php. Ключи параметров: logEventFields.
	 */
	public static function onGetContentId(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/Profile/Provider/ProfileProvider.php. Ключи параметров: viewerId, ownerId, tabs.
	 */
	public static function onProfileTabsCollect(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/TariffPlanRestriction/Provider/TariffPlanRestrictionProvider.php. Параметры отсутствуют.
	 */
	public static function onTariffRestrictionsCollect(\Bitrix\Main\Event $event) {}
}
