<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Integration\Im;

use Bitrix\Main\Application;
use Bitrix\Main\Data\ConnectionPool;
use Bitrix\Main\DB\Connection;

class ForumCommentsMessageRetryLock
{
	private const CONNECTION_NAME = 'tasks_forum_comments_retry_lock';

	public function run(int $taskId, int $chatId, callable $operation): bool
	{
		if ($taskId <= 0 || $chatId <= 0)
		{
			return false;
		}

		$locked = false;
		$name = self::name($taskId, $chatId);
		$this->useMasterOnly(true);
		try
		{
			$connection = $this->getConnection();
			$locked = $connection->lock($name, 0);
			if (!$locked)
			{
				return false;
			}

			$operation();

			return true;
		}
		finally
		{
			try
			{
				if ($locked)
				{
					$connection->unlock($name);
				}
			}
			finally
			{
				$this->useMasterOnly(false);
			}
		}
	}

	public static function name(int $taskId, int $chatId): string
	{
		return 'tasks_forum_comments_retry_' . $taskId . '_' . $chatId;
	}

	protected function getConnection(): Connection
	{
		// MySQL before 5.7.5 releases a session's named lock when the session takes another one.
		// The operation takes the chat lock on the default connection, so the pair lock owns a separate session.
		$pool = Application::getInstance()->getConnectionPool();

		return $pool->getConnection(self::CONNECTION_NAME)
			?? $pool->cloneConnection(ConnectionPool::DEFAULT_CONNECTION_NAME, self::CONNECTION_NAME)
		;
	}

	protected function useMasterOnly(bool $mode): void
	{
		Application::getInstance()->getConnectionPool()->useMasterOnly($mode);
	}
}
