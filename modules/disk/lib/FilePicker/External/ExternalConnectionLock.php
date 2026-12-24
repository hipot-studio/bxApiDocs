<?php

declare(strict_types=1);

namespace Bitrix\Disk\FilePicker\External;

use Bitrix\Main\Application;
use Bitrix\Main\Data\ConnectionPool;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\DB\PgsqlConnection;

final class ExternalConnectionLock
{
	public const DEFAULT_WAIT_SECONDS = 2;
	private const REFRESH_WAIT_SECONDS = 30;

	private function __construct(
		private readonly Connection $connection,
		private readonly string $key,
	)
	{
	}

	public static function acquire(int $userId, string $serviceId, int $waitSeconds = self::DEFAULT_WAIT_SECONDS): ?self
	{
		return self::acquireForKey(
			'disk.externalPicker.' . $userId . '.' . $serviceId,
			'diskExternalPickerLock',
			'  ',
			$waitSeconds,
		);
	}

	public static function acquireImport(int $userId, int $importId): ?self
	{
		return self::acquireForKey(
			'disk.externalPicker.import.' . $userId . '.' . $importId,
			'diskExternalPickerImportLock',
			'    ',
		);
	}

	public static function acquireRefresh(int $userId, string $serviceId): ?self
	{
		return self::acquireForKey(
			'disk.externalPicker.refresh.' . $userId . '.' . $serviceId,
			'diskExternalPickerRefreshLock',
			'   ',
			self::REFRESH_WAIT_SECONDS,
		);
	}

	private static function acquireForKey(
		string $key,
		string $connectionName,
		string $charsetSuffix,
		int $waitSeconds = self::DEFAULT_WAIT_SECONDS,
	): ?self
	{
		$pool = Application::getInstance()->getConnectionPool();
		$default = ConnectionPool::DEFAULT_CONNECTION_NAME;
		$primary = $pool->getConnection($default);
		$configuration = $primary->getConfiguration();
		$overrides = ['options' => ($configuration['options'] ?? Connection::DEFERRED) & ~Connection::PERSISTENT];
		if ($primary instanceof PgsqlConnection)
		{
			// pg_connect reuses identical connection strings, including when cloned from the pool.
			$overrides['charset'] = rtrim($configuration['charset'] ?? 'UTF8') . $charsetSuffix;
		}

		$connection = $pool->cloneConnection($default, $connectionName, $overrides);
		try
		{
			if ($connection->lock($key, $waitSeconds))
			{
				return new self($connection, $key);
			}
		}
		catch (\Throwable $exception)
		{
			$connection->disconnect();
			throw $exception;
		}

		$connection->disconnect();

		return null;
	}

	public function release(): void
	{
		if (!$this->connection->isConnected())
		{
			return;
		}

		try
		{
			$this->connection->unlock($this->key);
		}
		finally
		{
			$this->connection->disconnect();
		}
	}
}
