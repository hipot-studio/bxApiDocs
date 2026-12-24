<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Integrations\Im\EventHandler;

use Bitrix\AiAssistant\Core\Enum\MessageVoteValue;
use Bitrix\AiAssistant\Core\Service\MessageFeedback\MessageVoteService;
use Bitrix\Im\V2\Message;
use Bitrix\Im\V2\Message\Vote\Vote;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Event;
use Bitrix\Main\EventResult;

final class MessageVoteEventHandler
{
	private const MODULE_ID = 'aiassistant';

	/**
	 * Returns the current user's votes for the requested message ids while IM assembles
	 * the message DTO. IM fires im:OnMessageVoteCollect with a batch of message ids and the
	 * viewing user, then merges the result into the copilot section of each message DTO.
	 *
	 * Result shape: [messageId => [value]] — wrapped to leave room for future per-message fields.
	 */
	public static function collect(Event $event): EventResult
	{
		$messageIds = $event->getParameter('messageIds');
		$userId = (int)$event->getParameter('userId');
		if (!is_array($messageIds) || $messageIds === [] || $userId <= 0)
		{
			return new EventResult(EventResult::SUCCESS, [], self::MODULE_ID);
		}

		try
		{
			$votes = ServiceLocator::getInstance()
				->get(MessageVoteService::class)
				->collectUserVotes($messageIds, $userId)
			;
		}
		catch (\Throwable $e)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($e);

			return new EventResult(EventResult::SUCCESS, [], self::MODULE_ID);
		}

		$result = [];
		foreach ($votes as $messageId => $value)
		{
			$result[(int)$messageId] = [$value];
		}

		return new EventResult(EventResult::SUCCESS, $result, self::MODULE_ID);
	}

	public static function handle(Event $event): EventResult
	{
		$message = $event->getParameter('message');
		$userId = (int)$event->getParameter('userId');
		$vote = $event->getParameter('vote');
		if (!$message instanceof Message || $userId <= 0 || ($vote !== null && !$vote instanceof Vote))
		{
			return new EventResult(EventResult::ERROR, [], self::MODULE_ID);
		}

		if (MessageVoteService::resolveBotCode((int)$message->getAuthorId()) === null)
		{
			return new EventResult(EventResult::ERROR, [], self::MODULE_ID);
		}

		$value = $vote === null ? null : MessageVoteValue::tryFrom($vote->value);
		if ($vote !== null && $value === null)
		{
			return new EventResult(EventResult::ERROR, [], self::MODULE_ID);
		}

		try
		{
			$service = ServiceLocator::getInstance()
				->get(MessageVoteService::class)
			;
			$isSaved = $value === null
				? $service->removeVote($message, $userId)
				: $service->saveVote($message, $userId, $value)
			;
			if (!$isSaved)
			{
				return new EventResult(EventResult::ERROR, [], self::MODULE_ID);
			}

			return new EventResult(EventResult::SUCCESS, ['vote' => $vote?->value], self::MODULE_ID);
		}
		catch (\Throwable $e)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($e);
			return new EventResult(EventResult::ERROR, [], self::MODULE_ID);
		}
	}
}
