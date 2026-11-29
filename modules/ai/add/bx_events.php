<?php

/**
 * Подсказки IDE по событиям модуля ai.
 * При обычной регистрации D7 передаёт объект Event.
 * Методы регистрации Compatible передают значения его параметров отдельными аргументами.
 */
class _CEventsAi
{

	/**
	 * Источник: ../lib/Engine.php. Ключи параметров: engine, idIncrementLimit.
	 */
	public static function onAfterCompletions(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/Engine.php. Ключи параметров: engine.
	 */
	public static function onBeforeCompletions(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/Context.php. Ключи параметров: module, id, params, next_step.
	 */
	public static function onContextGetMessages(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/Engine.php. Параметры отсутствуют.
	 */
	public static function onEngineAddedInternal(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/Tuning/Manager.php. Параметры отсутствуют.
	 */
	public static function onTuningLoad(\Bitrix\Main\Event $event) {}
}
