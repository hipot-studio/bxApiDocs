<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RequestTemplate\Repository;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\DB\TransactionException;
use Bitrix\Main\Result;

/**
 * Several writes of the catalog that stand or fall together.
 */
final class Transaction
{
	/** The connection signals a rollback to a savepoint with this exception; the rollback itself is done. */
	private const NESTED_ROLLBACK_MESSAGE = 'Nested rollbacks are unsupported.';

	/**
	 * Commits what the steps wrote only when they all succeeded; a failed result or an exception
	 * rolls everything back. An exception is thrown on after the rollback.
	 *
	 * @param callable(): Result $write
	 */
	public static function run(callable $write): Result
	{
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			$written = $write();
		}
		catch (\Throwable $exception)
		{
			self::rollback($connection);

			throw $exception;
		}

		if ($written->isSuccess())
		{
			$connection->commitTransaction();
		}
		else
		{
			self::rollback($connection);
		}

		return $written;
	}

	private static function rollback(Connection $connection): void
	{
		try
		{
			$connection->rollbackTransaction();
		}
		catch (TransactionException $exception)
		{
			if ($exception->getMessage() !== self::NESTED_ROLLBACK_MESSAGE)
			{
				throw $exception;
			}
		}
	}
}
