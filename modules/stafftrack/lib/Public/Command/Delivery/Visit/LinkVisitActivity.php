<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery\Visit;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Internal\Service\Delivery\Visit\VisitJournal;

/**
 * Ties a visit to its activity in CRM once: a visit already tied to this activity is left as it is. The copy of the
 * newly tied activity is refreshed: the events of the visit sent while it had no activity did not reach CRM (an issued
 * visit marked while its activity was in the recycle bin).
 *
 * Called by CRM, which decided on the rights; the author is the user of CRM.
 */
class LinkVisitActivity
{
	private readonly VisitRepository $visits;

	public function __construct(protected readonly int $authorId)
	{
		$this->visits = new VisitRepository();
	}

	/**
	 * @return Result data `visitId`; errors {@see DeliveryErrorCode::VISIT_NOT_FOUND},
	 *     {@see DeliveryErrorCode::VISIT_NOT_AWAITING_ACTIVITY} when the visit has another activity or the activity
	 *     belongs to another visit
	 */
	public function execute(int $visitId, int $activityId): Result
	{
		$result = new Result();

		$visit = $this->visits->get($visitId);
		if ($visit === null)
		{
			return $result->addError(new Error('The visit is not found', DeliveryErrorCode::VISIT_NOT_FOUND));
		}

		if ($activityId > 0 && $visit['activityId'] === $activityId)
		{
			return $result->setData(['visitId' => $visitId]);
		}

		if ($activityId <= 0 || !$this->visits->linkActivity($visitId, $activityId))
		{
			return $result->addError(new Error(
				'The visit is not awaiting an activity',
				DeliveryErrorCode::VISIT_NOT_AWAITING_ACTIVITY,
			));
		}

		(new VisitJournal(visits: $this->visits))->record($visitId, VisitJournal::TYPE_COPY, [], $this->authorId);

		return $result->setData(['visitId' => $visitId]);
	}
}
