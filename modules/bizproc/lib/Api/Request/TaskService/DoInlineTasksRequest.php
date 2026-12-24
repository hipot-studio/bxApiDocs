<?php

namespace Bitrix\Bizproc\Api\Request\TaskService;

final class DoInlineTasksRequest
{
	public function __construct(
		public /* readonly */ array $taskIds,
		public /* readonly */ int $userId,
		public /* readonly */ int $newTaskStatusId,
		// the button of the task node the tasks are answered with; other activities answer by the status
		public /* readonly */ ?string $buttonId = null,
	)
	{
	}
}