<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Visit;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\StaffTrack\Internal\Integration\Crm\DealProductReader;
use Bitrix\StaffTrack\Internal\Integration\Crm\VisitActivityGateway;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitEventRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitProductRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitRepository;

/**
 * Sends the events of the journal of the visits to their activities in CRM, in the order they were written.
 *
 * It runs as a background job after the request, when the lock of the runs is released and the transaction of the
 * command is committed, and again from the retry agent; it opens no transaction, so a slow CRM holds no rows. A pass
 * is exclusive: CRM reads the last applied event of the activity outside its transaction, so two passes applying the
 * same events at once would write the history twice or roll the copy back. A pass that finds the named lock
 * {@see self::LOCK_NAME} taken leaves at once: the holder sends what it has listed, and the events written after its
 * listing are sent by the retry agent within a minute.
 *
 * The first event of a visit CRM did not apply holds the later events of that visit until the next pass, while the
 * other visits go on; after {@see self::MAX_ATTEMPTS} attempts the event is given up: it is marked sent and logged,
 * and the later events of the visit go on (they carry the full snapshot, so the copy is refreshed by them).
 * An event of a visit with no activity in CRM (a draft, an issued visit whose activity is deleted, a visit that is
 * gone) has nothing to be applied to and is marked sent without a call.
 *
 * @phpstan-import-type StoredVisit from VisitRepository
 * @phpstan-import-type StoredVisitEvent from VisitEventRepository
 */
class VisitEventSender
{
	public const DEFAULT_LIMIT = 100;
	/** The attempts to apply an event CRM keeps refusing before it is given up; the retry agent runs every minute. */
	public const MAX_ATTEMPTS = 10;
	/**
	 * The selects of a pass: a full batch the held visits took a part of is followed by a select of the events of the
	 * other visits, so a visit with many events CRM refuses does not stop the rest; the bound keeps a pass short.
	 */
	public const MAX_SELECTS = 5;

	/** The named lock of the database that makes a pass exclusive across the hits of the portal. */
	public const LOCK_NAME = 'stafftrack_visit_event_sender';

	private const MODULE_ID = 'stafftrack';

	private const APPLIED_STATES = [VisitRepository::STATE_ACTIVE, VisitRepository::STATE_CANCELLED];

	private readonly VisitEventRepository $events;
	private readonly VisitRepository $visits;
	private readonly VisitActivityGateway $gateway;
	private readonly StopRepository $stops;
	private readonly VisitProductRepository $products;
	private readonly DealProductReader $dealProducts;
	private readonly VisitSnapshot $snapshot;

	public function __construct(
		?VisitEventRepository $events = null,
		?VisitRepository $visits = null,
		?VisitActivityGateway $gateway = null,
		?StopRepository $stops = null,
		?VisitProductRepository $products = null,
		?DealProductReader $dealProducts = null,
		?VisitSnapshot $snapshot = null,
	)
	{
		$this->events = $events ?? new VisitEventRepository();
		$this->visits = $visits ?? new VisitRepository();
		$this->gateway = $gateway ?? new VisitActivityGateway();
		$this->stops = $stops ?? new StopRepository();
		$this->products = $products ?? new VisitProductRepository();
		$this->dealProducts = $dealProducts ?? new DealProductReader();
		$this->snapshot = $snapshot ?? new VisitSnapshot();
	}

	public function send(int $limit = self::DEFAULT_LIMIT): void
	{
		/** @var Connection $connection */
		$connection = Application::getConnection();
		if (!$connection->lock(self::LOCK_NAME, 0))
		{
			return;
		}

		try
		{
			$this->sendPending($limit);
		}
		finally
		{
			$connection->unlock(self::LOCK_NAME);
		}
	}

	private function sendPending(int $limit): void
	{
		/** @var array<int, true> $held visits whose earlier event CRM did not apply in this pass */
		$held = [];
		for ($select = 1; $select <= self::MAX_SELECTS; $select++)
		{
			$pending = $this->events->listPending($limit, array_keys($held));
			$skipped = $this->sendBatch($pending, $held);
			// Only a full batch the held visits took a part of leaves the events of other visits behind it.
			if (!$skipped || count($pending) < $limit)
			{
				return;
			}
		}
	}

