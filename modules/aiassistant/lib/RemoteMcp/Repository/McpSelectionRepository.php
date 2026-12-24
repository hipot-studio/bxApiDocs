<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Repository;

use Bitrix\AiAssistant\Model\AiAssistantProfileTable;
use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Result;
use Bitrix\Main\SystemException;
use Bitrix\Main\Type\DateTime;
use Throwable;

class McpSelectionRepository
{
	private const MODULE_ID = 'aiassistant';
	private const ENTITY_TYPE = 'copilot_user_chat';
	private const BLOCK_TYPE = 'mcp_selection';
	private const DATA_KEY = 'selected_mcp_auth';
	private const RIGHTS_MODE = 'NO_CHECK';
	private const VALUE_FIELD = 'authIds';
	private const LEGACY_VALUE_FIELD = 'authId';
	private const LOCK_NAME_PREFIX = 'aia_mcp_selection_';
	private const LOCK_TIMEOUT_SECONDS = 3;

	/**
	 * @return list<int>
	 */
	public function get(int $userId, int $chatId): array
	{
		try
		{
			$row = $this->fetchNewestRow($userId, $chatId);
			if ($row === null)
			{
				return [];
			}

			$authIds = $this->extractAuthIds($row);
			if ($authIds !== null)
			{
				return $authIds;
			}

			return $this->cleanupMalformedSelection($userId, $chatId);
		}
		catch (Throwable $e)
		{
			$failure = $this->wrapException('Unable to read MCP selection', $e);
			$this->logException($failure);

			throw $failure;
		}
	}

	/**
	 * Read only counterpart of get() for the callers that run while the user waits for a response.
	 * A malformed row is reported as no selection and left in place: the cleanup belongs to the write
	 * path, so this one never takes the lock, never opens a transaction and never deletes a row.
	 *
	 * @return list<int>
	 */
	public function peek(int $userId, int $chatId): array
	{
		try
		{
			$row = $this->fetchNewestRow($userId, $chatId);

			return $row === null ? [] : ($this->extractAuthIds($row) ?? []);
		}
		catch (Throwable $e)
		{
			$failure = $this->wrapException('Unable to read MCP selection', $e);
			$this->logException($failure);

			throw $failure;
		}
	}

	/**
	 * @param list<int> $authIds
	 */
	public function save(int $userId, int $chatId, array $authIds): void
	{
		$authIds = $this->normalizeAuthIds($authIds);

		$this->executeMutationUnderLock(
			$userId,
			$chatId,
			function () use ($userId, $chatId, $authIds): void
			{
				if ($authIds === [])
				{
					$this->deleteByLogicalKey($userId, $chatId);

					return;
				}

				$rows = $this->fetchRows($userId, $chatId);
				$this->writeSnapshot($userId, $chatId, $rows, $authIds);
			},
			'MCP selection save',
		);
	}

	public function clear(int $userId, int $chatId): void
	{
		$this->executeMutationUnderLock(
			$userId,
			$chatId,
			function () use ($userId, $chatId): void
			{
				$this->deleteByLogicalKey($userId, $chatId);
			},
			'MCP selection clear',
		);
	}

	/**
	 * @param list<int> $expectedIds
	 * @param list<int> $replacementIds
	 */
	public function replaceIfMatches(
		int $userId,
		int $chatId,
		array $expectedIds,
		array $replacementIds,
	): void
	{
		$expectedIds = $this->normalizeAuthIds($expectedIds);
		$replacementIds = $this->normalizeAuthIds($replacementIds);

		$this->executeMutationUnderLock(
			$userId,
			$chatId,
			function () use ($userId, $chatId, $expectedIds, $replacementIds): void
			{
				$rows = $this->fetchRows($userId, $chatId);
				$currentIds = $rows === [] ? [] : $this->extractAuthIds($rows[0]);

				if ($currentIds === null || $currentIds !== $expectedIds)
				{
					return;
				}

				if ($replacementIds === [])
				{
					$this->deleteByLogicalKey($userId, $chatId);

					return;
				}

				$this->writeSnapshot($userId, $chatId, $rows, $replacementIds);
			},
			'MCP selection conditional replace',
		);
	}

	/**
	 * @return list<int>
	 */
	private function cleanupMalformedSelection(int $userId, int $chatId): array
	{
		$authIds = [];
		$malformedSelectionRemoved = false;

		$this->executeMutationUnderLock(
			$userId,
			$chatId,
			function () use ($userId, $chatId, &$authIds, &$malformedSelectionRemoved): void
			{
				$rows = $this->fetchRows($userId, $chatId);
				if ($rows === [])
				{
					return;
				}

				$currentIds = $this->extractAuthIds($rows[0]);
				if ($currentIds !== null)
				{
					$authIds = $currentIds;

					return;
				}

				$this->deleteRows($rows, 'Malformed MCP selection cleanup');
				$malformedSelectionRemoved = true;
			},
			'Malformed MCP selection cleanup',
		);

		if ($malformedSelectionRemoved)
		{
			$this->logException(new SystemException(sprintf(
				'Malformed MCP selection removed for user %d and chat %d',
				$userId,
				$chatId,
			)));
		}

		return $authIds;
	}

