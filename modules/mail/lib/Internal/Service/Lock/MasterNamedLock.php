<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\Lock;

use Bitrix\Mail\Internal\Exception\LockNotAcquiredException;
use Bitrix\Main\Application;
use Bitrix\Main\Data\ConnectionPool;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\DB\MysqlCommonConnection;

/**
 * A named database lock taken and released on the master.
 *
 * Connection::lock() and unlock() switch to the master on MySQL only: on PostgreSQL with a replica
 * the release may go to another server and leave the lock held. While the lock is held, the pool stays
 * in the master-only mode, so the work under it and the release run on the master that took it. The
 * lock is released before the mode is switched off, also when the action throws.
 */
final class MasterNamedLock
{
	private readonly Connection $connection;
	private readonly ConnectionPool $pool;

	public function __construct(?Connection $connection = null, ?ConnectionPool $pool = null)
	{
		$this->connection = $connection ?? Application::getConnection();
		$this->pool = $pool ?? Application::getInstance()->getConnectionPool();
	}

	/**
	 * @template T
	 * @param callable(): T $action runs while the lock is held
	 * @return T
	 * @throws LockNotAcquiredException when the lock is not taken within the timeout
	 */
	public function run(string $name, int $timeoutSeconds, callable $action): mixed
	{
		$connection = $this->createLockConnection();
		$this->pool->useMasterOnly(true);
		$isLocked = false;

		try
		{
			$isLocked = $connection->lock($name, $timeoutSeconds);
			if (!$isLocked)
			{
				throw new LockNotAcquiredException($name);
			}

			return $action();
		}
		finally
		{
			try
			{
				if ($isLocked)
				{
					$connection->unlock($name);
				}
			}
			finally
			{
				try
				{
					if ($connection !== $this->connection)
					{
						$connection->disconnect();
					}
				}
				finally
				{
					$this->pool->useMasterOnly(false);
				}
			}
		}
	}

	private function createLockConnection(): Connection
	{
		if (!($this->connection instanceof MysqlCommonConnection))
		{
			return $this->connection;
		}

		// MySQL 5.6 replaces the session's previous named lock on every GET_LOCK.
		// Use a fresh non-persistent session per run, including nested runs on this instance.
		$configuration = $this->connection->getConfiguration();
		$configuration['options'] = (int)($configuration['options'] ?? Connection::DEFERRED)
			& ~Connection::PERSISTENT;
		$class = $this->connection::class;

		return new $class($configuration);
	}
}
