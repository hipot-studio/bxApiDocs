<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Agent\Delivery;

use Bitrix\StaffTrack\Internal\Service\Delivery\Visit\VisitDeleteRetry;
use Bitrix\StaffTrack\Public\Command\Delivery\Visit\DeleteVisit;

/**
 * The retry of the delete of a visit whose runs were held, see {@see VisitDeleteRetry}. The work and the name to run
 * again under belong to {@see DeleteVisit::retry()}, and an empty one ends the agent.
 *
 * The names are held in b_agent of the portals with a retry pending, so neither the class nor the method may be
 * renamed without a migration of the rows.
 */
class VisitDeleteRetryAgent
{
	private const MODULE_ID = 'stafftrack';

	public static function retry(int $visitId, int $authorId): string
	{
		try
		{
			return static::command($authorId)->retry($visitId)->getData()['nextAgentName'];
		}
		catch (\Throwable $exception)
		{
			AddMessage2Log(
				'VisitDeleteRetryAgent: ' . $exception::class . ' at ' . $exception->getFile()
				. ':' . $exception->getLine(),
				self::MODULE_ID,
			);
		}

		return (new VisitDeleteRetry())->getAgentName($visitId, $authorId);
	}

	protected static function command(int $authorId): DeleteVisit
	{
		return new DeleteVisit($authorId);
	}
}
