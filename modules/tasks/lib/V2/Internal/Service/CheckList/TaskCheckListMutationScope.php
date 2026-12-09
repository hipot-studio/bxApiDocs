<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\CheckList;

use Bitrix\Main;
use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Tasks\Util;
use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Service\Task\Mutation\TaskMutationLock;
use Bitrix\Tasks\V2\Internal\Service\Task\Mutation\TaskMutationRegistry;
use Bitrix\Tasks\V2\Internal\Service\Task\Mutation\TaskMutationScope;

class TaskCheckListMutationScope
{
	private readonly TaskMutationRegistry $registry;
	private readonly TaskMutationLock $lock;
	private readonly Connection $connection;

	public function __construct(
		?TaskMutationRegistry $registry = null,
		?TaskMutationLock $lock = null,
		?Connection $connection = null,
	)
	{
		$container = Container::getInstance();
		$this->registry = $registry ?? $container->get(TaskMutationRegistry::class);
		$this->lock = $lock ?? $container->get(TaskMutationLock::class);
		$this->connection = $connection ?? Application::getConnection();
	}

	public function run(int $taskId, callable $callback): mixed
	{
		$ownsTransaction = $this->registry->active($this->connection) === null;
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);

		try
		{
			try
			{
				return $this->registry->run(
					$this->connection,
					function (TaskMutationScope $scope) use ($taskId, $callback): mixed {
						if (!$scope->holds($taskId))
						{
							$this->lock->acquire($taskId, $scope);
						}

						$result = $callback();
						if (
							($result instanceof Main\Result || $result instanceof Util\Result)
							&& !$result->isSuccess()
						)
						{
							throw new TaskCheckListMutationResultException($result);
						}

						return $result;
					},
				);
			}
			catch (TaskCheckListMutationResultException $exception)
			{
				if (!$ownsTransaction)
				{
					throw $exception;
				}

				return $exception->getResult();
			}
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}
}
