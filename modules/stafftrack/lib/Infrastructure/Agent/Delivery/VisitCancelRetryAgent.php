<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Agent\Delivery;

use Bitrix\StaffTrack\Internal\Service\Delivery\Visit\VisitCancelRetry;
use Bitrix\StaffTrack\Public\Command\Delivery\Visit\CancelVisit;

/**
 * The retry of the cancel of a visit whose runs were held, see {@see VisitCancelRetry}. The work and the name to run
 * again under belong to {@see CancelVisit::retry()}, and an empty one ends the agent.
 *
 * The names are held in b_agent of the portals with a retry pending, so neither the class nor the method may be
 * renamed without a migration of the rows, and a new argument comes last with a default for the names written before.
 */
class VisitCancelRetryAgent
{
	private const MODULE_ID = 'stafftrack';

	/**
	 * @param int $activityId the activity the cancel was made for; 0 in the names written before it was there
	 */
	public static function retry(int $visitId, int $authorId, int $activityId = 0): string
	{
		try
		{
			return static::command($authorId)->retry($visitId, $activityId)->getData()['nextAgentName'];
		}
		catch (\Throwable $exception)
		{
			AddMessage2Log(
				'VisitCancelRetryAgent: ' . $exception::class . ' at ' . $exception->getFile()
				. ':' . $exception->getLine(),
				self::MODULE_ID,
			);
		}

		return (new VisitCancelRetry())->getAgentName($visitId, $authorId, $activityId);
	}

	protected static function command(int $authorId): CancelVisit
	{
		return new CancelVisit($authorId);
	}
}
