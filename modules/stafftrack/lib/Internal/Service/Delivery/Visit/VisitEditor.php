<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Visit;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Integration\Crm\DealProductReader;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RunRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopExclusionRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitProductRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\ActivitySync;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Internal\Service\Delivery\RunChangeNotifier;
use Bitrix\StaffTrack\Internal\Service\Delivery\Source\DeliveryActivitySource;
use Bitrix\StaffTrack\Internal\Service\Delivery\Source\DeliveryActivitySourceFactory;
use Bitrix\StaffTrack\Internal\Service\Delivery\StopFieldsRule;

/**
 * The one way a visit is edited, by the logist from its stop and by the manager from its activity (Р45, Р49, Р62):
 * the date, the window, the address, the comment and the products. Each changed group comes with the value the author
 * saw; a visit that differs from it is not written and refused with {@see DeliveryErrorCode::STOP_CHANGED}, its stop
 * gets the current data of the visit. The command adds the current visit to the refusal.
 *
 * A visit with a stop is written under the lock of the runs of its stop, a visit without one under the lock of the
 * shared runs of its date: a sync puts its stop there and an issue fixes the stop under that lock. Under the lock the
 * stop is read again, and a stop that appeared meanwhile is checked as the one the edit came with: an issued one is
 * refused, one in other runs is changed by another operation.
 *
 * The held runs keep the stop only while the visit stays on their date. A sync takes the stop of a visit on another
 * date under the lock of the runs of that date alone, and the date of a visit changes only here, under the lock of the
 * runs of its stop. So a visit on the date of the held runs keeps its stop in them until the write is over, and a
 * visit on another date — its new date written, its stop not taken there yet — is changed by another operation and
 * is not written: an edit and an issue of the new date may hold it already. A new date moves the stop after the lock
 * is released, by the sync of the visit, as a visit that is on no date gets its stop; busy runs of the new date leave
 * it to the next sync of either date. The rights to the deal are not checked: the logist edits the data of the visit
 * without them (Р49, Р58).
 *
 * The date of a visit the manager cancelled while it stays in its run is not moved: the edit with the date is refused
 * with {@see DeliveryErrorCode::VISIT_CANCELLED}, the other groups are edited as usual.
 *
 * The logist may set the time at the stop with the groups (PRD Д-1): a field of the stop, not of the visit, it is
 * checked with them under the same lock and written after the visit, so the edit is written whole or not at all.
 *
 * @phpstan-import-type StopChanges from DeliveryActivitySource
 * @phpstan-import-type StopFieldsExpected from StopFieldsRule
 * @phpstan-import-type StoredStop from StopRepository
 * @phpstan-import-type StoredVisit from VisitRepository
 * @phpstan-import-type VisitProduct from VisitProductRepository
 * @phpstan-import-type DealProductRow from DealProductReader
 * @phpstan-type ServiceChange array{minutes: ?int, seen: ?int}
 */
class VisitEditor
{
	private const DATE_FORMAT = 'Y-m-d';
	/** Quantities are compared up to this difference. */
	private const QUANTITY_EPSILON = 0.000001;

	private readonly DeliveryActivitySource $source;
	private readonly StopRepository $stops;
	private readonly RunRepository $runs;
	private readonly VisitRepository $visits;
	private readonly VisitProductRepository $products;

	public function __construct(
		protected readonly int $userId,
		?DeliveryActivitySource $source = null,
	)
	{
		$this->source = $source ?? DeliveryActivitySourceFactory::create();
		$this->stops = new StopRepository();
		$this->runs = new RunRepository();
		$this->visits = new VisitRepository();
		$this->products = new VisitProductRepository();
	}

