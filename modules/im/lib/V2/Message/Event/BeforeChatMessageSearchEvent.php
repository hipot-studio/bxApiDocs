<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Message\Event;

use Bitrix\Im\V2\Message\MessageSearchConditions;
use Bitrix\Main\Event;

final class BeforeChatMessageSearchEvent extends Event
{
	public function __construct(int $chatId, int $userId, MessageSearchConditions $conditions)
	{
		parent::__construct('im', 'OnBeforeChatMessageSearch', [
			'chatId' => $chatId,
			'userId' => $userId,
			'conditions' => $conditions,
		]);
	}

	public function getChatId(): int
	{
		return $this->getParameter('chatId');
	}

	public function getUserId(): int
	{
		return $this->getParameter('userId');
	}

	public function getConditions(): MessageSearchConditions
	{
		return $this->getParameter('conditions');
	}
}
