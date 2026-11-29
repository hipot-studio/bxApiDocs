<?php

/**
 * Подсказки IDE по событиям модуля baas.
 * При обычной регистрации D7 передаёт объект Event.
 * Методы регистрации Compatible передают значения его параметров отдельными аргументами.
 */
class _CEventsBaas
{

	/**
	 * Источник: ../lib/UseCase/External/Sender/BaseDomainSender.php. Ключи параметров: httpClient, result.
	 */
	public static function onServerInfoReceived(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/UseCase/Internal/RefundService.php. Ключи параметров: service.
	 */
	public static function onServiceBalanceChanged(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/UseCase/Internal/NotifyAboutPurchase.php. Параметры: $eventData.
	 */
	public static function onPackagePurchased(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/UseCase/External/RegisterDomain.php. Параметры: host.
	 */
	public static function onDomainRegistered(\Bitrix\Main\Event $event) {}
}
