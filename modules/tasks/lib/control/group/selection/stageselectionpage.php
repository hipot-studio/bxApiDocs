<?php

declare(strict_types=1);

namespace Bitrix\Tasks\Control\Group\Selection;

final class StageSelectionPage
{
	/**
	 * Describes one stable page of task identifiers selected from a stage.
	 *
	 * @param array<int, int> $taskIds
	 * @param int|null $nextTaskId
	 * @param int $hiddenTaskCount
	 */
	public function __construct(
		public readonly array $taskIds,
		public readonly ?int $nextTaskId = null,
		public readonly int $hiddenTaskCount = 0,
	)
	{
	}
}
