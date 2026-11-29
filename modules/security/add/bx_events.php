<?php

/**
 * Подсказки IDE по событиям модуля security.
 * При обычной регистрации D7 передаёт объект Event.
 * Методы регистрации Compatible передают значения его параметров отдельными аргументами.
 */
class _CEventsSecurity
{

	/**
	 * Источник: ../lib/mfa/otp.php. Параметры: $eventParams.
	 */
	public static function onOtpRequired(\Bitrix\Main\Event $event) {}
}
