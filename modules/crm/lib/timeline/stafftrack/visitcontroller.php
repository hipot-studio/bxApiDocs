<?php

declare(strict_types=1);

namespace Bitrix\Crm\Timeline\StaffTrack;

use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\Timeline;
use Bitrix\Crm\Timeline\LogMessageType;

/**
 * Entries of the deal history about a visit of the module of visits (stafftrack), one per event of the journal of
 * the visit but `copy` (contract VISIT-EVENTS), and the completion of its activity with a result (record №9).
 *
 * SETTINGS of an entry: `{visitId, eventId, data, snapshot}`, read by
 * {@see \Bitrix\Crm\Service\Timeline\Item\LogMessage\StaffTrack\VisitLogMessage}. A window of the module of visits
 * is minutes from midnight; the entry keeps it as 'HH:MM', the way the history shows it.
 *
 * The entry belongs to the deal, not to the activity: the history of a visit stays in the deal when its activity is
 * deleted (Р48).
 */
final class VisitController extends Timeline\Controller
{
	/** The event types of the journal of a visit that are entries of the history, by their log message type. */
	private const TYPE_CATEGORIES = [
		'created' => LogMessageType::STAFFTRACK_VISIT_CREATED,
		'issued' => LogMessageType::STAFFTRACK_VISIT_ISSUED,
		'excluded' => LogMessageType::STAFFTRACK_VISIT_EXCLUDED,
		'date_changed' => LogMessageType::STAFFTRACK_VISIT_DATE_CHANGED,
		'window_changed' => LogMessageType::STAFFTRACK_VISIT_WINDOW_CHANGED,
		'marked' => LogMessageType::STAFFTRACK_VISIT_MARKED,
		'cancelled' => LogMessageType::STAFFTRACK_VISIT_CANCELLED,
		'restored' => LogMessageType::STAFFTRACK_VISIT_RESTORED,
		'changed' => LogMessageType::STAFFTRACK_VISIT_CHANGED,
	];

	/**
	 * @return int|null the log message type of an event of the journal; null for `copy` and an unknown type
	 */
	public static function typeCategoryOf(string $eventType): ?int
	{
		return self::TYPE_CATEGORIES[$eventType] ?? null;
	}

	/**
	 * Whether the deal already has the entry of an event of the journal of a visit: an event of a visit whose
	 * activity is deleted has no activity to keep the ID of the last applied event, so its repeated delivery is
	 * told by the entries themselves.
	 */
	public function hasEntryOfEvent(ItemIdentifier $deal, int $typeCategoryId, int $visitId, int $eventId): bool
	{
		if ($eventId <= 0)
		{
			return false;
		}

		$entry = Timeline\Entity\TimelineTable::query()
			->setSelect(['ID'])
			->where('SOURCE_ID', self::sourceIdOf($visitId, $eventId))
			->where('TYPE_ID', Timeline\TimelineType::LOG_MESSAGE)
			->where('TYPE_CATEGORY_ID', $typeCategoryId)
			->where('BINDINGS.ENTITY_TYPE_ID', $deal->getEntityTypeId())
			->where('BINDINGS.ENTITY_ID', $deal->getEntityId())
			->setLimit(1)
			->fetch()
		;

		return is_array($entry);
	}

	/**
	 * Writes an entry of the history of the deal and tells the open timelines of the deal about it.
	 *
	 * @param array $data the data of the event
	 * @param array $snapshot the visit after the event, contract VISIT-SNAPSHOT
	 * @return int|null identifier of the entry; null when it is not written
	 */
	public function onVisitEvent(
		ItemIdentifier $deal,
		int $typeCategoryId,
		int $authorId,
		int $visitId,
		int $eventId,
		array $data,
		array $snapshot,
	): ?int
	{
		$entryId = $this->getTimelineEntryFacade()->create(
			Timeline\TimelineEntry\Facade::LOG_MESSAGE,
			[
				'TYPE_CATEGORY_ID' => $typeCategoryId,
				'ENTITY_TYPE_ID' => $deal->getEntityTypeId(),
				'ENTITY_ID' => $deal->getEntityId(),
				'AUTHOR_ID' => $authorId,
				'SOURCE_ID' => $eventId > 0 ? self::sourceIdOf($visitId, $eventId) : '',
				'SETTINGS' => [
					'visitId' => $visitId,
					'eventId' => $eventId,
					'data' => $this->windowsAsTime($data),
					'snapshot' => $this->windowsAsTime($snapshot),
				],
				'BINDINGS' => [
					['ENTITY_TYPE_ID' => $deal->getEntityTypeId(), 'ENTITY_ID' => $deal->getEntityId()],
				],
			],
		);
		if ($entryId <= 0)
		{
			return null;
		}

		$this->sendPullEventOnAdd($deal, $entryId);

		return $entryId;
	}

	/**
	 * SOURCE_ID of the entry of an event of the journal of a visit: the key of {@see self::hasEntryOfEvent()}, on the
	 * index of SOURCE_ID of the timeline, so a repeated delivery is told without reading the entries of the deal.
	 */
	private static function sourceIdOf(int $visitId, int $eventId): string
	{
		return 'stafftrack_visit_' . $visitId . '_' . $eventId;
	}

	/**
	 * The windows of the data of an event and of a snapshot as 'HH:MM': `windowFrom`, `windowTo` and the pairs
	 * `{from, to}` of a change of the window.
	 */
	private function windowsAsTime(array $values): array
	{
		foreach (['windowFrom', 'windowTo'] as $key)
		{
			if (array_key_exists($key, $values))
			{
				$values[$key] = $this->minutesAsTime($values[$key]);
			}
		}

		foreach (['from', 'to'] as $key)
		{
			if (is_array($values[$key] ?? null))
			{
				$values[$key] = [
					'from' => $this->minutesAsTime($values[$key]['from'] ?? null),
					'to' => $this->minutesAsTime($values[$key]['to'] ?? null),
				];
			}
		}

		return $values;
	}

	private function minutesAsTime(mixed $minutes): ?string
	{
		if (is_string($minutes) && !is_numeric($minutes))
		{
			return $minutes === '' ? null : $minutes;
		}

		if (!is_numeric($minutes))
		{
			return null;
		}

		$minutes = (int)$minutes;
		if ($minutes < 0 || $minutes > 24 * 60)
		{
			return null;
		}

		return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
	}
}
