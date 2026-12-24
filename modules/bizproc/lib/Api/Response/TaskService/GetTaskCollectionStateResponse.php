<?php

namespace Bitrix\Bizproc\Api\Response\TaskService;

use Bitrix\Bizproc\Result;

final class GetTaskCollectionStateResponse extends Result
{
	public const STATE_DONE = 'done';
	public const STATE_WAITING = 'waiting';
	public const STATE_NOT_FOUND = 'not_found';

	public function __construct()
	{
		parent::__construct();

		$this->data = [
			'states' => [],
		];
	}

	public function addTaskState(int $taskId, string $state): self
	{
		$this->data['states'][] = [
			'taskId' => $taskId,
			'state' => $state,
		];

		return $this;
	}
}