	private function executeMutationUnderLock(
		int $userId,
		int $chatId,
		callable $mutation,
		string $operationName,
	): void
	{
		$connection = $this->getConnection();
		$lockName = $this->buildLockName($userId, $chatId);
		$locked = false;
		$failure = null;

		try
		{
			if (!$connection->lock($lockName, self::LOCK_TIMEOUT_SECONDS))
			{
				throw new SystemException($operationName . ' failed: unable to acquire DB lock');
			}

			$locked = true;
			$this->runInTransaction($mutation, $operationName);
		}
		catch (Throwable $e)
		{
			$failure = $this->wrapException($operationName . ' failed', $e);
		}
		finally
		{
			if ($locked)
			{
				try
				{
					if (!$connection->unlock($lockName))
					{
						throw new SystemException($operationName . ' failed: unable to release DB lock');
					}
				}
				catch (Throwable $unlockFailure)
				{
					$failure = $failure === null
						? $this->wrapException($operationName . ' failed', $unlockFailure)
						: $this->appendFailure($failure, 'DB lock release failed', $unlockFailure);
				}
			}
		}

		if ($failure !== null)
		{
			throw $failure;
		}
	}

	private function runInTransaction(callable $operation, string $operationName): void
	{
		$connection = $this->getConnection();
		$transactionStarted = false;

		try
		{
			$connection->startTransaction();
			$transactionStarted = true;

			$operation();

			$connection->commitTransaction();
			$transactionStarted = false;
		}
		catch (Throwable $failure)
		{
			$rollbackFailure = null;
			if ($transactionStarted)
			{
				try
				{
					$connection->rollbackTransaction();
				}
				catch (Throwable $e)
				{
					$rollbackFailure = $e;
				}
			}

			$exception = $this->wrapException($operationName . ' transaction failed', $failure);
			if ($rollbackFailure !== null)
			{
				$exception = $this->appendFailure($exception, 'Transaction rollback failed', $rollbackFailure);
			}

			throw $exception;
		}
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	protected function fetchRows(int $userId, int $chatId, ?int $limit = null): array
	{
		$query = AiAssistantProfileTable::query()
			->setSelect(['ID', 'DATA_VALUE', 'UPDATED_AT'])
			->where('MODULE_ID', self::MODULE_ID)
			->where('ENTITY_TYPE', self::ENTITY_TYPE)
			->where('ENTITY_ID', $this->buildEntityId($userId, $chatId))
			->where('BLOCK_TYPE', self::BLOCK_TYPE)
			->where('DATA_KEY', self::DATA_KEY)
			->where('RIGHTS_MODE', self::RIGHTS_MODE)
			->setOrder([
				'UPDATED_AT' => 'DESC',
				'ID' => 'DESC',
			]);

		if ($limit !== null)
		{
			$query->setLimit($limit);
		}

		$rows = [];
		$result = $query->exec();
		while ($row = $result->fetch())
		{
			$rows[] = $row;
		}

		return $rows;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function fetchNewestRow(int $userId, int $chatId): ?array
	{
		return $this->fetchRows($userId, $chatId, 1)[0] ?? null;
	}

	/**
	 * @param array<string, mixed> $row
	 * @return list<int>|null
	 */
	private function extractAuthIds(array $row): ?array
	{
		$dataValue = $row['DATA_VALUE'] ?? null;
		if (!is_array($dataValue) || count($dataValue) !== 1)
		{
			return null;
		}

		if (array_key_exists(self::VALUE_FIELD, $dataValue))
		{
			$authIds = $dataValue[self::VALUE_FIELD];
			if (!is_array($authIds) || $authIds === [] || !array_is_list($authIds))
			{
				return null;
			}

			$normalizedIds = [];
			$seenIds = [];
			foreach ($authIds as $authId)
			{
				if (!is_int($authId) || $authId <= 0 || isset($seenIds[$authId]))
				{
					return null;
				}

				$seenIds[$authId] = true;
				$normalizedIds[] = $authId;
			}

			return $normalizedIds;
		}

		if (!array_key_exists(self::LEGACY_VALUE_FIELD, $dataValue))
		{
			return null;
		}

		$authId = $dataValue[self::LEGACY_VALUE_FIELD];

		return is_int($authId) && $authId > 0 ? [$authId] : null;
	}

	/**
	 * @param array<int, array<string, mixed>> $rows
	 * @param list<int> $authIds
	 */
	private function writeSnapshot(
		int $userId,
		int $chatId,
		array $rows,
		array $authIds,
	): void
	{
		$now = new DateTime();
		$dataValue = [self::VALUE_FIELD => $authIds];

		if ($rows === [])
		{
			$result = AiAssistantProfileTable::add([
				'MODULE_ID' => self::MODULE_ID,
				'ENTITY_TYPE' => self::ENTITY_TYPE,
				'ENTITY_ID' => $this->buildEntityId($userId, $chatId),
				'BLOCK_TYPE' => self::BLOCK_TYPE,
				'DATA_KEY' => self::DATA_KEY,
				'DATA_VALUE' => $dataValue,
				'RIGHTS_MODE' => self::RIGHTS_MODE,
				'UPDATED_AT' => $now,
			]);
			$this->assertOrmResult($result, 'MCP selection insert');

			return;
		}

		$currentRow = array_shift($rows);
		$currentId = (int)($currentRow['ID'] ?? 0);
		if ($currentId <= 0)
		{
			throw new SystemException('MCP selection update failed: invalid row ID');
		}

		if (($currentRow['DATA_VALUE'] ?? null) !== $dataValue)
		{
			$result = AiAssistantProfileTable::update($currentId, [
				'DATA_VALUE' => $dataValue,
				'UPDATED_AT' => $now,
			]);
			$this->assertOrmResult($result, 'MCP selection update');
		}

		$this->deleteRows($rows, 'MCP selection duplicate cleanup');
	}

	/**
	 * @param array<mixed> $authIds
	 * @return list<int>
	 */
	private function normalizeAuthIds(array $authIds): array
	{
		if (!array_is_list($authIds))
		{
			throw new SystemException('Invalid MCP selection: authorization IDs must be a list');
		}

		$normalizedIds = [];
		$seenIds = [];
		foreach ($authIds as $authId)
		{
			if (!is_int($authId) || $authId <= 0)
			{
				throw new SystemException('Invalid MCP selection: authorization IDs must be positive integers');
			}

			if (isset($seenIds[$authId]))
			{
				continue;
			}

			$seenIds[$authId] = true;
			$normalizedIds[] = $authId;
		}

		return $normalizedIds;
	}

	/**
	 * @param array<int, array<string, mixed>> $rows
	 */
	private function deleteRows(array $rows, string $operationName): void
	{
		$ids = [];
		foreach ($rows as $row)
		{
			$id = (int)($row['ID'] ?? 0);
			if ($id <= 0)
			{
				throw new SystemException($operationName . ' failed: invalid row ID');
			}

			$ids[] = $id;
		}

		if ($ids === [])
		{
			return;
		}

		try
		{
			AiAssistantProfileTable::deleteByFilter(['=ID' => $ids]);
		}
		catch (\Throwable $e)
		{
			throw new SystemException(
				$operationName . ' failed: ' . $e->getMessage(),
				0,
				'',
				0,
				$e,
			);
		}
	}

	private function deleteByLogicalKey(int $userId, int $chatId): void
	{
		AiAssistantProfileTable::deleteByFilter([
			'=MODULE_ID' => self::MODULE_ID,
			'=ENTITY_TYPE' => self::ENTITY_TYPE,
			'=ENTITY_ID' => $this->buildEntityId($userId, $chatId),
			'=BLOCK_TYPE' => self::BLOCK_TYPE,
			'=DATA_KEY' => self::DATA_KEY,
			'=RIGHTS_MODE' => self::RIGHTS_MODE,
		]);
	}

	private function assertOrmResult(Result $result, string $operationName): void
	{
		if ($result->isSuccess())
		{
			return;
		}

		$errorMessage = implode('; ', $result->getErrorMessages());
		throw new SystemException(sprintf(
			'%s failed%s',
			$operationName,
			$errorMessage === '' ? '' : ': ' . $errorMessage,
		));
	}

	private function buildEntityId(int $userId, int $chatId): string
	{
		return $userId . ':' . $chatId;
	}

	private function buildLockName(int $userId, int $chatId): string
	{
		$keyHash = substr(hash('sha256', $this->buildEntityId($userId, $chatId)), 0, 40);

		return self::LOCK_NAME_PREFIX . $keyHash;
	}

	protected function getConnection(): Connection
	{
		return Application::getConnection();
	}

	private function wrapException(string $message, Throwable $previous): SystemException
	{
		return new SystemException(
			$message . ': ' . $previous->getMessage(),
			(int)$previous->getCode(),
			'',
			0,
			$previous,
		);
	}

	private function appendFailure(
		SystemException $primary,
		string $message,
		Throwable $secondary,
	): SystemException
	{
		return new SystemException(
			sprintf('%s; %s: %s', $primary->getMessage(), $message, $secondary->getMessage()),
			$primary->getCode(),
			'',
			0,
			$primary,
		);
	}

	private function logException(Throwable $exception): void
	{
		try
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);
		}
		catch (Throwable)
		{
		}
	}
}
