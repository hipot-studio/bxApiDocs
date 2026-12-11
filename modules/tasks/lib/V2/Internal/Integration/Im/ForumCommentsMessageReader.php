<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Integration\Im;

use Bitrix\Im\V2\Message\Params;
use Bitrix\Im\V2\MessageCollection;
use Bitrix\Main\Type\DateTime;
use CIMChat;
use RuntimeException;

class ForumCommentsMessageReader
{
	public function probeBoundary(int $chatId, int $probeId, int $limit): array
	{
		$ids = $this->findIds(['CHAT_ID' => $chatId, 'START_ID' => $probeId + 1], $this->limit($limit));
		if (!$ids)
		{
			return ['probeId' => $probeId, 'highWaterId' => $probeId, 'exhausted' => true];
		}

		$nextId = max($ids);
		if ($nextId <= $probeId)
		{
			throw new RuntimeException('IM boundary probe did not advance');
		}

		return ['probeId' => $nextId, 'highWaterId' => null, 'exhausted' => false];
	}

	public function scan(
		int $chatId,
		int $taskId,
		int $windowStartId,
		int $windowEndId,
		int $lastId,
		int $lastDate,
		int $limit,
	): array
	{
		if ($windowStartId < 1 || $windowEndId < $windowStartId)
		{
			throw new RuntimeException('Invalid IM history window');
		}

		$limit = $this->limit($limit);
		$history = $this->loadHistory($chatId, $windowStartId, $windowEndId, $lastId, $lastDate, $limit);
		if (!is_array($history) || !isset($history['message']) || !is_array($history['message']))
		{
			throw new RuntimeException('Could not read IM history');
		}

		$ids = [];
		$systemIds = [];
		foreach ($history['message'] as $row)
		{
			$id = (int)($row['id'] ?? 0);
			$date = $row['date'] ?? null;
			$senderId = $row['senderId'] ?? null;
			if (
				$id < $windowStartId
				|| $id > $windowEndId
				|| !($date instanceof DateTime)
				|| !is_numeric($senderId)
			)
			{
				throw new RuntimeException('Invalid IM history message');
			}

			$ids[] = $id;
			if ((int)$senderId === 0)
			{
				$systemIds[] = $id;
			}

			$lastId = $id;
			$lastDate = $date->getTimestamp();
		}

		$foundMessageId = null;
		if ($systemIds)
		{
			foreach ($this->loadMessages($systemIds) as $message)
			{
				if ($message->getChatId() !== $chatId || $message->getAuthorId() !== 0)
				{
					continue;
				}

				$keyboard = $message->getParams()->get(Params::KEYBOARD)->getValue();
				if (!is_array($keyboard))
				{
					continue;
				}

				foreach ($keyboard as $button)
				{
					if (
						is_array($button)
						&& ($button['TYPE'] ?? null) === 'BUTTON'
						&& ($button['LINK'] ?? null) === '/task/comments/' . $taskId . '/'
					)
					{
						$foundMessageId = $message->getId();

						break 2;
					}
				}
			}
		}

		return [
			'foundMessageId' => $foundMessageId,
			'lastId' => $lastId,
			'lastDate' => $lastDate,
			'exhausted' => count($ids) < $limit,
		];
	}

	protected function findIds(array $filter, int $limit): array
	{
		return MessageCollection::find($filter, ['ID' => 'DESC'], $limit, null, ['ID'])->getIds();
	}

	protected function loadHistory(
		int $chatId,
		int $windowStartId,
		int $windowEndId,
		int $lastId,
		int $lastDate,
		int $limit,
	): array|false
	{
		return (new CIMChat(0))->GetLastMessageLimit(
			$chatId, $windowStartId, $windowEndId, false, false, 'ASC', $limit, $lastId, $lastDate,
		);
	}

	protected function loadMessages(array $ids): MessageCollection
	{
		return (new MessageCollection($ids))->fillParams();
	}

	private function limit(int $limit): int
	{
		return max(1, min(100, $limit));
	}
}
