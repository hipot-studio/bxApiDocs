<?php

namespace Bitrix\Bizproc\Api\Request\TaskService;

final class GetTaskCollectionStateRequest
{
	/**
	 * Task ids of the request, in the order they came, without repetitions.
	 *
	 * @var int[]
	 */
	public /*readonly*/ array $taskIds;

	/**
	 * @param mixed[] $taskIds ids of any origin; non-numeric and non-positive ones are discarded
	 */
	public function __construct(
		array $taskIds,
		public /*readonly*/ int $userId,
	)
	{
		$this->taskIds = TaskIdsNormalizer::normalize($taskIds);
	}
}
