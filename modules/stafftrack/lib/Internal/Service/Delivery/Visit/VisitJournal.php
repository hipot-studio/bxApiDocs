<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Visit;

use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitEventRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitRepository;

/**
 * The journal of the events of a visit for its copy in CRM (contract VISIT-EVENTS). Each event but `copy` becomes an
 * entry of the deal history; every event refreshes the copy. An event adds one to the revision of the visit, so CRM
 * skips a stale snapshot.
 *
 * The journal opens no transaction: the command that changes the visit writes its events in its own one. The events
 * are sent to CRM by one background job of the request, after the lock of the runs is released and the transaction
 * is committed; what it fails to send the retry agent sends later.
 */
class VisitJournal
{
	/** {date: 'Y-m-d', windowFrom: ?int, windowTo: ?int} — the date and the window the visit was created on. */
	public const TYPE_CREATED = 'created';
	/** {driverId: int} */
	public const TYPE_ISSUED = 'issued';
	/** {driverId: int} — the logist gave a visit that is not issued another driver; a driver taken off is `copy`. */
	public const TYPE_DRIVER_ASSIGNED = 'driver_assigned';
	/** {date: 'Y-m-d'} — the logist took the stop of the visit off the date. */
	public const TYPE_EXCLUDED = 'excluded';
	/** {from: 'Y-m-d', to: 'Y-m-d'} */
	public const TYPE_DATE_CHANGED = 'date_changed';
	/** {from: {from: ?int, to: ?int}, to: {from: ?int, to: ?int}} */
	public const TYPE_WINDOW_CHANGED = 'window_changed';
	/** {status: string, reason?: string} */
	public const TYPE_MARKED = 'marked';
	/** {date: 'Y-m-d', isInRun: bool} — isInRun: the visit stays «cancelled» in the run of its driver. */
	public const TYPE_CANCELLED = 'cancelled';
	/** {date: 'Y-m-d', windowFrom: ?int, windowTo: ?int} */
	public const TYPE_RESTORED = 'restored';
	/** {address?: string, comment?: true, products?: true} */
	public const TYPE_CHANGED = 'changed';
	/** {driverId: int, date: 'Y-m-d'} — the logist took an issued stop that is not marked off its driver. */
	public const TYPE_RETURNED = 'returned';
	/** No data, no entry of the history: the copy is refreshed only. */
	public const TYPE_COPY = 'copy';

	public const TYPES = [
		self::TYPE_CREATED,
		self::TYPE_ISSUED,
		self::TYPE_DRIVER_ASSIGNED,
		self::TYPE_EXCLUDED,
		self::TYPE_DATE_CHANGED,
		self::TYPE_WINDOW_CHANGED,
		self::TYPE_MARKED,
		self::TYPE_CANCELLED,
		self::TYPE_RESTORED,
		self::TYPE_CHANGED,
		self::TYPE_RETURNED,
		self::TYPE_COPY,
	];

	/** A background job that sends the events is already waiting for the end of the request. */
	private static bool $isSendingScheduled = false;

	private readonly VisitEventRepository $events;
	private readonly VisitRepository $visits;

	public function __construct(?VisitEventRepository $events = null, ?VisitRepository $visits = null)
	{
		$this->events = $events ?? new VisitEventRepository();
		$this->visits = $visits ?? new VisitRepository();
	}

	/**
	 * @return int identifier of the event
	 * @throws ArgumentException on an unknown type
	 * @throws PersistenceException
	 */
	public function record(int $visitId, string $type, array $data, int $authorId): int
	{
		$eventId = $this->recordInTransaction($visitId, $type, $data, $authorId);
		$this->scheduleSending();

		return $eventId;
	}

	public function recordInTransaction(int $visitId, string $type, array $data, int $authorId): int
	{
		if (!in_array($type, self::TYPES, true))
		{
			throw new ArgumentException('Unknown type of a visit event: ' . $type, 'type');
		}

		$eventId = $this->events->add($visitId, $type, $data, $authorId);
		$this->visits->bumpRevision($visitId);

		return $eventId;
	}

	/**
	 * Records the same event for each of the visits once, as {@see self::record()} does for one visit, with one write
	 * of the events and one of the revisions for a batch: a command that changes the stops of a date records the
	 * events of many visits in its transaction.
	 *
	 * @param list<int> $visitIds
	 * @throws ArgumentException on an unknown type
	 * @throws PersistenceException
	 */
	public function recordMany(array $visitIds, string $type, array $data, int $authorId): void
	{
		if (!in_array($type, self::TYPES, true))
		{
			throw new ArgumentException('Unknown type of a visit event: ' . $type, 'type');
		}

		$visitIds = array_values(array_unique($visitIds));
		if ($visitIds === [])
		{
			return;
		}

		$this->events->addMany($visitIds, $type, $data, $authorId);
		$this->visits->bumpRevisions($visitIds);
		$this->scheduleSending();
	}

	public function afterCommit(): void
	{
		$this->scheduleSending();
	}

	protected function scheduleSending(): void
	{
		if (self::$isSendingScheduled)
		{
			return;
		}

		self::$isSendingScheduled = true;
		Application::getInstance()->addBackgroundJob(static function (): void {
			self::$isSendingScheduled = false;
			(new VisitEventSender())->send();
		});
	}
}
