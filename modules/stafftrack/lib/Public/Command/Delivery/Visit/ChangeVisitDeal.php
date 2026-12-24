<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery\Visit;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\StaffTrack\Internal\Integration\Crm\DealReader;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Internal\Service\Delivery\Visit\VisitJournal;
use Bitrix\StaffTrack\Public\Command\Delivery\SyncActivity;

/**
 * Moves a visit to another deal after its activity was bound to that deal or the deals were merged in CRM (Р36).
 * A visit not issued takes the client of the new deal as its snapshot, refreshes its stop and its copy. An issued
 * visit changes only its deal: its driver has the sheet with the client already.
 *
 * Called by the hooks of the activity in CRM, which decided on the rights; the author is the user of CRM.
 */
class ChangeVisitDeal
{
	private readonly VisitRepository $visits;
	private readonly StopRepository $stops;

	public function __construct(protected readonly int $authorId)
	{
		$this->visits = new VisitRepository();
		$this->stops = new StopRepository();
	}

	/**
	 * @return Result data `visitId`; errors {@see DeliveryErrorCode::VISIT_NOT_FOUND}
	 */
	public function execute(int $visitId, int $dealId): Result
	{
		$result = new Result();

		$visit = $this->visits->get($visitId);
		if ($visit === null)
		{
			return $result->addError(new Error('The visit is not found', DeliveryErrorCode::VISIT_NOT_FOUND));
		}

		if ($dealId <= 0 || $dealId === $visit['dealId'])
		{
			return $result->setData(['visitId' => $visitId]);
		}

		if ($this->isIssued($visitId))
		{
			$this->visits->updateFields($visitId, ['dealId' => $dealId], $this->authorId);

			return $result->setData(['visitId' => $visitId]);
		}

		$client = $this->dealReader()->clientOf($dealId) ?? ['clientType' => '', 'clientId' => 0];

		/** @var Connection $connection */
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			$this->visits->updateFields(
				$visitId,
				['dealId' => $dealId, 'clientType' => $client['clientType'], 'clientId' => $client['clientId']],
				$this->authorId,
			);
			(new VisitJournal(visits: $this->visits))->record($visitId, VisitJournal::TYPE_COPY, [], $this->authorId);
			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}

		if ($visit['state'] === VisitRepository::STATE_ACTIVE)
		{
			// The stop keeps the deal and the client of the visit; busy runs refresh it on their next sync.
			$this->syncActivity()->execute($visitId);
		}

		return $result->setData(['visitId' => $visitId]);
	}

	protected function dealReader(): DealReader
	{
		return new DealReader();
	}

	protected function syncActivity(): SyncActivity
	{
		return new SyncActivity($this->authorId);
	}

	private function isIssued(int $visitId): bool
	{
		$stop = $this->stops->listByActivityIds([$visitId])[$visitId] ?? null;

		return $stop !== null && $stop['issueId'] !== null;
	}
}
