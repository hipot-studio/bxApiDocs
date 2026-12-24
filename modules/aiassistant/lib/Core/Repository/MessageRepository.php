<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Repository;

use Bitrix\AiAssistant\Core\Dto\MessageDto;
use Bitrix\AiAssistant\Core\Im\ImBot;
use Bitrix\AiAssistant\Core\Message\MessageCollection;
use Bitrix\AiAssistant\Core\Message\MessageFilter;
use Bitrix\Main\DI\ServiceLocator;

class MessageRepository
{
	public function getMessagesHistory(int $chatId, int $beforeMessageId, int $limit): MessageCollection
	{
		return ImBot::getMessagesHistory($chatId, $beforeMessageId, $limit);
	}

	public function getMessagesHistoryByFilter(MessageFilter $filter, int $limit): MessageCollection
	{
		return ImBot::getMessagesHistoryByFilter($filter, $limit);
	}

	public function getMessageById(int $messageId): ?MessageDto
	{
		return ImBot::getMessageById($messageId);
	}

	public function getMessagesHistoryWithoutErrorResponse(MessageFilter $filter, int $userId, int $limit): MessageCollection
	{
		return ServiceLocator::getInstance()
			->get(MessageParamsRepository::class)
			->getMessagesWithoutErrorResponse($filter, $userId, $limit);
	}
}