	/**
	 * @param list<StoredVisitEvent> $pending
	 * @param array<int, true> $held visits whose earlier event CRM did not apply, added to by the batch
	 * @return bool whether events of the held visits were left in the batch
	 */
	private function sendBatch(array $pending, array &$held): bool
	{
		if ($pending === [])
		{
			return false;
		}

		$visits = $this->visits->getByIds(array_column($pending, 'visitId'));
		/** @var array<int, array> $snapshots visit identifier => snapshot, built once a batch */
		$snapshots = $this->snapshotsOf(array_filter(
			$visits,
			static fn (array $visit): bool => (int)($visit['activityId'] ?? 0) > 0
				&& in_array($visit['state'], self::APPLIED_STATES, true),
		));
		$skipped = false;

		foreach ($pending as $event)
		{
			$visitId = $event['visitId'];
			if (isset($held[$visitId]))
			{
				$skipped = true;

				continue;
			}

			$visit = $visits[$visitId] ?? null;
			$activityId = (int)($visit['activityId'] ?? 0);
			if ($visit === null || $activityId <= 0 || !in_array($visit['state'], self::APPLIED_STATES, true))
			{
				$this->events->markSent($event['id']);

				continue;
			}

			$applied = $this->gateway->applyEvent($activityId, [
				'id' => $event['id'],
				'type' => $event['type'],
				'authorId' => $event['authorId'],
				'data' => $event['data'],
				'snapshot' => $snapshots[$visitId],
			]);

			if ($applied)
			{
				$this->events->markSent($event['id']);

				continue;
			}

			$attempt = $event['attempts'] + 1;
			if ($attempt >= self::MAX_ATTEMPTS)
			{
				$this->events->markSent($event['id']);
				$this->log(sprintf(
					'VisitEventSender: event %d (%s) of visit %d is given up after %d attempts not applied in crm',
					$event['id'],
					$event['type'],
					$visitId,
					$attempt,
				));

				continue;
			}

			$this->events->incrementAttempts($event['id']);
			$held[$visitId] = true;
			$this->log(sprintf(
				'VisitEventSender: event %d (%s) of visit %d is not applied in crm, attempt %d',
				$event['id'],
				$event['type'],
				$visitId,
				$attempt,
			));
		}

		return $skipped;
	}

	protected function log(string $message): void
	{
		AddMessage2Log($message, self::MODULE_ID);
	}

	/**
	 * The snapshots of the visits the events are applied to, built with one read of each kind for the whole pass: the
	 * products and the stops of the visits, and the rows of the deals by the manager who created the visits.
	 *
	 * @param array<int, StoredVisit> $visits by identifier
	 * @return array<int, array> by visit identifier
	 */
	private function snapshotsOf(array $visits): array
	{
		if ($visits === [])
		{
			return [];
		}

		$visitIds = array_keys($visits);
		$productsByVisit = $this->products->listByVisits($visitIds);
		$stopsByVisit = $this->stops->listByActivityIds($visitIds);
		$dealRowIds = $this->dealRowIdsOf($visits, $productsByVisit);

		$snapshots = [];
		foreach ($visits as $visitId => $visit)
		{
			$snapshots[$visitId] = $this->snapshot->of(
				$visit,
				$stopsByVisit[$visitId] ?? null,
				$productsByVisit[$visitId] ?? [],
				$dealRowIds[$visit['createdBy']][$visit['dealId']] ?? null,
			);
		}

		return $snapshots;
	}

	/**
	 * The product rows the deals have now, read as the manager who created each visit: one read for the deals of
	 * each manager. A visit without products needs no rows.
	 *
	 * @param array<int, StoredVisit> $visits by identifier
	 * @param array<int, list<array{productRowId: int}>> $productsByVisit by visit identifier
	 * @return array<int, array<int, list<int>>> manager => deal => row identifiers, an empty list for a deal without
	 *     rows; a deal is absent when its rows cannot be told — the manager may no longer read it or it is gone —
	 *     and then a product must not be shown as deleted from the deal
	 */
	private function dealRowIdsOf(array $visits, array $productsByVisit): array
	{
		$dealIdsByManager = [];
		foreach ($visits as $visitId => $visit)
		{
			if (($productsByVisit[$visitId] ?? []) !== [])
			{
				$dealIdsByManager[$visit['createdBy']][$visit['dealId']] = $visit['dealId'];
			}
		}

		$rowIds = [];
		foreach ($dealIdsByManager as $managerId => $dealIds)
		{
			foreach ($this->dealProducts->rowsByDeals($managerId, array_values($dealIds)) as $dealId => $rows)
			{
				$rowIds[$managerId][$dealId] = array_column($rows, 'productRowId');
			}
		}

		return $rowIds;
	}
}
