<?php

/**
 * Подсказки IDE по событиям модуля biconnector.
 * При обычной регистрации D7 передаёт объект Event.
 * Методы регистрации Compatible передают значения его параметров отдельными аргументами.
 */
class _CEventsBiconnector
{

	/**
	 * Источник: ../lib/controller/dashboard.php. Параметры: $eventData.
	 * Источник: ../lib/Internal/Operation/Builder/Dashboard/CopyDashboardOperation.php. Ключи параметров: dashboardId, sourceDashboardId, createdById.
	 */
	public static function onAfterCopyDashboard(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/Superset/MarketDashboardManager.php. Параметры: $eventData.
	 */
	public static function onAfterDashboardInstall(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/integration/superset/supersetinitializer.php. Ключи параметров: oldStatus, status.
	 */
	public static function onAfterSupersetStatusChange(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/ExternalSource/DatasetManager.php. Ключи параметров: dataset.
	 */
	public static function onAfterUpdateDataset(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/ExternalSource/DatasetManager.php. Ключи параметров: dataset, fields, settings.
	 */
	public static function onBeforeAddDataset(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/ExternalSource/DatasetManager.php. Ключи параметров: id, dataset, fields, settings.
	 */
	public static function onBeforeUpdateDataset(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/services/apachesuperset.php. Параметры: см. вызов в исходнике.
	 */
	public static function OnBIBuilderDataSources(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/manager.php. Параметры: [$serviceId, $this].
	 */
	public static function OnBIConnectorCreateServiceInstance(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/manager.php. Параметры: см. вызов в исходнике.
	 * Источник: ../lib/service.php. Параметры: см. вызов в исходнике.
	 */
	public static function OnBIConnectorDataSources(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/manager.php. Параметры: [$url].
	 */
	public static function OnBIConnectorValidateDashboardUrl(\Bitrix\Main\Event $event) {}
}