	/**
	 * Edits the visit of the stop of the logist.
	 *
	 * @param ServiceChange|null $service the time at the stop in minutes and the one the logist saw, null — the time
	 *     of the portal; null when it is not changed
	 * @return Result data `runId` — the runs of the stop before the edit, `visitId`; the refusal
	 *     {@see DeliveryErrorCode::STOP_CHANGED} carries `visitId` in `customData`
	 */
	public function editStop(int $stopId, array $changes, array $expected, ?array $service = null): Result
	{
		$result = new Result();

		$fields = $this->readFields($changes, $expected);
		if (!$fields->isSuccess())
		{
			return $result->addErrors($fields->getErrors());
		}

		$stop = $this->stops->get($stopId);
		if ($stop === null)
		{
			return $result->addError(new Error('The stop is not found', DeliveryErrorCode::RUN_NOT_FOUND));
		}

		if ($stop['visitId'] === null)
		{
			return $result->addError($this->deleted());
		}

		return $this->edit(
			$stop['visitId'],
			$stop,
			$stop['deliveryDate'],
			$fields->getData()['changes'],
			$fields->getData()['expected'],
			$service,
		);
	}

	/**
	 * Edits the visit from its activity.
	 *
	 * @return Result data `runId` — the runs of its stop before the edit or null when it is on no date, `visitId`
	 */
	public function editVisit(
		int $visitId,
		array $changes,
		array $expected,
		bool $onlyUnassigned = false,
		bool $returnIssued = false,
	): Result
	{
		$result = new Result();

		$fields = $this->readFields($changes, $expected);
		if (!$fields->isSuccess())
		{
			return $result->addErrors($fields->getErrors());
		}

		$visit = $this->visits->get($visitId);
		if ($visit === null || $visit['state'] !== VisitRepository::STATE_ACTIVE)
		{
			return $result->addError(new Error('The visit is not found', DeliveryErrorCode::VISIT_NOT_FOUND));
		}

		$stop = $this->stops->listByActivityIds([$visitId])[$visitId] ?? null;

		return $this->edit(
			$visitId,
			$stop,
			$visit['date'],
			$fields->getData()['changes'],
			$fields->getData()['expected'],
			onlyUnassigned: $onlyUnassigned,
			returnIssued: $returnIssued,
		);
	}

	protected function today(): Date
	{
		return Date::createFromTimestamp(time() + \CTimeZone::GetOffset($this->userId));
	}

	protected function lockRuns(int $runId): bool
	{
		return $this->runs->lock($runId);
	}

	protected function dealProductReader(): DealProductReader
	{
		return new DealProductReader();
	}

	protected function issuedStopReturn(): IssuedStopReturn
	{
		return new IssuedStopReturn(stops: $this->stops);
	}

	protected function activitySync(): ActivitySync
	{
		return new ActivitySync($this->source, $this->runs, $this->stops, new StopExclusionRepository());
	}

	protected function runChangeNotifier(): RunChangeNotifier
	{
		return RunChangeNotifier::getInstance();
	}

	private function readFields(array $changes, array $expected): Result
	{
		return (new StopFieldsRule())->read($changes, $expected, $this->today());
	}

	/**
	 * @param StoredStop|null $stop the stop of the visit, null when the visit has none
	 * @param Date $date the date of the visit without a stop, whose shared runs are held; the runs of a stop give
	 *     their date by the stop
	 * @param StopChanges $changes
	 * @param StopFieldsExpected $expected
	 * @param ServiceChange|null $service
	 */
	private function edit(
		int $visitId,
		?array $stop,
		Date $date,
		array $changes,
		array $expected,
		?array $service = null,
		bool $onlyUnassigned = false,
		bool $returnIssued = false,
	): Result
	{
		$result = new Result();

		// CRM is read before the lock of the runs: the rows of the deal give the snapshot of a new product.
		$dealRows = isset($changes['products']) ? $this->dealRowsOf($visitId) : [];

		// A visit without a stop is held by the shared runs of its date, where a sync puts its stop. Only one lock is
		// taken, as MySQL 5.6 keeps one named lock per session.
		$runId = $stop === null ? $this->runs->findOrCreateShared($date) : $stop['runId'];
		if ($runId === null || !$this->lockRuns($runId))
		{
			return $result->addError(new Error('The runs are held by another operation', DeliveryErrorCode::BUSY));
		}

		$changedIssuedStop = null;
		$this->useMasterOnly(true);
		try
		{
			$error = $this->editHeld(
				$visitId,
				$runId,
				$date,
				$stop,
				$changes,
				$expected,
				$dealRows,
				$service,
				$onlyUnassigned,
				$returnIssued,
				$changedIssuedStop,
			);
		}
		finally
		{
			$this->useMasterOnly(false);
			$this->runs->unlock($runId);
		}

		if ($changedIssuedStop !== null)
		{
			$this->runChangeNotifier()->addStopChange($changedIssuedStop);
		}

		if ($error !== null)
		{
			return $result->addError($error);
		}

		if ($stop === null || isset($changes['date']))
		{
			$this->putOnDate($visitId);
		}

		return $result->setData(['runId' => $stop['runId'] ?? null, 'visitId' => $visitId]);
	}

