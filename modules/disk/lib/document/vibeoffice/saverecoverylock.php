<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice;

use Bitrix\Main\Application;
use Bitrix\Main\Data\ConnectionPool;
use Closure;

final class SaveRecoveryLock
{
	public static function tryRun(string $name, string $connectionName, Closure $operation, mixed $busy = null): mixed
	{
		$pool = Application::getInstance()->getConnectionPool();
		$primary = $pool->getConnection(ConnectionPool::DEFAULT_CONNECTION_NAME);
		// On MySQL 5.6 another named lock on the primary connection would replace this one.
		$dedicated = $primary->getType() === 'mysql';
		$connection = $dedicated
			? $pool->cloneConnection(ConnectionPool::DEFAULT_CONNECTION_NAME, $connectionName, [
				'options' => 0, 'persistent' => false, 'include_after_connected' => '',
			])
			: $primary;
		try
		{
			if (!$connection->lock($name, 0))
			{
				return $busy;
			}
			try
			{
				return $operation();
			}
			finally
			{
				$connection->unlock($name);
			}
		}
		finally
		{
			if ($dedicated)
			{
				$connection->disconnect();
			}
		}
	}
}
