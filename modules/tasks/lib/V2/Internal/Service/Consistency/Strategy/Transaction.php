<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Consistency\Strategy;

use Bitrix\Main\Application;
use Bitrix\Tasks\Kanban\StageMutationLock;
use Bitrix\Tasks\V2\Internal\Traits\TransactionTrait;
use Throwable;

class Transaction implements ConsistencyStrategyInterface
{
	use TransactionTrait;

	public function execute(callable $callable, array $parameters = []): mixed
	{
		$connection = Application::getConnection();

		return StageMutationLock::runInTransaction(
			$connection,
			function () use ($connection, $callable, $parameters): mixed {
				$connection->startTransaction();

				try
				{
					$result = $callable(...$parameters);

					StageMutationLock::commitTransaction($connection);

					return $result;
				}
				catch (Throwable $t)
				{
					$this->rollbackTransaction($connection);

					throw $t;
				}
			},
		);
	}
}
