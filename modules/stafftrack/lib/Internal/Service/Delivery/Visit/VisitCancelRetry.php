<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Visit;

/**
 * The agent retrying the cancel of a visit whose runs were held when the manager cancelled its activity («Cancel»)
 * or CRM moved the activity to the recycle bin, see {@see VisitHookRetry}. A close of the activity cancels no visit.
 * The retry belongs to the activity the cancel was made for, so there is one per visit, author and activity: a visit
 * tied to another activity since, restored from the recycle bin, is not cancelled for the one that left.
 */
class VisitCancelRetry extends VisitHookRetry
{
	public const AGENT_NAME =
		'Bitrix\\StaffTrack\\Infrastructure\\Agent\\Delivery\\VisitCancelRetryAgent::retry(%d, %d, %d);'
	;

	/**
	 * @param int $activityId the activity of the visit the cancel is made for; 0 for none, as in the names written
	 *     before the retry was tied to the activity
	 */
	public function getAgentName(int $visitId, int $authorId, int $activityId = 0): string
	{
		return sprintf($this->getAgentNameFormat(), $visitId, $authorId, $activityId);
	}

	/**
	 * @param int $activityId as in {@see self::getAgentName()}
	 */
	public function schedule(int $visitId, int $authorId, int $activityId = 0): bool
	{
		return $this->addAgent($this->getAgentName($visitId, $authorId, $activityId)) > 0;
	}

	protected function getAgentNameFormat(): string
	{
		return self::AGENT_NAME;
	}
}
