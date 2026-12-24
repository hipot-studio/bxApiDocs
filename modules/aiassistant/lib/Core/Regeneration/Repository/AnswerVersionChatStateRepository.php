<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Regeneration\Repository;

use Bitrix\AiAssistant\Core\Model\MessageParamsTable;
use Bitrix\AiAssistant\Core\Repository\MessageParamsRepository;
use Bitrix\AiAssistant\Core\Service\InteractiveTurnStartLock;
use Bitrix\AiAssistant\Model\AiAssistantProfileTable;
use Bitrix\Main\Application;
use Bitrix\Main\Type\DateTime;
use RuntimeException;
use Throwable;

class AnswerVersionChatStateRepository
{
	private const DATA_KEY = 'answer_version_state';
	private ?int $transactionChatId = null;
	private array $transactionMessageIds = [];

	public function __construct(private readonly MessageParamsRepository $messageParamsRepository)
	{
	}

	public function get(int $chatId): ?array
	{
		$row = $this->getRow($chatId);
		if ($row === null)
		{
			return null;
		}
		$state = $row['DATA_VALUE'] ?? null;
		$this->validateState($state);

		return $state;
	}

	public function save(int $chatId, array $state): void
	{
		$this->validateState($state);
		$this->transaction($chatId, [], function () use ($chatId, $state): void {
			$row = $this->getRow($chatId);
			if ($row !== null)
			{
				$this->validateState($row['DATA_VALUE'] ?? null);
			}
			$fields = [
				'DATA_VALUE' => $state,
				'UPDATED_AT' => new DateTime(),
			];
			$result = $row !== null
				? AiAssistantProfileTable::update((int)$row['ID'], $fields)
				: AiAssistantProfileTable::add($fields + [
					'MODULE_ID' => 'aiassistant',
					'ENTITY_TYPE' => 'chat',
					'ENTITY_ID' => (string)$chatId,
					'BLOCK_TYPE' => 'chat_settings',
					'DATA_KEY' => self::DATA_KEY,
					'RIGHTS_MODE' => 'NO_CHECK',
				])
			;
			if (!$result->isSuccess())
			{
				throw new RuntimeException('Cannot save answer version chat state');
			}
		});
	}

	/** Resolve the complete message lock set only after acquiring the chat lock. */
	public function transactionWithMessageIds(
		int $chatId, callable $messageIds, callable $callback, bool $chatLockHeld = false,
	): mixed
	{
		$this->validateChatId($chatId);
		$connection = Application::getConnection(MessageParamsTable::getConnectionName());
		$lockName = InteractiveTurnStartLock::buildLockKey($chatId);
		if (!$chatLockHeld && !$connection->lock($lockName, 5))
		{
			throw new RuntimeException('Answer version chat state is locked');
		}
		try
		{
			return $this->transaction($chatId, $messageIds(), $callback, true);
		}
		finally
		{
			if (!$chatLockHeld)
			{
				$connection->unlock($lockName);
			}
		}
	}

	/** The caller may already own InteractiveTurnStartLock; this flag is internal, never client input. */
	public function transaction(int $chatId, array $messageIds, callable $callback, bool $chatLockHeld = false): mixed
	{
		$this->validateChatId($chatId);
		if ($this->transactionChatId !== null)
		{
			if ($chatId !== $this->transactionChatId || array_diff($messageIds, $this->transactionMessageIds) !== [])
			{
				throw new RuntimeException('Answer version transaction cannot expand its locks');
			}

			return $callback();
		}
		if (MessageParamsTable::getConnectionName() !== AiAssistantProfileTable::getConnectionName())
		{
			throw new RuntimeException('Answer version stores must use the same database connection');
		}
		$connection = Application::getConnection(MessageParamsTable::getConnectionName());
		$lockName = InteractiveTurnStartLock::buildLockKey($chatId);
		if (!$chatLockHeld && !$connection->lock($lockName, 5))
		{
			throw new RuntimeException('Answer version chat state is locked');
		}
		try
		{
			return $this->messageParamsRepository->withMessageParamsLocks(
				$messageIds,
				function () use ($connection, $chatId, $messageIds, $callback): mixed {
					$connection->startTransaction();
					$this->transactionChatId = $chatId;
					$this->transactionMessageIds = $messageIds;
					try
					{
						$result = $callback();
						$connection->commitTransaction();

						return $result;
					}
					catch (Throwable $exception)
					{
						$connection->rollbackTransaction();
						throw $exception;
					}
					finally
					{
						$this->transactionChatId = null;
						$this->transactionMessageIds = [];
					}
				},
			);
		}
		finally
		{
			if (!$chatLockHeld)
			{
				$connection->unlock($lockName);
			}
		}
	}

	private function getRow(int $chatId): ?array
	{
		$this->validateChatId($chatId);
		$rows = AiAssistantProfileTable::query()
			->setSelect(['ID', 'DATA_VALUE'])
			->where('MODULE_ID', 'aiassistant')
			->where('ENTITY_TYPE', 'chat')
			->where('ENTITY_ID', (string)$chatId)
			->where('DATA_KEY', self::DATA_KEY)
			->setLimit(2)
			->fetchAll()
		;
		if (count($rows) > 1)
		{
			throw new RuntimeException('Ambiguous answer version chat state');
		}

		return $rows[0] ?? null;
	}

	private function validateState(mixed $state): void
	{
		if (!is_array($state) || ($state['schemaVersion'] ?? null) !== 1)
		{
			throw new RuntimeException('Unsupported answer version chat state');
		}
	}

	private function validateChatId(int $chatId): void
	{
		if ($chatId <= 0)
		{
			throw new RuntimeException('Invalid answer version chat identifier');
		}
	}
}
