<?php

/**
 * Подсказки IDE по событиям модуля call.
 * При обычной регистрации D7 передаёт объект Event.
 * Методы регистрации Compatible передают значения его параметров отдельными аргументами.
 */
class _CEventsCall
{

	/**
	 * Источник: ../lib/Integration/AI/CallAIService.php. Ключи параметров: task, error.
	 */
	public static function onCallAiFailed(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/Integration/AI/CallAIService.php. Ключи параметров: outcome.
	 */
	public static function onCallAiOutcome(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/Integration/AI/CallAIService.php. Ключи параметров: task, payload, context, engine.
	 */
	public static function onCallAiTask(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/Call.php. Ключи параметров: call.
	 */
	public static function onCallFinished(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/Call.php. Ключи параметров: call.
	 */
	public static function onCallStarted(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/Track/Downloader/AbstractDownloader.php. Ключи параметров: track.
	 */
	public static function onCallTrackDownloadCompleted(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/Track/TrackService.php. Ключи параметров: track, error.
	 */
	public static function onCallTrackError(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/Track/TrackService.php. Ключи параметров: track.
	 */
	public static function onCallTrackReady(\Bitrix\Main\Event $event) {}
}
