<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Provider\Approval;

use Bitrix\Bizproc\Internal\Repository\Approval\RunRepository;

/**
 * The state of the review of approval tasks by the automation, for the readers outside it. A task without a row
 * or with a code this version does not know is absent. Whether the automation decided by itself is not read
 * here: that is the mark of AutoDecisionProvider.
 */
class RunStatusProvider
{
	public function __construct(
		private readonly RunRepository $repository = new RunRepository(),
	)
	{
	}

	/**
	 * @param int[] $taskIds
	 * @return array<int, RunStatus> statuses by task
	 */
	public function getForUser(int $userId, array $taskIds): array
	{
		$statuses = [];
		foreach ($this->repository->getForUser($userId, $taskIds) as $taskId => $code)
		{
			$status = RunStatus::tryFrom($code);
			if ($status !== null)
			{
				$statuses[$taskId] = $status;
			}
		}

		return $statuses;
	}
}
