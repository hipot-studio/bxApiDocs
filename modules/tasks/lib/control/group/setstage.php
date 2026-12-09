<?php

declare(strict_types=1);

namespace Bitrix\Tasks\Control\Group;

use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Bitrix\Tasks\Control\Group\Stage\BoardTaskResolver;
use Bitrix\Tasks\Control\Group\Stage\StageMover;
use Bitrix\Tasks\V2\Public\Service\TaskStatusService;

/**
 * Moves every task of the chunk to the target stage of the board. The only implementation of the
 * mass stage move: the group action controller and the compatibility branch of the kanban component
 * both run it.
 *
 * Board level rights and the ownership of the stage entity are checked by the caller; here a task is
 * refused when it is unreadable, absent from the board or rejected by the stage own update access.
 * A refused task never stops the rest of the chunk.
 */
class SetStage
{
	/**
	 * Cards of one request. The stepper sends smaller chunks; the limit bounds a single call.
	 */
	public const SELECTION_LIMIT = 50;

	public const ERROR_NOT_ON_BOARD = 'TASKS_GROUP_ACTION_SET_STAGE_NOT_ON_BOARD';

	public function __construct(
		private readonly TaskControlFactory $taskControlFactory = new TaskControlFactory(),
	)
	{
	}

	/**
	 * @return array<int, array{0: Result, taskId: int}> one entry per requested task
	 */
	public function runBatch(
		int $userId,
		array $taskIds,
		int $stageId,
		StageBoardContext $context,
		bool $completeWithChecklist = false,
	): array
	{
		$taskIds = array_values(array_filter(array_unique(array_map('intval', $taskIds))));
		if (empty($taskIds))
		{
			return [];
		}

		$snapshot = (new BoardTaskResolver($userId, $context))->resolve($taskIds);
		$results = (new StageMover(
			$userId,
			$context,
			new TaskStatusService(),
			$this->taskControlFactory->getEventGuid(),
		))
			->moveBatch($snapshot, $stageId, $completeWithChecklist)
		;

		$batch = [];
		foreach ($taskIds as $taskId)
		{
			$batch[] = [
				$results[$taskId] ?? $this->getNotOnBoardResult(),
				'taskId' => $taskId,
			];
		}

		return $batch;
	}

	private function getNotOnBoardResult(): Result
	{
		return (new Result())->addError(
			new Error(
				(string)Loc::getMessage(self::ERROR_NOT_ON_BOARD),
				self::ERROR_NOT_ON_BOARD,
			),
		);
	}
}