	/**
	 * The stop goes to the new date, a visit on no date gets its stop. Busy runs take it on their next sync; a past
	 * date keeps the visit off the dates.
	 */
	private function putOnDate(int $visitId): void
	{
		$activity = $this->source->getByIds([$visitId])[$visitId] ?? null;
		$today = $this->today()->format(self::DATE_FORMAT);
		if ($activity === null || $activity['date']->format(self::DATE_FORMAT) < $today)
		{
			return;
		}

		$this->activitySync()->syncActivity($activity);
	}

	/**
	 * The stop is read again under the lock of the runs: an operation that held them may have moved, issued or, for
	 * a visit without a stop, put the stop there before the lock was taken. The visit is written only while it is on
	 * the date of the held runs.
	 *
	 * @param int $runId the held runs
	 * @param Date $date the date of the held runs of a visit without a stop
	 * @param StoredStop|null $stop
	 * @param StopChanges $changes
	 * @param StopFieldsExpected $expected
	 * @param list<DealProductRow> $dealRows
	 * @param ServiceChange|null $service
	 * @param StoredStop|null $changedIssuedStop
	 * @param-out StoredStop|null $changedIssuedStop
	 */
	private function editHeld(
		int $visitId,
		int $runId,
		Date $date,
		?array $stop,
		array $changes,
		array $expected,
		array $dealRows,
		?array $service,
		bool $onlyUnassigned,
		bool $returnIssued,
		?array &$changedIssuedStop,
	): ?Error
	{
		$heldStop = $stop === null
			? $this->stops->listByActivityIds([$visitId])[$visitId] ?? null
			: $this->stops->get($stop['id']);
		if ($stop !== null && $heldStop === null)
		{
			return $this->changed($visitId);
		}

		if ($heldStop !== null && ($heldStop['runId'] !== $runId || $heldStop['visitId'] !== $visitId))
		{
			return $this->changed($visitId);
		}

		$isReturned = false;
		if ($heldStop !== null && $heldStop['issueId'] !== null)
		{
			if (!$returnIssued)
			{
				return new Error('The stop is issued', DeliveryErrorCode::STOP_ISSUED);
			}

			// A marked stop is final; the others return to the plan right before the write, after the checks.
			if ($heldStop['deliveryStatus'] !== null || $heldStop['driverId'] === null)
			{
				return $this->changed($visitId);
			}

			$isReturned = true;
		}

		if ($onlyUnassigned && isset($heldStop['driverId']))
		{
			return $this->changed($visitId);
		}

		$stop = $heldStop;

		$visit = $this->visits->get($visitId);
		if ($visit === null || $visit['state'] !== VisitRepository::STATE_ACTIVE || $visit['isActivityDeleted'])
		{
			return $this->deleted();
		}

		// The held runs keep a sync and an issue of another date away from the visit only while it stays on their date:
		// a visit on another one is on its way there, and a sync of that date takes its stop under its own lock.
		$heldDate = $stop === null ? $date : $stop['deliveryDate'];
		if ($visit['date']->format(self::DATE_FORMAT) !== $heldDate->format(self::DATE_FORMAT))
		{
			return $this->changed($visitId);
		}

		if (isset($changes['date']) && $visit['cancelledBy'] !== null)
		{
			return new Error('The visit is cancelled by the manager', DeliveryErrorCode::VISIT_CANCELLED);
		}

		$products = $this->products->listByVisits([$visitId])[$visitId] ?? [];
		if (!$this->matches($expected, $visit, $products))
		{
			if ($stop !== null && $stop['issueId'] === null)
			{
				$this->refreshStop($visitId, $stop);
				$this->runChangeNotifier()->addDates($stop['deliveryDate']);
			}

			return $this->changed($visitId);
		}

		if ($service !== null && ($stop === null || $stop['serviceMinutes'] !== $service['seen']))
		{
			return $this->changed($visitId);
		}

		if (isset($changes['products']))
		{
			$newProducts = $this->productsWithSnapshot($changes['products'], $products, $dealRows);
			if ($newProducts === null)
			{
				return (new StopFieldsRule())->invalid(StopFieldsRule::FIELD_PRODUCTS);
			}

			$changes['products'] = $newProducts;
		}

		if (!$isReturned)
		{
			return $this->writeHeld($visitId, $stop, $changes, $service);
		}

		return $this->returnAndWriteHeld($visitId, $stop, $changes, $service, $changedIssuedStop);
	}

