<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\AiAgent\Lifecycle\Service;

use Bitrix\Main\DB\Connection;
use Bitrix\Main\DB\MysqliConnection;
use Bitrix\Main\DB\PgsqlConnection;

final class IdentityLockConnectionFactory
{
	public function create(Connection $primary): Connection
	{
		if ($primary instanceof PgsqlConnection)
		{
			return $primary;
		}

		if (!$primary instanceof MysqliConnection)
		{
			throw new \RuntimeException('Unsupported identity lock database driver');
		}

		$configuration = $primary->getConfiguration();
		$configuration['options'] = intval($configuration['options'] ?? 2) & ~Connection::PERSISTENT;
		$driver = $primary::class;
		$connection = new $driver($configuration);
		try
		{
			$connection->getResource();
		}
		catch (\Throwable $exception)
		{
			try
			{
				$connection->disconnect();
			}
			catch (\Throwable)
			{
			}

			throw $exception;
		}

		return $connection;
	}
}
