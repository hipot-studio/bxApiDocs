<?php

declare(strict_types=1);

namespace Bitrix\Crm\Activity\Provider\StaffTrack;

use Bitrix\Crm\Badge\Type\StaffTrackVisitStatus;
use Bitrix\Crm\DealTable;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\Timeline\StaffTrack\VisitController;
use Bitrix\Main\Application;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;
use CCrmActivity;
use CCrmOwnerType;

/**
 * The entry point of CRM for the module of visits (CRM-VISIT-ENTRY): it creates the activity «Visit» of a visit and
 * applies the events of the journal of the visit to the copy in the activity, the history and the badge of the deal.
 *
 * The module of visits calls it by name, after the lock of its runs is released and outside its transaction. No
 * rights are checked: the module of visits has checked them. Every write goes inside {@see VisitWriteScope} and skips
 * the hooks of the associated entity, so the copy never comes back to the module of visits as a change of the visit.
 *
 * It is a class of its own and not methods of {@see Visit}: the base provider has a method `createActivity` of
 * its own, not static.
 */
final class VisitEntry
{
	public const ERROR_SNAPSHOT_INVALID = 'STAFFTRACK_VISIT_SNAPSHOT_INVALID';
	public const ERROR_ACTIVITY_NOT_FOUND = 'STAFFTRACK_VISIT_ACTIVITY_NOT_FOUND';
	public const ERROR_ACTIVITY_NOT_SAVED = 'STAFFTRACK_VISIT_ACTIVITY_NOT_SAVED';
	public const ERROR_HISTORY_NOT_SAVED = 'STAFFTRACK_VISIT_HISTORY_NOT_SAVED';

	private const VISIT_STATE_CANCELLED = 'cancelled';

	/** The end of a visit whose window has no end: 19:00, in minutes from midnight (Р17). */
	private const DEFAULT_WINDOW_END = 1140;

	private const BADGE_VALUES = [
		StaffTrackVisitStatus::PLANNED,
		StaffTrackVisitStatus::DELIVERED,
		StaffTrackVisitStatus::NOT_DELIVERED,
	];

	/**
	 * Creates the activity of a visit in its deal from the snapshot of the visit: the responsible is the manager who
	 * created the visit (Q6); the module of visits ties the visit to the activity itself.
	 *
	 * @param array $snapshot the visit, contract VISIT-SNAPSHOT
	 * @return Result data `activityId`
	 */
	public static function createActivity(array $snapshot): Result
	{
		$result = new Result();
		if (!self::isSnapshot($snapshot))
		{
			return $result->addError(self::snapshotInvalid());
		}

		$dealId = (int)$snapshot['dealId'];
		$responsibleId = (int)$snapshot['responsibleId'];
		$fields = [
			'TYPE_ID' => \CCrmActivityType::Provider,
			'PROVIDER_ID' => Visit::PROVIDER_ID,
			'PROVIDER_TYPE_ID' => Visit::PROVIDER_TYPE_ID,
			'SUBJECT' => Visit::getName(),
			'ASSOCIATED_ENTITY_ID' => (int)$snapshot['visitId'],
			'OWNER_TYPE_ID' => CCrmOwnerType::Deal,
			'OWNER_ID' => $dealId,
			'BINDINGS' => [['OWNER_TYPE_ID' => CCrmOwnerType::Deal, 'OWNER_ID' => $dealId]],
			'RESPONSIBLE_ID' => $responsibleId,
			'AUTHOR_ID' => $responsibleId,
			'COMPLETED' => 'N',
			'PRIORITY' => \CCrmActivityPriority::Medium,
			'SETTINGS' => [
				Visit::SETTINGS_SNAPSHOT => $snapshot,
				Visit::SETTINGS_REVISION => (int)$snapshot['revision'],
				Visit::SETTINGS_LAST_EVENT_ID => 0,
			],
		] + self::fieldsOfSnapshot($snapshot);

		$activityId = VisitWriteScope::run(
			static fn () => CCrmActivity::Add(
				$fields,
				false,
				true,
				[
					'SKIP_ASSOCIATED_ENTITY' => true,
					'REGISTER_SONET_EVENT' => false,
					'CURRENT_USER' => $responsibleId,
				],
			),
		);
		if (!is_numeric($activityId) || (int)$activityId <= 0)
		{
			return $result->addError(new Error(
				'The activity of the visit is not added: ' . CCrmActivity::GetLastErrorMessage(),
				self::ERROR_ACTIVITY_NOT_SAVED,
			));
		}

		return $result->setData(['activityId' => (int)$activityId]);
	}

