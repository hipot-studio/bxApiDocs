<?php

namespace Bitrix\BIConnector\Internal\Operation\Builder\Placement;

use Bitrix\BIConnector\Integration\Superset\Model\SupersetDashboardGroupBindingTable;
use Bitrix\BIConnector\Integration\Superset\Model\SupersetDashboardTable;
use Bitrix\BIConnector\Integration\Superset\Model\SupersetScopeTable;
use Bitrix\BIConnector\Internal\Integration\Im\DashboardDiscussionChatAccessSyncScheduler;
use Bitrix\BIConnector\Internal\Operation\Builder\Actor;
use Bitrix\BIConnector\Internal\Operation\Builder\Refusal;
use Bitrix\BIConnector\Superset\Logger\AiToolsLogger;
use Bitrix\Main\Application;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\DB\SqlExpression;

final class PlacementWriter
{
	/** Persists a trusted plan; entry points use saveCommand() to authorize under the dashboard lock. */
	public function save(PlacementPlan $plan): Result
	{
		if (!$plan->isChanged())
		{
			return (new Result())->setData($plan->preview());
		}

		return $this->saveInTransaction(
			$plan->getDashboardId(),
			static fn(): Result => (new Result())->setData(['plan' => $plan]),
		);
	}

	public function saveCommand(PlacementCommand $command, Actor $actor, PlacementPlanner $planner): Result
	{
		if (Application::getConnection()->isTransactionActive())
		{
			$result = $planner->plan($command, $actor);

			return $result->isSuccess() ? $this->save($result->getData()['plan']) : $result;
		}

		return $this->saveInTransaction(
			$command->dashboardId,
			fn(): Result => $planner->plan($command, $actor),
			true,
		);
	}

	private function saveInTransaction(int $dashboardId, \Closure $loadPlan, bool $lockDashboard = false): Result
	{
		$connection = Application::getConnection();
		$context = ['operation' => 'placement.save', 'dashboardId' => $dashboardId];
		if ($connection->isTransactionActive())
		{
			return Refusal::unavailableBi([], $context);
		}

		$isPlanning = false;
		try
		{
			$connection->startTransaction();
			if ($lockDashboard)
			{
				$connection->query((new SqlExpression(
					'SELECT ?# FROM ?# WHERE ?# = ?i FOR UPDATE',
					'ID', SupersetDashboardTable::getTableName(), 'ID', $dashboardId,
				))->compile())->fetch();
			}
			$isPlanning = true;
			$planned = $loadPlan();
			$isPlanning = false;
			if (!$planned->isSuccess())
			{
				$connection->rollbackTransaction();

				return $planned;
			}
			$plan = $planned->getData()['plan'];
			if (!$plan->isChanged())
			{
				$connection->commitTransaction();

				return (new Result())->setData($plan->preview());
			}
			$result = $this->saveDelta(
				SupersetDashboardGroupBindingTable::class,
				'GROUP_ID',
				$plan->getDashboardId(),
				$plan->getBeforeGroupIds(),
				$plan->getAfterGroupIds(),
			);
			if ($result->isSuccess())
			{
				$result = $this->saveDelta(
					SupersetScopeTable::class,
					'SCOPE_CODE',
					$plan->getDashboardId(),
					$plan->getBeforeScopeCodes(),
					$plan->getAfterScopeCodes(),
				);
			}
			if (!$result->isSuccess())
			{
				$connection->rollbackTransaction();

				return Refusal::unavailableBi($result->getErrors(), $context);
			}
			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			$errors = [new Error($exception->getMessage())];
			if ($connection->isTransactionActive())
			{
				try
				{
					$connection->rollbackTransaction();
				}
				catch (\Throwable $rollbackException)
				{
					$errors[] = new Error($rollbackException->getMessage());
				}
			}

			if ($isPlanning)
			{
				throw $exception;
			}

			return Refusal::unavailableBi($errors, $context);
		}

		if ($plan->groupsChanged())
		{
			try
			{
				(new DashboardDiscussionChatAccessSyncScheduler())->scheduleDashboardIds([$plan->getDashboardId()]);
			}
			catch (\Throwable $exception)
			{
				try
				{
					AiToolsLogger::logErrors([new Error($exception->getMessage())], [
						'stage' => 'placement.schedule_chat_access',
					] + $context);
				}
				catch (\Throwable)
				{
					// The committed placement stays successful even if reporting the scheduling failure fails.
				}
			}
		}

		return (new Result())->setData($plan->preview());
	}

	private function saveDelta(string $table, string $field, int $dashboardId, array $before, array $after): Result
	{
		if ($before === $after)
		{
			return new Result();
		}

		$removed = array_fill_keys(array_diff($before, $after), true);
		$present = [];
		$rows = $table::query()->setSelect(['ID', $field])->where('DASHBOARD_ID', $dashboardId)->exec();
		while ($row = $rows->fetch())
		{
			$value = $row[$field];
			if (isset($removed[$value]))
			{
				$result = $table::delete($row['ID']);
				if (!$result->isSuccess())
				{
					return $result;
				}
			}
			else
			{
				$present[$value] = true;
			}
		}
		foreach (array_diff($after, $before) as $value)
		{
			if (!isset($present[$value]))
			{
				$result = $table::add(['DASHBOARD_ID' => $dashboardId, $field => $value]);
				if (!$result->isSuccess())
				{
					return $result;
				}
				$present[$value] = true;
			}
		}

		return new Result();
	}
}
