<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Traits;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\DB\TransactionException;
use Throwable;

trait TransactionTrait
{
	protected function transaction(callable $callback): mixed
	{
		$connection = Application::getConnection();
		$connection->startTransaction();

		try
		{
			$result = $callback();
			$connection->commitTransaction();

			return $result;
		}
		catch (Throwable $throwable)
		{
			$this->rollbackTransaction($connection);

			throw $throwable;
		}
	}

	protected function rollbackTransaction(Connection $connection): void
	{
		try
		{
			$connection->rollbackTransaction();
		}
		catch (TransactionException)
		{
			// nested rollback already reverted to the savepoint; main reports it as unsupported
		}
	}
}
