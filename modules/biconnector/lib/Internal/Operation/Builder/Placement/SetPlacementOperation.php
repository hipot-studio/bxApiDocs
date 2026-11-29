<?php

namespace Bitrix\BIConnector\Internal\Operation\Builder\Placement;

use Bitrix\BIConnector\Internal\Operation\Builder\Actor;
use Bitrix\BIConnector\Internal\Operation\Builder\FailureCode;
use Bitrix\BIConnector\Superset\Logger\AiToolsLogger;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

final class SetPlacementOperation
{
	private readonly PlacementPlanner $planner;
	private readonly PlacementWriter $writer;
	private readonly PlacementReader $reader;

	public function __construct(
		?PlacementPlanner $planner = null,
		?PlacementWriter $writer = null,
		?PlacementReader $reader = null,
	)
	{
		$this->planner = $planner ?? new PlacementPlanner();
		$this->writer = $writer ?? new PlacementWriter();
		$this->reader = $reader ?? new PlacementReader();
	}

	public function preview(PlacementCommand $command, Actor $actor): Result
	{
		$result = $this->planner->plan($command, $actor);
		if (!$result->isSuccess())
		{
			return $result;
		}

		return (new Result())->setData($result->getData()['plan']->preview());
	}

	public function execute(PlacementCommand $command, Actor $actor): Result
	{
		$saved = $this->writer->saveCommand($command, $actor, $this->planner);
		if (!$saved->isSuccess())
		{
			return $saved;
		}
		$identity = ['dashboardId' => $command->dashboardId, 'changed' => (bool)$saved->getData()['changed']];
		try
		{
			$read = $this->reader->read($command->dashboardId, $actor);
			if ($read->isSuccess())
			{
				return (new Result())->setData([...$read->getData(), 'changed' => $identity['changed']]);
			}
			if ($read->getError()->getCode() !== FailureCode::AccessDenied->value)
			{
				$this->logReadFailure($read->getErrors(), $command->dashboardId, $actor);
			}
		}
		catch (\Throwable $exception)
		{
			$this->logReadFailure([new Error($exception->getMessage())], $command->dashboardId, $actor);
		}

		return (new Result())->setData($identity);
	}

	/** @param Error[] $errors */
	private function logReadFailure(array $errors, int $dashboardId, Actor $actor): void
	{
		try
		{
			AiToolsLogger::logErrors($errors, [
				'stage' => 'placement.read_after_save', 'dashboard_id' => $dashboardId, 'user_id' => $actor->userId,
			]);
		}
		catch (\Throwable)
		{
			// Reporting a failed read cannot turn a confirmed save into a failed write.
		}
	}
}
