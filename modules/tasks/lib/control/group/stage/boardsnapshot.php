<?php

declare(strict_types=1);

namespace Bitrix\Tasks\Control\Group\Stage;

/**
 * Everything a batch stage move needs about the board, read once for the whole batch.
 */
final class BoardSnapshot
{
	/**
	 * @param array<int, array> $stages stage id => stage row
	 * @param array<int, BoardTask> $tasks task id => board position of a task shown on the board
	 * @param array<int, array> $relations task id => stage relation rows of this board
	 * @param array<int, array> $members task id => realtime update recipients
	 */
	public function __construct(
		public readonly array $stages,
		public readonly array $tasks,
		public readonly array $relations,
		public readonly array $members,
	)
	{
	}

	public function hasTask(int $taskId): bool
	{
		return isset($this->tasks[$taskId]);
	}
}
