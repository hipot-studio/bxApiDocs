<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Visit;

use Bitrix\Main\Type\DateTime;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitProductRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\ActivityDeadline;

/**
 * The visit as its copy in CRM sees it (contract VISIT-SNAPSHOT): scalars only, so CRM needs no class of stafftrack.
 * CRM writes a snapshot only when its revision is newer than the one it keeps. `isCancelled` marks the active visit the
 * manager cancelled while it stays in its run; a snapshot without the key is read as not cancelled.
 * `deliveryReason` is the reason the logist gave to "not delivered" (`MarkStops` writes and clears it through
 * the source), null with any other mark or without one; a snapshot without the key is read as one without a reason.
 *
 * The deadline is computed here, in the time zone of the portal (option `main/default_time_zone`, the zone of the
 * server when it is empty), taken at the deadline itself, so the summer time of the date of the visit counts.
 *
 * @phpstan-import-type StoredVisit from VisitRepository
 * @phpstan-import-type StoredStop from StopRepository
 * @phpstan-import-type VisitProduct from VisitProductRepository
 * @phpstan-type SnapshotProduct array{name: string, measure: ?string, quantity: float, isDeletedFromDeal: bool}
 * @phpstan-type Snapshot array{
 *     visitId: int,
 *     revision: int,
 *     dealId: int,
 *     responsibleId: int,
 *     date: string,
 *     windowFrom: ?int,
 *     windowTo: ?int,
 *     deadline: int,
 *     address: string,
 *     comment: string,
 *     driverId: ?int,
 *     isIssued: bool,
 *     isCancelled: bool,
 *     deliveryStatus: ?string,
 *     deliveryReason: ?string,
 *     state: string,
 *     products: list<SnapshotProduct>,
 * }
 */
class VisitSnapshot
{
	private readonly ActivityDeadline $deadline;

	public function __construct(?ActivityDeadline $deadline = null)
	{
		$this->deadline = $deadline ?? new ActivityDeadline();
	}

	/**
	 * @param StoredVisit $visit
	 * @param StoredStop|null $stop the stop of the visit in the runs, if any
	 * @param list<VisitProduct> $products
	 * @param list<int>|null $dealRowIds the product rows the deal has now; null when they are unknown
	 * @return Snapshot
	 */
	public function of(array $visit, ?array $stop, array $products, ?array $dealRowIds = null): array
	{
		$driverId = $stop === null ? null : ($stop['driverId'] ?? null);

		return [
			'visitId' => $visit['id'],
			'revision' => $visit['revision'],
			'dealId' => $visit['dealId'],
			'responsibleId' => $visit['createdBy'],
			'date' => $visit['date']->format('Y-m-d'),
			'windowFrom' => $visit['windowFrom'],
			'windowTo' => $visit['windowTo'],
			'deadline' => $this->deadlineOf($visit),
			'address' => $visit['address'],
			'comment' => $visit['comment'],
			'driverId' => $driverId !== null && $driverId > 0 ? $driverId : null,
			'isIssued' => $stop !== null && ($stop['issueId'] ?? null) !== null,
			'isCancelled' => $visit['cancelledBy'] !== null,
			'deliveryStatus' => $visit['deliveryStatus'],
			'deliveryReason' => $visit['deliveryReason'],
			'state' => $visit['state'],
			'products' => array_map(
				static fn (array $product): array => [
					'name' => $product['name'],
					'measure' => $product['measure'],
					'quantity' => $product['quantity'],
					'isDeletedFromDeal' => $dealRowIds !== null
						&& !in_array($product['productRowId'], $dealRowIds, true),
				],
				$products,
			),
		];
	}

	/**
	 * The offset of the time zone of the portal to the time zone of the server at the moment, in seconds.
	 */
	protected function portalOffset(DateTime $at): int
	{
		return \CTimeZone::getTimezoneOffset('', $at);
	}

	/**
	 * @param StoredVisit $visit
	 * @return int the deadline as a unix timestamp
	 */
	private function deadlineOf(array $visit): int
	{
		$atServerClock = $this->deadline->compute($visit['date'], $visit['windowTo'], 0);

		return $this->deadline
			->compute($visit['date'], $visit['windowTo'], $this->portalOffset($atServerClock))
			->getTimestamp()
		;
	}
}
