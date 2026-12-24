<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Source;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitProductRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Internal\Service\Delivery\ExecutorMarkWriter;
use Bitrix\StaffTrack\Internal\Service\Delivery\Visit\VisitJournal;

/**
 * The visits of the deliveries section as the source of the stops. Gives the active visits: those tied to their
 * activity and those whose activity is deleted in CRM, the ones the manager cancelled in their run included; drafts
 * and the visits in the state "cancelled", which left the section, are not given.
 *
 * A write changes the visit and records its events in the journal; CRM is not called; the copy there is refreshed
 * from the journal later.
 *
 * @phpstan-import-type DeliveryActivity from DeliveryActivitySource
 * @phpstan-import-type DeliveryActivityProduct from DeliveryActivitySource
 * @phpstan-import-type StopChanges from DeliveryActivitySource
 * @phpstan-import-type StoredVisit from VisitRepository
 */
class VisitActivitySource implements DeliveryActivitySource
{
	private const MODULE_ID = 'stafftrack';
	private const DATE_FORMAT = 'Y-m-d';
	private const CLIENT_TYPES = ['company', 'contact'];

	private readonly VisitRepository $visits;
	private readonly VisitProductRepository $products;
	private readonly VisitJournal $journal;

	public function __construct(
		?VisitRepository $visits = null,
		?VisitProductRepository $products = null,
		?VisitJournal $journal = null,
	)
	{
		$this->visits = $visits ?? new VisitRepository();
		$this->products = $products ?? new VisitProductRepository();
		$this->journal = $journal ?? new VisitJournal(visits: $this->visits);
	}

	public function listOnDate(Date $date): array
	{
		return array_values($this->present($this->visits->listActiveOnDate($date)));
	}

	public function activityCountsByDates(Date $from, ?Date $to, int $limit): array
	{
		return $this->visits->countActiveByDates($from, $to, $limit);
	}

	public function activityDatesByIds(array $activityIds): array
	{
		return $this->visits->listActiveDatesByIds($activityIds);
	}

	public function activityStatesByIds(array $activityIds): array
	{
		return array_map(
			static fn (array $state): array => [
				'date' => $state['date'],
				'isActivityDeleted' => $state['isActivityDeleted'] || $state['activityId'] === null,
				'isCancelled' => $state['isCancelled'],
			],
			$this->visits->listActiveStatesByIds($activityIds),
		);
	}

	public function getByIds(array $activityIds): array
	{
		$visits = array_filter(
			$this->visits->getByIds($activityIds),
			static fn (array $visit): bool => $visit['state'] === VisitRepository::STATE_ACTIVE,
		);

		return $this->present(array_values($visits));
	}

	public function update(int $activityId, array $changes, int $userId): Result
	{
		$result = new Result();

		$visit = $this->visits->get($activityId);
		if ($visit === null || $visit['state'] !== VisitRepository::STATE_ACTIVE)
		{
			return $result->addError(
				new Error('The visit of the delivery is deleted', DeliveryErrorCode::ACTIVITY_DELETED),
			);
		}

		$products = $this->products->listByVisits([$activityId])[$activityId] ?? [];
		$newProducts = isset($changes['products']) ? $this->changedProducts($products, $changes['products']) : null;
		if ($newProducts === false)
		{
			return $result->addError(
				new Error('The product row is not in the visit', DeliveryErrorCode::FIELD_INVALID),
			);
		}

		try
		{
			$this->write($visit, $changes, $newProducts, $userId);
		}
		catch (\Throwable $exception)
		{
			AddMessage2Log(
				'VisitActivitySource: write failed on visit ' . $activityId . ': ' . $exception->getMessage(),
				self::MODULE_ID,
			);

			return $result->addError(
				new Error('The visit of the delivery is not written', DeliveryErrorCode::ACTIVITY_WRITE_FAILED),
			);
		}

		$activity = $this->getByIds([$activityId])[$activityId] ?? null;
		if ($activity === null)
		{
			return $result->addError(
				new Error('The visit of the delivery is deleted', DeliveryErrorCode::ACTIVITY_DELETED),
			);
		}

		return $result->setData(['activity' => $activity]);
	}

