<?php

namespace Bitrix\Main\Mail\Internal;

use Bitrix\Main\DB\Connection;

/** Isolates a sender mutation without rolling back the caller's transaction on metadata rejection. */
final class SenderMutationTransaction
{
	private ?string $savepoint = null;

	public function __construct(private Connection $connection)
	{
		if ($connection->isTransactionActive())
		{
			$this->savepoint = 'sender_' . bin2hex(random_bytes(8));
			$connection->queryExecute('SAVEPOINT ' . $this->savepoint);
		}
		else
		{
			$connection->startTransaction();
		}
	}

	public function commit(): void
	{
		if ($this->savepoint !== null)
		{
			$this->connection->queryExecute('RELEASE SAVEPOINT ' . $this->savepoint);
		}
		else
		{
			$this->connection->commitTransaction();
		}
	}

	public function rollback(): void
	{
		if ($this->savepoint !== null)
		{
			$this->connection->queryExecute('ROLLBACK TO SAVEPOINT ' . $this->savepoint);
			$this->connection->queryExecute('RELEASE SAVEPOINT ' . $this->savepoint);
		}
		else
		{
			$this->connection->rollbackTransaction();
		}
	}
}