	/**
	 * The stop returns to the plan and the edit is written in one transaction: an error of the write takes the return
	 * back. The new date moves the returned stop after the lock is released.
	 *
	 * @param StoredStop $stop the issued stop without a mark, read under the lock
	 * @param StopChanges $changes
	 * @param ServiceChange|null $service
	 * @param StoredStop|null $changedIssuedStop
	 * @param-out StoredStop|null $changedIssuedStop
	 */
	private function returnAndWriteHeld(
		int $visitId,
		array $stop,
		array $changes,
		?array $service,
		?array &$changedIssuedStop,
	): ?Error
	{
		/** @var Connection $connection */
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			$outcome = $this->issuedStopReturn()->returnWithOutcome(
				$stop['runId'],
				$stop['deliveryDate']->format(self::DATE_FORMAT),
				[$stop],
				$this->userId,
			);
			if (!in_array($stop['id'], $outcome['returnedStopIds'], true))
			{
				// The visit is cancelled and the stop left the deliveries, or the stop is not issued any more
				$connection->commitTransaction();
				if ($outcome['changed'])
				{
					$changedIssuedStop = $stop;
				}
				else
				{
					$this->runChangeNotifier()->addDates($stop['deliveryDate']);
				}

				return $this->changed($visitId);
			}

			$error = $this->writeHeld($visitId, $this->stops->get($stop['id']), $changes, $service);
			if ($error !== null)
			{
				$connection->rollbackTransaction();

				return $error;
			}

			$connection->commitTransaction();
			$changedIssuedStop = $stop;
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}