	/**
	 * Applies an event of the journal of a visit to its activity: the copy, the entry of the deal history and the
	 * badge of the deal.
	 *
	 * The journal delivers an event at least once: an event already applied (its ID is not above the last applied
	 * one) changes nothing. A snapshot not newer than the copy (by revision) leaves the copy and the badge as they
	 * are; the entry of the history is still written. `copy` writes no entry. The badge follows an issued visit: its
	 * mark, «planned» before it; a visit not issued or cancelled has none (Р33, Р61). An event of a visit whose
	 * activity is gone is consumed: its entry goes to the deal of the snapshot.
	 *
	 * @param array $event `{id, type, authorId, data, snapshot}`, contract VISIT-EVENTS
	 */
	public static function applyEvent(int $activityId, array $event): Result
	{
		$result = new Result();

		$activity = $activityId > 0 ? CCrmActivity::GetByID($activityId, false) : null;
		if (!is_array($activity))
		{
			return self::applyEventOfDeletedActivity($activityId, $event);
		}

		if (($activity['PROVIDER_ID'] ?? null) !== Visit::PROVIDER_ID)
		{
			return $result->addError(self::activityNotFound());
		}

		$snapshot = is_array($event['snapshot'] ?? null) ? $event['snapshot'] : [];
		$visitId = (int)$activity['ASSOCIATED_ENTITY_ID'];
		if (!self::isSnapshot($snapshot) || (int)$snapshot['visitId'] !== $visitId)
		{
			return $result->addError(self::snapshotInvalid());
		}

		$settings = is_array($activity['SETTINGS'] ?? null) ? $activity['SETTINGS'] : [];
		$eventId = (int)($event['id'] ?? 0);
		if ($eventId > 0 && $eventId <= (int)($settings[Visit::SETTINGS_LAST_EVENT_ID] ?? 0))
		{
			return $result;
		}

		$dealId = self::dealIdOf($activityId);
		if ($dealId === null)
		{
			return $result->addError(self::activityNotFound());
		}

		$deal = new ItemIdentifier(CCrmOwnerType::Deal, $dealId);
		$authorId = (int)($event['authorId'] ?? 0);
		$isNewer = (int)$snapshot['revision'] > (int)($settings[Visit::SETTINGS_REVISION] ?? 0);
		$previous = is_array($settings[Visit::SETTINGS_SNAPSHOT] ?? null) ? $settings[Visit::SETTINGS_SNAPSHOT] : [];

		$fields = [];
		if ($eventId > 0)
		{
			$settings[Visit::SETTINGS_LAST_EVENT_ID] = $eventId;
		}

		if ($isNewer)
		{
			$settings[Visit::SETTINGS_SNAPSHOT] = $snapshot;
			$settings[Visit::SETTINGS_REVISION] = (int)$snapshot['revision'];
			$fields = self::fieldsOfSnapshot($snapshot);
		}
		$fields['SETTINGS'] = $settings;

		// The entry and the ID of the applied event are written together: a repeated delivery writes no second entry.
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			$error = self::writeEntry($deal, $authorId, $visitId, $eventId, $event, $snapshot)
				?? self::updateActivity($activityId, $fields, $authorId)
			;
			if ($error !== null)
			{
				$connection->rollbackTransaction();

				return $result->addError($error);
			}

			if ($isNewer)
			{
				self::applyBadge($deal, $activityId, $snapshot, $previous);
			}

			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}

