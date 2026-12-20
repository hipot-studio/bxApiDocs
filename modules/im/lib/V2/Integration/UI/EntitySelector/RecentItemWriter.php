<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Integration\UI\EntitySelector;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\UI\EntitySelector\Dialog;

class RecentItemWriter
{
	public function save(Dialog $dialog, array $items): void
	{
		$connection = Application::getConnection();
		$started = false;
		$committing = false;

		try
		{
			$connection->startTransaction();
			$started = true;
			$dialog->saveRecentItems($items);
			// trimContextAfterWrite swallows SQL errors. On PostgreSQL that aborts the
			// transaction, and a later COMMIT rolls the write back without throwing.
			if ($this->transactionAcceptsQueries($connection))
			{
				$committing = true;
				$connection->commitTransaction();

				return;
			}
		}
		catch (\Throwable $exception)
		{
			// A failed START has not raised the transaction level. A failed COMMIT has already
			// lowered it, and the server ends that transaction itself. A rollback here would
			// push the level below zero for the rest of the request.
			if ($started && !$committing)
			{
				$this->rollback($connection);
			}

			throw new RecentItemWriteException(
				new SearchError(SearchError::SEARCH_UNAVAILABLE),
				$exception,
			);
		}

		$this->rollback($connection);
		try
		{
			// The cleanup is best-effort. Repeat the write outside the aborted transaction
			// so a failed trim does not discard the history or report success after a rollback.
			$dialog->saveRecentItems($items);
		}
		catch (\Throwable $exception)
		{
			throw new RecentItemWriteException(
				new SearchError(SearchError::SEARCH_UNAVAILABLE),
				$exception,
			);
		}
	}

	private function transactionAcceptsQueries(Connection $connection): bool
	{
		try
		{
			$connection->query('SELECT 1');

			return true;
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	private function rollback(Connection $connection): void
	{
		try
		{
			$connection->rollbackTransaction();
		}
		catch (\Throwable)
		{
			// MySQL throws after ROLLBACK TO SAVEPOINT; the savepoint is already undone.
		}
	}
}
