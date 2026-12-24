<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Visit;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\StaffTrack\Internal\Integration\Crm\VisitActivityGateway;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitProductRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitRepository;

/**
 * Removes the draft of a visit that is not created together with the activity CRM created for it (ERR-012).
 *
 * The draft is the record of what is left to undo: it goes only after its activity is known to be gone — CRM
 * confirmed the deletion, or the lookup confirmed there is none. When CRM cannot be asked or refuses to delete, the
 * draft stays and {@see \Bitrix\StaffTrack\Infrastructure\Agent\Delivery\VisitDraftCleanupAgent} tries again.
 * CRM is asked with the permissions of the author of the visit, the responsible of the activity (Q6).
 */
class VisitDraftRemoval
{
	private const MODULE_ID = 'stafftrack';

	private readonly VisitRepository $visits;
	private readonly VisitProductRepository $products;

	public function __construct(
		private readonly VisitActivityGateway $gateway,
		?VisitRepository $visits = null,
		?VisitProductRepository $products = null,
	)
	{
		$this->visits = $visits ?? new VisitRepository();
		$this->products = $products ?? new VisitProductRepository();
	}

	/**
	 * @param int|null $activityId the activity CRM answered for the draft; null when it is not known and is looked up
	 * @return bool whether the draft is removed; false when it stays for the next attempt
	 */
	public function remove(int $visitId, int $authorId, int $dealId, ?int $activityId = null): bool
	{
		if ($activityId === null)
		{
			$found = $this->gateway->findActivityOfVisit($authorId, $dealId, $visitId);
			if (!$found->isSuccess())
			{
				$this->log('VisitDraftRemoval: the activity of draft ' . $visitId . ' is not known, the draft stays');

				return false;
			}

			$activityId = $found->getData()[VisitActivityGateway::DATA_ACTIVITY_ID] ?? null;
		}

		if ($activityId !== null && !$this->gateway->deleteActivity($authorId, $activityId))
		{
			$this->log(
				'VisitDraftRemoval: activity ' . $activityId . ' of draft ' . $visitId
				. ' is not deleted, the draft stays',
			);

			return false;
		}

		$this->deleteDraft($visitId);

		return true;
	}

	private function deleteDraft(int $visitId): void
	{
		/** @var Connection $connection */
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			$this->products->replace($visitId, []);
			$this->visits->delete($visitId);
			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}
	}

	private function log(string $message): void
	{
		AddMessage2Log($message, self::MODULE_ID);
	}
}
