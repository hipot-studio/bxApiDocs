<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Agent\Delivery;

use Bitrix\Main\Type\DateTime;
use Bitrix\StaffTrack\Internal\Integration\Crm\VisitActivityGateway;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitProductRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\Visit\VisitDraftRemoval;

/**
 * Removes the drafts of the visits older than an hour together with their products: the activity of such a visit
 * was never created in CRM, or the request broke before the visit was tied to it. An activity CRM created for such a
 * draft is deleted first, so no visit that is not created stays in its deal (ERR-012); a draft whose activity CRM
 * cannot look up or delete stays until a later run, see {@see VisitDraftRemoval}. Runs every hour.
 */
class VisitDraftCleanupAgent
{
	public const INTERVAL = 3600;

	private const AGENT_NAME = 'Bitrix\\StaffTrack\\Infrastructure\\Agent\\Delivery\\VisitDraftCleanupAgent::run();';
	private const MODULE_ID = 'stafftrack';
	private const MAX_AGE_SECONDS = 3600;
	private const BATCH_SIZE = 500;

	public static function run(): string
	{
		try
		{
			self::removeStaleDrafts();
		}
		catch (\Throwable $exception)
		{
			AddMessage2Log(
				'VisitDraftCleanupAgent: ' . $exception::class . ' at ' . $exception->getFile()
				. ':' . $exception->getLine(),
				self::MODULE_ID,
			);
		}

		return self::AGENT_NAME;
	}

	protected static function gateway(): VisitActivityGateway
	{
		return new VisitActivityGateway();
	}

	private static function removeStaleDrafts(): void
	{
		$visits = new VisitRepository();
		$removal = new VisitDraftRemoval(static::gateway(), $visits, new VisitProductRepository());
		$before = (new DateTime())->add('-PT' . self::MAX_AGE_SECONDS . 'S');

		foreach ($visits->listStaleDrafts($before, self::BATCH_SIZE) as $visitId)
		{
			$visit = $visits->get($visitId);
			// The draft may have become a visit since it was listed.
			if ($visit === null || $visit['state'] !== VisitRepository::STATE_DRAFT)
			{
				continue;
			}

			// A draft whose activity is not known to be gone stays for the next run.
			$removal->remove($visitId, $visit['createdBy'], $visit['dealId']);
		}
	}
}
