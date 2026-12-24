<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Source;

use Bitrix\Main\Result;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;

/**
 * The visits the deliveries section puts on dates. `activityId` of a record is the identifier of the visit, not of
 * its activity in CRM; `isActivityDeleted` marks a visit whose activity is deleted in CRM. `deliveryReason` is
 * the optional reason of the mark "not delivered". `isCancelled` marks a visit the manager cancelled while it stays in
 * its run; `cancelledAt` is the moment of its last cancel or restore, null when it was never cancelled.
 *
 * Changes: `status` is the mark of the logist, `reason` goes with it and is kept only for "not delivered"; `issue`
 * sets the status "planned" of an issued visit. `products` is the whole new list of the visit: a row the visit has
 * keeps its snapshot, a row it does not have comes with the snapshot of the deal (`productId`, `name`, `measure`).
 *
 * @phpstan-type DeliveryActivityProduct array{
 *     productRowId: int,
 *     productId: int,
 *     name: string,
 *     measure: ?string,
 *     quantity: float,
 * }
 * @phpstan-type DeliveryActivity array{
 *     activityId: int,
 *     dealId: int,
 *     date: Date,
 *     windowFrom: ?int,
 *     windowTo: ?int,
 *     address: string,
 *     latitude: ?float,
 *     longitude: ?float,
 *     clientType: ''|'company'|'contact',
 *     clientId: int,
 *     responsibleId: int,
 *     comment: string,
 *     status: string,
 *     deliveryReason?: ?string,
 *     isActivityDeleted: bool,
 *     isCancelled: bool,
 *     cancelledAt: ?DateTime,
 *     products: list<DeliveryActivityProduct>,
 * }
 * @phpstan-type StopChanges array{
 *     date?: Date,
 *     window?: array{from: ?int, to: ?int},
 *     address?: array{text: string, latitude: ?float, longitude: ?float},
 *     comment?: string,
 *     status?: string,
 *     reason?: ?string,
 *     issue?: array{driverId: int},
 *     products?: list<array{
 *         productRowId: int,
 *         quantity: float,
 *         productId?: int,
 *         name?: string,
 *         measure?: ?string,
 *     }>,
 * }
 */
interface DeliveryActivitySource
{
	public const STATUS_PLANNED = 'planned';
	public const STATUS_DELIVERED = 'delivered';
	public const STATUS_NOT_DELIVERED = 'not_delivered';

	/**
	 * @return list<DeliveryActivity>
	 */
	public function listOnDate(Date $date): array;

	/**
	 * The number of the visits by the first dates of the period.
	 *
	 * @param Date|null $to the last date of the period, inclusive; null — no end
	 * @return array<string, int> 'Y-m-d' => number, dates ascending, at most $limit dates
	 */
	public function activityCountsByDates(Date $from, ?Date $to, int $limit): array;

	/**
	 * The dates of the given visits the source gives.
	 *
	 * @param list<int> $activityIds
	 * @return array<int, string> identifier => 'Y-m-d'
	 */
	public function activityDatesByIds(array $activityIds): array;

	/**
	 * The dates of the given visits the source gives, as {@see self::activityDatesByIds()}, each with
	 * `isActivityDeleted` and `isCancelled` of its record: one read for what the list of the dates needs of the visits
	 * of its stops.
	 *
	 * @param list<int> $activityIds
	 * @return array<int, array{date: string, isActivityDeleted: bool, isCancelled: bool}> identifier => 'Y-m-d' and
	 *     the marks
	 */
	public function activityStatesByIds(array $activityIds): array;

	/**
	 * @param list<int> $activityIds
	 * @return array<int, DeliveryActivity>
	 */
	public function getByIds(array $activityIds): array;

	/**
	 * @param StopChanges $changes
	 */
	public function update(int $activityId, array $changes, int $userId): Result;

	/**
	 * Writes the marks of the logist on a set of visits: the change `status` with its `reason` of
	 * {@see self::update()} for each one, without giving the written visits back.
	 *
	 * @param array<int, array{status: string, reason: ?string}> $marks identifier => mark
	 * @return list<int> the identifiers whose mark is not written: the visit is not active or the write failed
	 */
	public function mark(array $marks, int $userId): array;

	/**
	 * Records the issue and initializes the delivery status for a set of visits in the caller's transaction.
	 *
	 * @param array<int, int> $driverIds identifier => the driver the visit is issued to
	 * @return list<int> the identifiers whose issue is not written: the visit is not active or the write failed
	 */
	public function issue(array $driverIds, int $userId): array;
}