		return null;
	}

	/**
	 * @param StoredStop|null $stop
	 * @param StopChanges $changes
	 * @param ServiceChange|null $service
	 */
	private function writeHeld(int $visitId, ?array $stop, array $changes, ?array $service): ?Error
	{
		$written = $this->source->update($visitId, $changes, $this->userId);
		if (!$written->isSuccess())
		{
			return $written->getErrors()[0]
				?? new Error('The visit is not written', DeliveryErrorCode::ACTIVITY_WRITE_FAILED)
			;
		}

		if ($stop !== null)
		{
			$activity = $written->getData()['activity'];
			$this->stops->refreshSnapshot($stop['id'], $activity);

			$reasonCode = $this->reasonCodeOf($changes, $activity, $stop['reasonCode']);
			if ($reasonCode !== false)
			{
				$this->stops->updateFieldsIf($stop['id'], $stop['runId'], [], [], $reasonCode);
			}

			if ($service !== null)
			{
				$this->stops->setServiceMinutesIf($stop['id'], $stop['runId'], $service['seen'], $service['minutes']);
			}

			$this->runChangeNotifier()->addDates($stop['deliveryDate']);
		}

		return null;
	}

	/**
	 * @param StopFieldsExpected $expected
	 * @param StoredVisit $visit
	 * @param list<VisitProduct> $products
	 */
	private function matches(array $expected, array $visit, array $products): bool
	{
		if (isset($expected['date']) && $expected['date'] !== $visit['date']->format(self::DATE_FORMAT))
		{
			return false;
		}

		$window = ['from' => $visit['windowFrom'], 'to' => $visit['windowTo']];
		if (isset($expected['window']) && $expected['window'] !== $window)
		{
			return false;
		}

		$address = $expected['address'] ?? null;
		if (is_array($address))
		{
			if ($address !== [
				'text' => $visit['address'] ?? '',
				'latitude' => $visit['latitude'],
				'longitude' => $visit['longitude'],
			])
			{
				return false;
			}
		}
		elseif ($address !== null && $address !== $visit['address'])
		{
			return false;
		}

		if (isset($expected['comment']) && $expected['comment'] !== $visit['comment'])
		{
			return false;
		}

		if (!isset($expected['products']))
		{
			return true;
		}

		$quantities = array_column($products, 'quantity', 'productRowId');
		if (count($quantities) !== count($expected['products']))
		{
			return false;
		}

		foreach ($expected['products'] as $rowId => $quantity)
		{
			if (!isset($quantities[$rowId]) || abs($quantities[$rowId] - $quantity) > self::QUANTITY_EPSILON)
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * The new products of the visit: a row of the visit keeps its snapshot, a new row takes the one of the deal. A row
	 * absent from the deal cannot be added, and a quantity cannot grow above the one of the deal; a user who may not
	 * read the deal gets no rows of it, so he changes and removes the rows of the visit only.
	 *
	 * @param list<array{productRowId: int, quantity: float}> $rows
	 * @param list<VisitProduct> $products
	 * @param list<DealProductRow> $dealRows
	 * @return list<array{productRowId: int, quantity: float, productId?: int, name?: string, measure?: ?string}>|null
	 *     null when a row cannot be taken
	 */
	private function productsWithSnapshot(array $rows, array $products, array $dealRows): ?array
	{
		$visitQuantities = array_column($products, 'quantity', 'productRowId');
		/** @var array<int, DealProductRow> $dealRowsById */
		$dealRowsById = array_column($dealRows, null, 'productRowId');

		$newRows = [];
		foreach ($rows as $row)
		{
			$rowId = $row['productRowId'];
			$dealRow = $dealRowsById[$rowId] ?? null;
			$isInVisit = isset($visitQuantities[$rowId]);
			if (!$isInVisit && $dealRow === null)
			{
				return null;
			}

			$isGrowing = !$isInVisit || $row['quantity'] > $visitQuantities[$rowId] + self::QUANTITY_EPSILON;
			if ($isGrowing && $dealRow !== null && $row['quantity'] > $dealRow['quantity'] + self::QUANTITY_EPSILON)
			{
				return null;
			}

			if ($isInVisit || $dealRow === null)
			{
				$newRows[] = $row;

				continue;
			}

			$newRows[] = $row + [
				'productId' => $dealRow['productId'],
				'name' => $dealRow['name'],
				'measure' => $dealRow['measure'],
			];
		}

		return $newRows;
	}

	/**
	 * @return list<DealProductRow>
	 */
	private function dealRowsOf(int $visitId): array
	{
		$visit = $this->visits->get($visitId);

		return $visit === null ? [] : $this->dealProductReader()->rows($this->userId, $visit['dealId']);
	}

	/**
	 * The stop shows the visit as it is: the edit of another author reaches the table with the refusal.
	 *
	 * @param StoredStop $stop
	 */
	private function refreshStop(int $visitId, array $stop): void
	{
		$activity = $this->source->getByIds([$visitId])[$visitId] ?? null;
		if ($activity !== null)
		{
			$this->stops->refreshSnapshot($stop['id'], $activity);
		}
	}

	/**
	 * @param StopChanges $changes
	 * @param array{latitude: ?float, longitude: ?float} $activity
	 * @return string|false|null false when the reason stays
	 */
	private function reasonCodeOf(array $changes, array $activity, ?string $reasonCode): string|false|null
	{
		if (!isset($changes['address']))
		{
			return false;
		}

		if ($activity['latitude'] === null || $activity['longitude'] === null)
		{
			return ActivitySync::REASON_ADDRESS_NOT_FOUND;
		}

		return $reasonCode === ActivitySync::REASON_ADDRESS_NOT_FOUND ? null : false;
	}

	private function changed(int $visitId): Error
	{
		return new Error(
			'The visit is changed by another operation',
			DeliveryErrorCode::STOP_CHANGED,
			['visitId' => $visitId],
		);
	}

	private function deleted(): Error
	{
		return new Error('The visit of the delivery is deleted', DeliveryErrorCode::ACTIVITY_DELETED);
	}

	private function useMasterOnly(bool $state): void
	{
		Application::getInstance()->getConnectionPool()->useMasterOnly($state);
	}
}