	/**
	 * Reads the visits once for the whole set; the products are neither read nor written.
	 */
	public function mark(array $marks, int $userId): array
	{
		$changes = array_map(
			static fn (array $mark): array => ['status' => $mark['status'], 'reason' => $mark['reason']],
			$marks,
		);

		$visits = $this->visits->getByIds(array_keys($marks));

		return $this->writeEach($visits, $changes, 'mark', $userId);
	}

	/**
	 * @param array<int, array{status: string, reason: ?string, expectedIssueId?: ?int}> $marks
	 */
	public function markAssignedStops(int $runId, array $marks, int $userId): Result
	{
		return (new ExecutorMarkWriter(visits: $this->visits, journal: $this->journal))
			->writeManualBatch($runId, $marks, $userId)
		;
	}

	/**
	 * Reads the visits once for the whole set; the products are neither read nor written.
	 */
	public function issue(array $driverIds, int $userId): array
	{
		$changes = array_map(static fn (int $driverId): array => ['issue' => ['driverId' => $driverId]], $driverIds);

		$visits = $this->visits->getByIdsForUpdate(array_keys($driverIds));

		return $this->writeEach($visits, $changes, 'issue', $userId);
	}

	/**
	 * Writes the changes without products to each active visit of the set.
	 *
	 * @param array<int, StoredVisit> $visits
	 * @param array<int, StopChanges> $changesById identifier => changes
	 * @return list<int> the identifiers whose changes are not written: the visit is not active or the write failed
	 */
	private function writeEach(array $visits, array $changesById, string $operation, int $userId): array
	{
		$failedIds = [];
		foreach ($changesById as $activityId => $changes)
		{
			$visit = $visits[$activityId] ?? null;
			if ($visit === null || $visit['state'] !== VisitRepository::STATE_ACTIVE)
			{
				$failedIds[] = $activityId;

				continue;
			}

			try
			{
				$this->write($visit, $changes, null, $userId);
			}
			catch (\Throwable $exception)
			{
				AddMessage2Log(
					'VisitActivitySource: ' . $operation . ' failed on visit ' . $activityId . ': '
						. $exception->getMessage(),
					self::MODULE_ID,
				);
				$failedIds[] = $activityId;
			}
		}

		return $failedIds;
	}

	/**
	 * Writes the passed groups that differ from the visit and an event for each kind of change, in one transaction.
	 *
	 * @param StoredVisit $visit
	 * @param StopChanges $changes
	 * @param list<DeliveryActivityProduct>|null $newProducts null when the products do not change
	 */
	private function write(array $visit, array $changes, ?array $newProducts, int $userId): void
	{
		$values = [];
		$events = [];
		$changed = [];

		if (isset($changes['date']))
		{
			$from = $visit['date']->format(self::DATE_FORMAT);
			$to = $changes['date']->format(self::DATE_FORMAT);
			if ($from !== $to)
			{
				$values['date'] = $changes['date'];
				$events[] = [VisitJournal::TYPE_DATE_CHANGED, ['from' => $from, 'to' => $to]];
			}
		}

		if (isset($changes['window']))
		{
			$window = ['from' => $changes['window']['from'], 'to' => $changes['window']['to']];
			$current = ['from' => $visit['windowFrom'], 'to' => $visit['windowTo']];
			if ($window !== $current)
			{
				$values['windowFrom'] = $window['from'];
				$values['windowTo'] = $window['to'];
				$events[] = [VisitJournal::TYPE_WINDOW_CHANGED, ['from' => $current, 'to' => $window]];
			}
		}

		if (isset($changes['address']))
		{
			$address = $changes['address'];
			if (
				$address['text'] !== $visit['address']
				|| $address['latitude'] !== $visit['latitude']
				|| $address['longitude'] !== $visit['longitude']
			)
			{
				$values['address'] = $address['text'];
				$values['latitude'] = $address['latitude'];
				$values['longitude'] = $address['longitude'];
				$changed['address'] = $address['text'];
			}
		}

		if (isset($changes['comment']) && $changes['comment'] !== $visit['comment'])
		{
			$values['comment'] = $changes['comment'];
			$changed['comment'] = true;
		}

		if ($newProducts !== null)
		{
			$changed['products'] = true;
		}

		if ($changed !== [])
		{
			$events[] = [VisitJournal::TYPE_CHANGED, $changed];
		}

		if (isset($changes['issue']))
		{
			if ($visit['deliveryStatus'] === null)
			{
				$values['deliveryStatus'] = self::STATUS_PLANNED;
				$values['deliveryReason'] = null;
			}
			$events[] = [VisitJournal::TYPE_ISSUED, ['driverId' => $changes['issue']['driverId']]];
		}
		elseif (isset($changes['status']))
		{
			$mark = ExecutorMarkWriter::markOf($visit, $changes['status'], $changes['reason'] ?? null);
			if ($mark !== null)
			{
				$values += $mark['values'];
				$events[] = [VisitJournal::TYPE_MARKED, $mark['data']];
			}
		}

		if ($events === [])
		{
			return;
		}

		$connection = $this->connection();
		$connection->startTransaction();
		try
		{
			$this->visits->updateFields($visit['id'], $values, $userId);
			if ($newProducts !== null)
			{
				$this->products->replace($visit['id'], $newProducts);
			}

			foreach ($events as [$type, $data])
			{
				$this->journal->record($visit['id'], $type, $data, $userId);
			}

			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			try
			{
				$connection->rollbackTransaction();
			}
			catch (\Throwable)
			{
				// A nested transaction is rolled back to its savepoint and reports it; the outer one decides.
			}

			throw $exception;
		}
	}

