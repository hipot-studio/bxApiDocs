<?php

namespace Bitrix\Bizproc\Api\Request\TaskService;

final class DoTaskCollectionRequest
{
	/**
	 * Task ids of the request, in the order they came, without repetitions: an id asked for twice is
	 * performed once and answered by a single outcome record of that id.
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
		public /*readonly*/ array $taskRequest = [],
	)
	{
		$this->taskIds = TaskIdsNormalizer::normalize($taskIds);
	}
}
