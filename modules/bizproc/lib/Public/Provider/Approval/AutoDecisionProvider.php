<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Provider\Approval;

use Bitrix\Bizproc\Internal\Repository\Approval\AutoDecisionRepository;
use Bitrix\Bizproc\Internal\Service\Approval\AutoDecisionScope;

/**
 * The decisions taken by the approval automation, for the readers outside it: faces, the cards of a task and
 * the timeline of crm. A decision is 'yes' or 'no'; a performer who answered by themselves or still waits is
 * absent.
 *
 * The source is the mark of the automation, which outlives the archiving of the task, together with the
 * decision the area of the hit is taking right now: the readers called while the answer is being stored see it
 * before the mark is written. A mark of the same task and performer wins over the decision of the area.
 */
class AutoDecisionProvider
{
	public const YES = 'yes';
	public const NO = 'no';

	public function __construct(
		private readonly AutoDecisionRepository $repository = new AutoDecisionRepository(),
	)
	{
	}

	/**
	 * @param int[] $taskIds
	 * @return array<int, array<int, 'yes'|'no'>> decisions by task and performer
	 */
	public function getByTaskIds(array $taskIds): array
	{
		$taskIds = array_values(array_unique(array_filter(
			array_map('intval', $taskIds),
			static fn(int $taskId) => $taskId > 0,
		)));

		if (!$taskIds)
		{
			return [];
		}

		$decisions = [];
		foreach ($this->repository->getByTaskIds($taskIds) as $taskId => $statuses)
		{
			foreach ($statuses as $userId => $status)
			{
				$decision = self::toDecision($status);
				if ($decision !== null)
				{
					$decisions[$taskId][$userId] = $decision;
				}
			}
		}

		$pending = AutoDecisionScope::getPendingDecision();
		if (
			$pending !== null
			&& in_array($pending['taskId'], $taskIds, true)
			&& !isset($decisions[$pending['taskId']][$pending['userId']])
		)
		{
			$decision = self::toDecision($pending['status']);
			if ($decision !== null)
			{
				$decisions[$pending['taskId']][$pending['userId']] = $decision;
			}
		}

		return $decisions;
	}

	/**
	 * @return 'yes'|'no'|null
	 */
	public function getForUser(int $taskId, int $userId): ?string
	{
		if ($taskId <= 0 || $userId <= 0)
		{
			return null;
		}

		return $this->getByTaskIds([$taskId])[$taskId][$userId] ?? null;
	}

	/**
	 * @return 'yes'|'no'|null
	 */
	private static function toDecision(int $status): ?string
	{
		return match ($status)
		{
			\CBPTaskUserStatus::Yes => self::YES,
			\CBPTaskUserStatus::No => self::NO,
			default => null,
		};
	}
}
