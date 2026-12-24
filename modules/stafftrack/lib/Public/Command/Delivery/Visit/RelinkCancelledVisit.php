<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery\Visit;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;

/**
 * Ties a cancelled visit to its closed activity that came back from the recycle bin of CRM under a new identifier
 * (Р54, Р35): the visit stays cancelled and off the dates, its journal and the runs are not touched. Only the visit
 * tied to the old activity moves, so an activity can not take the visit of another one.
 *
 * Called by the hooks of the activity in CRM, which decided on the rights; the author is the user of CRM.
 */
class RelinkCancelledVisit
{
	private readonly VisitRepository $visits;

	public function __construct(protected readonly int $authorId)
	{
		$this->visits = new VisitRepository();
	}

	/**
	 * @return Result data `visitId`; errors {@see DeliveryErrorCode::VISIT_NOT_FOUND},
	 *     {@see DeliveryErrorCode::VISIT_NOT_AWAITING_ACTIVITY} when the visit is not cancelled, is tied to another
	 *     activity or the new activity belongs to another visit
	 */
	public function execute(int $visitId, int $oldActivityId, int $newActivityId): Result
	{
		$result = new Result();

		$visit = $this->visits->get($visitId);
		if ($visit === null)
		{
			return $result->addError(new Error('The visit is not found', DeliveryErrorCode::VISIT_NOT_FOUND));
		}

		$isAwaiting = $visit['state'] === VisitRepository::STATE_CANCELLED
			&& $oldActivityId > 0
			&& $newActivityId > 0
			&& $visit['activityId'] === $oldActivityId
		;
		if ($isAwaiting && $oldActivityId === $newActivityId)
		{
			return $result->setData(['visitId' => $visitId]);
		}

		if (!$isAwaiting || !$this->visits->relinkActivity($visitId, $oldActivityId, $newActivityId))
		{
			return $result->addError(new Error(
				'The visit is not awaiting an activity',
				DeliveryErrorCode::VISIT_NOT_AWAITING_ACTIVITY,
			));
		}

		return $result->setData(['visitId' => $visitId]);
	}
}
