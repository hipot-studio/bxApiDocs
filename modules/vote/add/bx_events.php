<?php

/**
 * Подсказки IDE по событиям модуля vote.
 *
 * @link https://dev.1c-bitrix.ru/api_help/vote/vote_events/index.php
 */
class _CEventsVote
{
	/**
	 * После сброса статистики опроса.
	 * Источник: ../lib/event.php.
	 */
	public static function onVoteReset($voteId)
	{
	}

	/**
	 * Перед записью голоса. Возврат false отменяет запись.
	 * Источник: ../lib/event.php.
	 */
	public static function onBeforeVoting(&$eventFields, &$answers)
	{
	}

	/**
	 * После записи голоса.
	 * Источник: ../lib/vote.php.
	 */
	public static function onAfterVoting($voteId, $eventId, $userId)
	{
	}

	/**
	 * Перед созданием опроса. Возврат false отменяет запись.
	 * Источник: ../lib/vote.php.
	 */
	public static function onBeforeVoteAdd(&$fields)
	{
	}

	/**
	 * После создания опроса.
	 * Источник: ../lib/vote.php.
	 */
	public static function onAfterVoteAdd($id, $fields)
	{
	}

	/**
	 * Перед обновлением опроса. Возврат false отменяет запись.
	 * Источник: ../lib/vote.php.
	 */
	public static function onBeforeVoteUpdate($id, &$fields)
	{
	}

	/**
	 * После обновления опроса.
	 * Источник: ../lib/vote.php.
	 */
	public static function onAfterVoteUpdate($id, $fields)
	{
	}

	/**
	 * Перед удалением опроса. Возврат false отменяет операцию.
	 * Источник: ../classes/general/vote.php.
	 */
	public static function onBeforeVoteDelete(&$ID)
	{
	}

	/**
	 * После удаления опроса.
	 * Источник: ../classes/general/vote.php.
	 */
	public static function onAfterVoteDelete($ID)
	{
	}

	/**
	 * При изменении активности вопроса. Возврат false отменяет изменение.
	 * Источник: ../classes/general/question.php.
	 */
	public static function onVoteQuestionActivate($ID, $activate)
	{
	}

	/**
	 * При сборе дополнительных коннекторов опросов. Параметров нет. Успешный результат содержит список описаний с ENTITY_TYPE и MODULE_ID.
	 * Источник: ../lib/uf/manager.php.
	 */
	public static function onBuildAdditionalConnectorList(\Bitrix\Main\Event $event)
	{
	}

	/**
	 * Перед добавлением вопроса. Возврат false отменяет операцию.
	 * Источник: ../classes/general/question.php.
	 */
	public static function onBeforeVoteQuestionAdd(&$arFields)
	{
	}

	/**
	 * После добавления вопроса.
	 * Источник: ../classes/general/question.php.
	 */
	public static function onAfterVoteQuestionAdd($ID, $arFields)
	{
	}

	/**
	 * Перед изменением вопроса. Возврат false отменяет операцию.
	 * Источник: ../classes/general/question.php.
	 */
	public static function onBeforeVoteQuestionUpdate(&$ID, &$arFields)
	{
	}

	/**
	 * После изменения вопроса.
	 * Источник: ../classes/general/question.php.
	 */
	public static function onAfterVoteQuestionUpdate($ID, $arFields)
	{
	}

	/**
	 * Перед удалением вопроса. Возврат false отменяет операцию.
	 * Источник: ../classes/general/question.php.
	 */
	public static function onBeforeVoteQuestionDelete(&$ID, &$VOTE_ID)
	{
	}

	/**
	 * После удаления вопроса.
	 * Источник: ../classes/general/question.php.
	 */
	public static function onAfterVoteQuestionDelete($ID, $VOTE_ID)
	{
	}

	/**
	 * Перед добавлением ответа. Возврат false отменяет операцию.
	 * Источник: ../classes/general/answer.php.
	 */
	public static function onBeforeVoteAnswerAdd(&$arFields)
	{
	}

	/**
	 * После добавления ответа.
	 * Источник: ../classes/general/answer.php.
	 */
	public static function onAfterVoteAnswerAdd($ID, $arFields)
	{
	}

	/**
	 * Перед изменением ответа. Возврат false отменяет операцию.
	 * Источник: ../classes/general/answer.php.
	 */
	public static function onBeforeVoteAnswerUpdate($ID, &$arFields)
	{
	}

	/**
	 * После изменения ответа.
	 * Источник: ../classes/general/answer.php.
	 */
	public static function onAfterVoteAnswerUpdate($ID, $arFields)
	{
	}

	/**
	 * Перед удалением ответа. Возврат false отменяет операцию.
	 * Источник: ../classes/general/answer.php.
	 */
	public static function onBeforeVoteAnswerDelete(&$ID, &$QUESTION_ID, &$VOTE_ID)
	{
	}

	/**
	 * После удаления ответа.
	 * Источник: ../classes/general/answer.php.
	 */
	public static function onAfterVoteAnswerDelete($ID, $QUESTION_ID, $VOTE_ID)
	{
	}

	/**
	 * Перед добавлением группы опросов. Возврат false отменяет операцию.
	 * Источник: ../classes/general/channel.php.
	 */
	public static function onBeforeVoteChannelAdd(&$arFields)
	{
	}

	/**
	 * После добавления группы опросов.
	 * Источник: ../classes/general/channel.php.
	 */
	public static function onAfterVoteChannelAdd($ID, $arFields)
	{
	}

	/**
	 * Перед изменением группы опросов. Возврат false отменяет операцию.
	 * Источник: ../classes/general/channel.php.
	 */
	public static function onBeforeVoteChannelUpdate(&$arFields)
	{
	}

	/**
	 * После изменения группы опросов.
	 * Источник: ../classes/general/channel.php.
	 */
	public static function onAfterVoteChannelUpdate($ID, $arFields)
	{
	}

	/**
	 * Перед удалением группы опросов. Возврат false отменяет операцию.
	 * Источник: ../classes/general/channel.php.
	 */
	public static function onBeforeVoteChannelDelete(&$ID)
	{
	}

	/**
	 * После удаления группы опросов.
	 * Источник: ../classes/general/channel.php.
	 */
	public static function onAfterVoteChannelDelete($ID)
	{
	}
}
