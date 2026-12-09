<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Task;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Tasks\V2\Internal\Service\Task\Mutation\TaskMutationScope;
use Throwable;

class TaskChatAvatarLock
{
	private const LOCK_PREFIX = 'tasks_chat_avatar_retry_';

	public function run(
		int $taskId,
		int $timeout,
		callable $operation,
		?callable $afterCommit = null,
		?callable $afterRollback = null,
	): bool
	{
		$lockName = self::name($taskId);
		$transactionOpen = false;
		$locked = false;
		$operationFailed = false;

		$this->useMasterOnly(true);
		try
		{
			$connection = $this->getConnection();
			$connection->startTransaction();
			$transactionOpen = true;
			try
			{
				$taskExists = $this->lockTaskRow($connection, $taskId);
				$locked = $connection->lock($lockName, $timeout);
				if (!$locked)
				{
					return false;
				}

				try
				{
					$operation($taskExists);
				}
				catch (Throwable $exception)
				{
					$operationFailed = true;

					throw $exception;
				}
				$connection->commitTransaction();
				$transactionOpen = false;
				if ($afterCommit !== null)
				{
					$afterCommit();
				}

				return true;
			}
			finally
			{
				try
				{
					if ($transactionOpen)
					{
						TaskMutationScope::rollbackTransaction($connection);
						$transactionOpen = false;
						if ($locked && $operationFailed && $afterRollback !== null)
						{
							$afterRollback();
						}
					}
				}
				finally
				{
					if ($locked)
					{
						$connection->unlock($lockName);
					}
				}
			}
		}
		finally
		{
			$this->useMasterOnly(false);
		}
	}

	public static function name(int $taskId): string
	{
		return self::LOCK_PREFIX . $taskId;
	}

	protected function lockTaskRow(Connection $connection, int $taskId): bool
	{
		$query = new SqlExpression('SELECT ID FROM b_tasks WHERE ID = ?i FOR UPDATE', $taskId);
		$query->setConnection($connection);

		return (bool)$connection->query($query->compile())->fetch();
	}

	protected function getConnection(): Connection
	{
		return Application::getConnection();
	}

	protected function useMasterOnly(bool $masterOnly): void
	{
		Application::getInstance()->getConnectionPool()->useMasterOnly($masterOnly);
	}
}
