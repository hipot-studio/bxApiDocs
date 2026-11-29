<?php

/**
 * Подсказки IDE по событиям модуля imconnector.
 * При обычной регистрации D7 передаёт объект Event.
 * Методы регистрации Compatible передают значения его параметров отдельными аргументами.
 */
/** @link https://dev.1c-bitrix.ru/learning/course/index.php?COURSE_ID=48&LESSON_ID=2184 */
class _CEventsImconnector
{

	/**
	 * Источник: ../lib/status.php. Параметры: $dataEvent.
	 */
	public static function OnAddStatusConnector(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/status.php. Параметры: $dataEvent.
	 */
	public static function OnDeleteStatusConnector(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/input/receivingerror.php. Параметры: $data.
	 */
	public static function OnReceivedError(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/input/receivingstatusblock.php. Параметры: $data.
	 */
	public static function OnReceivedStatusBlock(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/status.php. Параметры: $dataEvent.
	 */
	public static function OnUpdateStatusConnector(\Bitrix\Main\Event $event) {}

	/**
	 * Сбор списка пользовательских коннекторов. Параметры отсутствуют.
	 * Источник: ../lib/customconnectors.php.
	 */
	public static function OnImConnectorBuildList(\Bitrix\Main\Event $event) {}
}
