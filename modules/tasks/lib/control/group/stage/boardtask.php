<?php

declare(strict_types=1);

namespace Bitrix\Tasks\Control\Group\Stage;

/**
 * Position of a single readable task on the board: the column it is shown in plus the members
 * needed to address the realtime update.
 */
final class BoardTask
{
	public function __construct(
		public readonly int $taskId,
		public readonly int $columnId,
		public readonly int $authorId,
		public readonly int $responsibleId,
		public readonly int $status = 0,
	)
	{
	}
}