	/**
	 * The products of the visit with the given rows and quantities; the snapshot of a row of the visit is kept, a new
	 * row brings its own.
	 *
	 * @param list<DeliveryActivityProduct> $products
	 * @param list<array{productRowId: int, quantity: float, productId?: int, name?: string, measure?: ?string}> $rows
	 * @return list<DeliveryActivityProduct>|false|null false when a row is neither in the visit nor has a snapshot,
	 *     null when nothing changes
	 */
	private function changedProducts(array $products, array $rows): array|false|null
	{
		$byRows = array_column($products, null, 'productRowId');

		$newProducts = [];
		foreach ($rows as $row)
		{
			$product = $byRows[$row['productRowId']] ?? $this->snapshotOf($row);
			if ($product === null)
			{
				return false;
			}

			$newProducts[$row['productRowId']] = ['quantity' => (float)$row['quantity']] + $product;
		}

		$quantities = static fn (array $list): array => array_column($list, 'quantity', 'productRowId');
		$isSame = $quantities($newProducts) == $quantities($products) && count($newProducts) === count($products);

		return $isSame ? null : array_values($newProducts);
	}

	/**
	 * @param array{productRowId: int, quantity: float, productId?: int, name?: string, measure?: ?string} $row
	 * @return DeliveryActivityProduct|null null when the row brings no snapshot
	 */
	private function snapshotOf(array $row): ?array
	{
		if (!isset($row['productId'], $row['name']))
		{
			return null;
		}

		return [
			'productRowId' => $row['productRowId'],
			'productId' => $row['productId'],
			'name' => $row['name'],
			'measure' => $row['measure'] ?? null,
			'quantity' => $row['quantity'],
		];
	}

	/**
	 * @param list<StoredVisit> $visits
	 * @return array<int, DeliveryActivity> by identifier of the visit
	 */
	private function present(array $visits): array
	{
		$products = $this->products->listByVisits(array_column($visits, 'id'));

		$activities = [];
		foreach ($visits as $visit)
		{
			$hasClient = in_array($visit['clientType'], self::CLIENT_TYPES, true) && $visit['clientId'] > 0;

			$activities[$visit['id']] = [
				'activityId' => $visit['id'],
				'dealId' => $visit['dealId'],
				'date' => $visit['date'],
				'windowFrom' => $visit['windowFrom'],
				'windowTo' => $visit['windowTo'],
				'address' => $visit['address'],
				'latitude' => $visit['latitude'],
				'longitude' => $visit['longitude'],
				'clientType' => $hasClient ? $visit['clientType'] : '',
				'clientId' => $hasClient ? $visit['clientId'] : 0,
				'responsibleId' => $visit['createdBy'],
				'comment' => $visit['comment'],
				'status' => (string)$visit['deliveryStatus'],
				'deliveryReason' => $visit['deliveryReason'],
				'isActivityDeleted' => $visit['isActivityDeleted'] || $visit['activityId'] === null,
				'isCancelled' => $visit['cancelledBy'] !== null,
				'cancelledAt' => $visit['cancelledAt'],
				'products' => $products[$visit['id']] ?? [],
			];
		}

		return $activities;
	}

	private function connection(): Connection
	{
		/** @var Connection $connection */
		$connection = Application::getConnection();

		return $connection;
	}
}
