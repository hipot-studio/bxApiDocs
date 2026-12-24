<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Repository;

use Bitrix\AiAssistant\Core\Enum\MessageVoteValue;
use Bitrix\AiAssistant\Core\Model\MessageVoteTable;
use Bitrix\Main\Application;
use Bitrix\Main\Type\DateTime;

class MessageVoteRepository
{
	public function upsert(
		int $messageId,
		int $chatId,
		int $userId,
		int $botId,
		?string $botCode,
		MessageVoteValue $value,
	): bool
	{
		$now = new DateTime();
		$connection = Application::getConnection();
		$sqlHelper = $connection->getSqlHelper();

		$insertFields = [
			'MESSAGE_ID' => $messageId,
			'USER_ID' => $userId,
			'CHAT_ID' => $chatId,
			'BOT_ID' => $botId,
			'BOT_CODE' => $botCode,
			'VALUE' => $value->value,
			'CREATED_AT' => $now,
			'UPDATED_AT' => $now,
			'SYNC_REQUIRED' => 'N',
		];
		$updateFields = [
			'CHAT_ID' => $chatId,
			'BOT_ID' => $botId,
			'BOT_CODE' => $botCode,
			'VALUE' => $value->value,
			'UPDATED_AT' => $now,
			'SYNC_REQUIRED' => 'Y',
		];

		$queries = $sqlHelper->prepareMerge(
			MessageVoteTable::getTableName(),
			['MESSAGE_ID', 'USER_ID'],
			$insertFields,
			$updateFields,
		);

		foreach ($queries as $query)
		{
			$connection->queryExecute($query);
		}

		return true;
	}

	public function getByMessageIds(array $messageIds, int $userId): array
	{
		$messageIds = array_values(array_unique(array_filter(array_map('intval', $messageIds))));
		if (empty($messageIds) || $userId <= 0)
		{
			return [];
		}

		$rows = MessageVoteTable::query()
			->setSelect(['MESSAGE_ID', 'VALUE'])
			->whereIn('MESSAGE_ID', $messageIds)
			->where('USER_ID', $userId)
			->fetchAll()
		;

		$result = [];
		foreach ($rows as $row)
		{
			$result[(int)$row['MESSAGE_ID']] = (string)$row['VALUE'];
		}

		return $result;
	}

	public function lockForUser(int $messageId, int $userId): bool
	{
		$row = Application::getConnection()->query(
			'SELECT MESSAGE_ID FROM ' . MessageVoteTable::getTableName()
			. ' WHERE MESSAGE_ID = ' . $messageId . ' AND USER_ID = ' . $userId . ' FOR UPDATE',
		)->fetch();

		return $row !== false;
	}

	private function lockByMessageId(int $messageId): void
	{
		Application::getConnection()->query(
			'SELECT MESSAGE_ID FROM ' . MessageVoteTable::getTableName()
			. ' WHERE MESSAGE_ID = ' . $messageId . ' FOR UPDATE',
		)->fetchAll();
	}

	public function deleteForUser(int $messageId, int $userId): bool
	{
		if ($messageId <= 0 || $userId <= 0)
		{
			return false;
		}

		return MessageVoteTable::delete(['MESSAGE_ID' => $messageId, 'USER_ID' => $userId])->isSuccess();
	}

	public function deleteByMessageId(
		int $messageId,
		bool $synchronizeFeedback = false,
		?string $traceId = null,
		?string $portalBaseUrl = null,
	): void
	{
		if ($messageId <= 0)
		{
			return;
		}

		$connection = Application::getConnection();
		$syncRepository = new MessageVoteSyncRepository($connection);
		$connection->startTransaction();
		try
		{
			$this->lockByMessageId($messageId);
			$syncRepository->queueRemovalsForMessage(
				$messageId,
				$synchronizeFeedback,
				$traceId,
				$portalBaseUrl,
			);
			MessageVoteTable::deleteByFilter(['=MESSAGE_ID' => $messageId]);
			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();
			throw $exception;
		}
	}
}
