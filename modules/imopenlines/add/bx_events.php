<?php

/**
 * Подсказки IDE по событиям модуля imopenlines.
 * При обычной регистрации D7 передаёт объект Event.
 * Методы регистрации Compatible передают значения его параметров отдельными аргументами.
 *
 * @link https://dev.1c-bitrix.ru/api_help/imopenlines/events/index.php
 */
class _CEventsImopenlines
{

	/**
	 * Источник: ../lib/config.php. Параметры: $eventData.
	 */
	public static function OnAfterImopenlineActiveChange(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/connector.php. Ключи параметров: MESSAGE_ID, MESSAGE, PARAMS, OPERATION.
	 */
	public static function OnBeforeImopenlineMessageDeliver(\Bitrix\Main\Event $event) {}

	/**
	 * При успешном EventResult ядро проверяет переданную обработчиком очередь.
	 * Источник: ../lib/queue/queue.php. Ключи параметров: session, config, chat, reasonReturn, newOperatorQueue.
	 */
	public static function OnBeforeSessionTransfer(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/chat.php. Параметры: $eventData.
	 */
	public static function OnChatAnswer(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/chat.php. Параметры: $eventData.
	 */
	public static function OnChatFinish(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/chat.php. Параметры: $eventData.
	 */
	public static function OnChatMarkSpam(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/chat.php. Параметры: $eventData.
	 */
	public static function OnChatSkip(\Bitrix\Main\Event $event) {}

	/**
	 * При ошибке или некорректном результате обработчика OnBeforeSessionTransfer.
	 * Источник: ../lib/queue/queue.php. Ключи параметров: errors, eventResult.
	 */
	public static function OnErrorEventBeforeSessionTransfer(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/config.php. Параметры: $eventData.
	 */
	public static function OnImopenlineChangeQueueType(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/config.php. Параметры: $eventData.
	 */
	public static function OnImopenlineCreate(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/config.php. Параметры: $eventData.
	 */
	public static function OnImopenlineDelete(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/connector.php. Параметры: $addMessage.
	 */
	public static function OnImopenlineMessageReceive(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/connector.php. Параметры: $messageFields.
	 */
	public static function OnImopenlineMessageSend(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/crm/activity.php. Параметры: $addFields.
	 */
	public static function OnImOpenLineRegisteredInCrm(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/connector.php. Ключи параметров: CONNECTOR, LINE, DATA.
	 * Источник: ../lib/connector.php. Ключи параметров: DATA.
	 */
	public static function OnOpenLineMessageAdd(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/connector.php. Ключи параметров: CONNECTOR, LINE, DATA.
	 * Источник: ../lib/connector.php. Ключи параметров: DATA.
	 */
	public static function OnOpenLineMessageDelete(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/connector.php. Ключи параметров: CONNECTOR, LINE, DATA.
	 * Источник: ../lib/connector.php. Ключи параметров: DATA.
	 */
	public static function OnOpenLineMessageUpdate(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/chat.php. Ключи параметров: CHAT, SESSION, TRANSFER, MODE, FROM, TO.
	 */
	public static function OnOperatorTransfer(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/queuemanager.php. Параметры: $eventData.
	 */
	public static function OnQueueOperatorsAdd(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/queuemanager.php. Параметры: $eventData.
	 */
	public static function OnQueueOperatorsChange(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/queuemanager.php. Параметры: $eventData.
	 */
	public static function OnQueueOperatorsDelete(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/session.php. Параметры: $eventData.
	 */
	public static function OnSessionFinish(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/session.php. Параметры: $eventData.
	 */
	public static function OnSessionStart(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/mail.php. Ключи параметров: SESSION_ID.
	 */
	public static function OnSessionToMailQueueAdd(\Bitrix\Main\Event $event) {}

	/**
	 * Источник: ../lib/connector.php. Параметры: $voteEventParams.
	 * Источник: ../lib/session.php. Ключи параметров: SESSION_DATA, VOTE.
	 */
	public static function OnSessionVote(\Bitrix\Main\Event $event) {}
}