		return $result;
	}

	/**
	 * An event of a visit whose activity is gone (deleted or moved to the recycle bin, the visit cancelled with it):
	 * the entry of the history is still written to the deal of the snapshot, there is no copy to refresh and the badge
	 * of the activity is removed. Without the deal there is nothing to apply the event to.
	 */
	private static function applyEventOfDeletedActivity(int $activityId, array $event): Result
	{
		$result = new Result();

		$snapshot = is_array($event['snapshot'] ?? null) ? $event['snapshot'] : [];
		if (!self::isSnapshot($snapshot) || !self::dealExists((int)$snapshot['dealId']))
		{
			return $result->addError(self::activityNotFound());
		}

		$deal = new ItemIdentifier(CCrmOwnerType::Deal, (int)$snapshot['dealId']);
		$visitId = (int)$snapshot['visitId'];
		$eventId = (int)($event['id'] ?? 0);
		$typeCategoryId = VisitController::typeCategoryOf((string)($event['type'] ?? ''));

		// A repeated delivery writes no second entry: there is no activity to keep the last applied event.
		$isApplied = $typeCategoryId !== null
			&& VisitController::getInstance()->hasEntryOfEvent($deal, $typeCategoryId, $visitId, $eventId)
		;
		if (!$isApplied)
		{
			$error = self::writeEntry($deal, (int)($event['authorId'] ?? 0), $visitId, $eventId, $event, $snapshot);
			if ($error !== null)
			{
				return $result->addError($error);
			}
		}

		if ($activityId > 0)
		{
			StaffTrackVisitStatus::remove($deal, $activityId);
		}

		return $result;
	}

	private static function dealExists(int $dealId): bool
	{
		return $dealId > 0 && DealTable::getCount(['=ID' => $dealId]) > 0;
	}

	private static function writeEntry(
		ItemIdentifier $deal,
		int $authorId,
		int $visitId,
		int $eventId,
		array $event,
		array $snapshot,
	): ?Error
	{
		$typeCategoryId = VisitController::typeCategoryOf((string)($event['type'] ?? ''));
		if ($typeCategoryId === null)
		{
			return null;
		}

		$entryId = VisitController::getInstance()->onVisitEvent(
			$deal,
			$typeCategoryId,
			$authorId,
			$visitId,
			$eventId,
			is_array($event['data'] ?? null) ? $event['data'] : [],
			$snapshot,
		);

		return $entryId === null
			? new Error('The entry of the history of the visit is not added', self::ERROR_HISTORY_NOT_SAVED)
			: null
		;
	}

	private static function updateActivity(int $activityId, array $fields, int $authorId): ?Error
	{
		$options = ['SKIP_ASSOCIATED_ENTITY' => true, 'REGISTER_SONET_EVENT' => false];
		if ($authorId > 0)
		{
			$options['CURRENT_USER'] = $authorId;
		}

		$isUpdated = VisitWriteScope::run(
			static fn (): bool => (bool)CCrmActivity::Update($activityId, $fields, false, false, $options),
		);

		return $isUpdated
			? null
			: new Error(
				'The activity of the visit is not updated: ' . CCrmActivity::GetLastErrorMessage(),
				self::ERROR_ACTIVITY_NOT_SAVED,
			)
		;
	}

	/**
	 * The snapshot has what the activity needs: the visit, its revision, the deal, the responsible and the deadline.
	 */
	private static function isSnapshot(array $snapshot): bool
	{
		foreach (['visitId', 'dealId', 'responsibleId', 'deadline'] as $key)
		{
			if (!is_numeric($snapshot[$key] ?? null) || (int)$snapshot[$key] <= 0)
			{
				return false;
			}
		}

		return is_numeric($snapshot['revision'] ?? null);
	}

	/**
	 * The time and the place of the activity: it ends at the deadline of the visit (the end of the window or 19:00 of
	 * the date, in the time zone of the portal, Р17, Р31) and starts at the start of the window.
	 */
	private static function fieldsOfSnapshot(array $snapshot): array
	{
		$deadline = (int)$snapshot['deadline'];
		$start = $deadline;

		$windowFrom = is_numeric($snapshot['windowFrom'] ?? null) ? (int)$snapshot['windowFrom'] : null;
		$windowTo = is_numeric($snapshot['windowTo'] ?? null) ? (int)$snapshot['windowTo'] : self::DEFAULT_WINDOW_END;
		if ($windowFrom !== null && $windowFrom >= 0 && $windowFrom < $windowTo)
		{
			$start = $deadline - ($windowTo - $windowFrom) * 60;
		}

		return [
			'START_TIME' => DateTime::createFromTimestamp($start),
			'END_TIME' => DateTime::createFromTimestamp($deadline),
			'LOCATION' => is_string($snapshot['address'] ?? null) ? $snapshot['address'] : '',
		];
	}

	/**
	 * The badge keeps the order of the visits of the deal (Р65, {@see StaffTrackVisitStatus::put()}).
	 */
	private static function applyBadge(ItemIdentifier $deal, int $activityId, array $snapshot, array $previous): void
	{
		$hasBadge = ($snapshot['isIssued'] ?? false) === true
			&& ($snapshot['state'] ?? null) !== self::VISIT_STATE_CANCELLED
		;
		if ($hasBadge)
		{
			$status = $snapshot['deliveryStatus'] ?? null;
			StaffTrackVisitStatus::put(
				$deal,
				$activityId,
				in_array($status, self::BADGE_VALUES, true) ? $status : StaffTrackVisitStatus::PLANNED,
			);

			return;
		}

		if (($previous['isIssued'] ?? false) === true || ($snapshot['state'] ?? null) === self::VISIT_STATE_CANCELLED)
		{
			StaffTrackVisitStatus::remove($deal, $activityId);
		}
	}

	/**
	 * @return int|null the deal of the activity: its only binding to a deal
	 */
	private static function dealIdOf(int $activityId): ?int
	{
		$dealIds = [];
		foreach (CCrmActivity::GetBindings($activityId) ?: [] as $binding)
		{
			if ((int)($binding['OWNER_TYPE_ID'] ?? 0) === CCrmOwnerType::Deal && (int)($binding['OWNER_ID'] ?? 0) > 0)
			{
				$dealIds[] = (int)$binding['OWNER_ID'];
			}
		}

		return count($dealIds) === 1 ? $dealIds[0] : null;
	}

	private static function snapshotInvalid(): Error
	{
		return new Error('The snapshot of the visit is not valid', self::ERROR_SNAPSHOT_INVALID);
	}

	private static function activityNotFound(): Error
	{
		return new Error('The activity of the visit is not found', self::ERROR_ACTIVITY_NOT_FOUND);
	}
}
