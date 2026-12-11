<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Binding;

use Bitrix\Main\Application;
use Bitrix\Main\Data\ConnectionPool;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\SystemException;

final class MutationBarrier
{
	private const NAME = 'crm_binding_configuration';
	private const TIMEOUT = 10;

	private ?Connection $connection = null;
	private ?ConnectionPool $pool = null;

	public function acquire(): bool
	{
		if ($this->connection !== null)
		{
			return true;
		}

		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		$acquired = false;
		try
		{
			$connection = Application::getConnection();
			$acquired = $connection->lock(self::NAME, self::TIMEOUT);
			if ($acquired)
			{
				$this->connection = $connection;
				$this->pool = $pool;
			}
		}
		finally
		{
			if (!$acquired)
			{
				$pool->useMasterOnly(false);
			}
		}

		return $acquired;
	}

	public function release(): void
	{
		if ($this->connection === null)
		{
			return;
		}

		$connection = $this->connection;
		$pool = $this->pool;
		$this->connection = null;
		$this->pool = null;
		try
		{
			if (!$connection->unlock(self::NAME))
			{
				throw new SystemException('Unable to release the CRM binding configuration lock.');
			}
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}
}
