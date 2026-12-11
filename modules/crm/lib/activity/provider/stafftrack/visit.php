<?php

declare(strict_types=1);

namespace Bitrix\Crm\Activity\Provider\StaffTrack;

use Bitrix\Crm\Activity\Provider\Base;
use Bitrix\Crm\Badge\Badge;
use Bitrix\Crm\Badge\Model\BadgeTable;
use Bitrix\Crm\Badge\SourceIdentifier;
use Bitrix\Crm\Badge\Type\StaffTrackVisitStatus;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\Recycling\ActivityController as ActivityRecycling;
use Bitrix\Crm\Service\Container;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;
use CCrmOwnerType;

Loc::loadMessages(__FILE__);

/**
 * The activity «Visit» of a deal: a copy of a visit of the module of visits (stafftrack).
 *
 * The visit is the source of truth and the activity follows it. The module of visits writes the copy inside
 * {@see VisitWriteScope}; every other change of the activity in CRM is passed to the module of visits through its
 * public commands: the deal of the activity changed, the activity was completed, moved to the recycle bin, restored
 * or deleted. `ASSOCIATED_ENTITY_ID` of the activity is the ID of the visit.
 *
 * The module of visits is an optional dependency: without it the provider is unavailable and the hooks call nothing.
 *
 * The module of visits writes the copy through {@see VisitEntry}. SETTINGS of the activity keep the copy: the last
 * applied snapshot of the visit (contract VISIT-SNAPSHOT), its revision and the ID of the last applied event of the
 * journal of the visit.
 */
class Visit extends Base
{
	public const PROVIDER_ID = 'STAFFTRACK_VISIT';
	public const PROVIDER_TYPE_ID = 'VISIT';

	public const ERROR_VISIT_NOT_AWAITING = 'STAFFTRACK_VISIT_NOT_AWAITING_ACTIVITY';
	public const ERROR_DEAL_BINDING = 'STAFFTRACK_VISIT_DEAL_BINDING';
	public const ERROR_VISIT_ISSUED = 'STAFFTRACK_VISIT_ISSUED';

	/** The last applied snapshot of the visit, contract VISIT-SNAPSHOT. */
	public const SETTINGS_SNAPSHOT = 'SNAPSHOT';
	/** The revision of {@see self::SETTINGS_SNAPSHOT}. */
	public const SETTINGS_REVISION = 'REVISION';
	/** The ID of the last applied event of the journal of the visit. */
	public const SETTINGS_LAST_EVENT_ID = 'LAST_EVENT_ID';

	private const STAFFTRACK_MODULE_ID = 'stafftrack';
	private const VISIT_PROVIDER_CLASS = '\\Bitrix\\StaffTrack\\Public\\Provider\\Delivery\\VisitProvider';
	private const COMMAND_NAMESPACE = '\\Bitrix\\StaffTrack\\Public\\Command\\Delivery\\Visit\\';
	private const VISIT_STATE_CANCELLED = 'cancelled';

	/** The fields of the activity of an issued visit that only the module of visits may change (ERR-013). */
	private const FIELDS_OF_ISSUED_VISIT = [
		'SUBJECT',
		'DESCRIPTION',
		'START_TIME',
		'END_TIME',
		'DEADLINE',
		'RESPONSIBLE_ID',
		'PRIORITY',
		'LOCATION',
		'SETTINGS',
		'PROVIDER_PARAMS',
		'ASSOCIATED_ENTITY_ID',
		'OWNER_TYPE_ID',
		'OWNER_ID',
		'BINDINGS',
	];

	private const TIME_FIELDS = ['START_TIME', 'END_TIME', 'DEADLINE'];

	/**
	 * Activities moved to the recycle bin in this hit, by ID: a delete moving an activity to the recycle bin calls
	 * the hook of the deletion of the associated entity right after the hook of the recycle bin.
	 *
	 * @var array<int, true>
	 */
	private static array $movedToRecycleBin = [];

	/**
	 * Visits whose activity the recycle bin restores in this hit, by visit ID: the check of the fields never sees
	 * that an add is a restoration, the hook of the restoration called before the add does.
	 *
	 * @var array<int, true>
	 */
	private static array $restoringVisits = [];

	public static function getId(): string
	{
		return self::PROVIDER_ID;
	}

	public static function getName(): string
	{
		return (string)Loc::getMessage('CRM_ACTIVITY_PROVIDER_STAFFTRACK_VISIT_NAME');
	}

	public static function getTypeId(array $activity): string
	{
		return self::PROVIDER_TYPE_ID;
	}

	public static function getTypes(): array
	{
		return [
			[
				'NAME' => self::getName(),
				'PROVIDER_ID' => self::PROVIDER_ID,
				'PROVIDER_TYPE_ID' => self::PROVIDER_TYPE_ID,
			],
		];
	}

	public static function getTypeName($providerTypeId = null, $direction = \CCrmActivityDirection::Undefined): string
	{
		return self::getName();
	}

	/**
	 * The module of visits is installed and has the public API the provider calls.
	 */
	public static function isAvailable(): bool
	{
		return Loader::includeModule(self::STAFFTRACK_MODULE_ID) && class_exists(static::visitProviderClass());
	}

	public static function isCompletable(): bool
	{
		return true;
	}

	public static function canUseCalendarEvents($providerTypeId = null): bool
	{
		return false;
	}

	/**
	 * An activity is added only for a visit awaiting it and only to one deal (Р12); the activity of an issued visit
	 * may only be completed (Р30, ERR-013). A system write of the module of visits passes as it is.
	 */
	public static function checkFields($action, &$fields, $id, $params = null): Result
	{
		$result = new Result();
		if (!is_array($fields))
		{
			return $result;
		}

		if (VisitWriteScope::isActive())
		{
			// CRM never takes the deadline from a caller: the copy's deadline is the end of the visit (Р17).
			if (!empty($fields['END_TIME']))
			{
				$fields['DEADLINE'] = $fields['END_TIME'];
			}

			return $result;
		}

		$previousFields = is_array($params['PREVIOUS_FIELDS'] ?? null) ? $params['PREVIOUS_FIELDS'] : [];

		if ($action === self::ACTION_ADD)
		{
			$visitId = (int)($fields['ASSOCIATED_ENTITY_ID'] ?? 0);
			if (
				$visitId <= 0
				|| !static::isAvailable()
				|| (
					!static::visitProvider()->isAwaitingActivity($visitId)
					&& !(isset(self::$restoringVisits[$visitId]) && self::isIssuedWithoutActivity($visitId))
				)
			)
			{
				return $result->addError(static::error(self::ERROR_VISIT_NOT_AWAITING));
			}

			if (self::dealIdOfBindings(self::bindingsOf($fields)) === null)
			{
				return $result->addError(static::error(self::ERROR_DEAL_BINDING));
			}

			return $result;
		}

		if (array_key_exists('BINDINGS', $fields) && self::dealIdOfBindings(self::bindingsOf($fields)) === null)
		{
			return $result->addError(static::error(self::ERROR_DEAL_BINDING));
		}

		$visitId = (int)($previousFields['ASSOCIATED_ENTITY_ID'] ?? 0);
		if (
			$visitId > 0
			&& self::changesFieldsOfIssuedVisit($fields, $previousFields)
			&& static::isAvailable()
			&& static::visitProvider()->isIssued($visitId)
		)
		{
			return $result->addError(static::error(self::ERROR_VISIT_ISSUED));
		}

		return $result;
	}

	/**
	 * The deal of the activity changed — the visit changes its deal (Р36); the activity is completed — the visit not
	 * issued is cancelled (Р54). Both commands leave an issued visit as it is (Р47).
	 */
	public static function updateAssociatedEntity($entityId, array $activity, array $options = []): Result
	{
		$result = new Result();
		$visitId = (int)$entityId;
		if ($visitId <= 0 || !static::canCallStaffTrack())
		{
			return $result;
		}

		$authorId = self::authorId($options);

		$dealId = self::dealIdOfBindings(self::bindingsOf($activity));
		if ($dealId !== null)
		{
			$result->addErrors(static::command('ChangeVisitDeal', $authorId)->execute($visitId, $dealId)->getErrors());
		}

		if (($activity['COMPLETED'] ?? 'N') === 'Y')
		{
			$result->addErrors(static::command('CancelVisit', $authorId)->execute($visitId)->getErrors());
		}

		return $result;
	}

	/**
	 * The activity moved to another deal on a merge of deals.
	 */
	public static function rebindAssociatedEntity(
		$entityId,
		$oldOwnerTypeId,
		$newEntityTypeId,
		$oldOwnerId,
		$newOwnerId,
	)
	{
		$visitId = (int)$entityId;
		if (
			$visitId <= 0
			|| (int)$newEntityTypeId !== CCrmOwnerType::Deal
			|| (int)$newOwnerId <= 0
			|| !static::canCallStaffTrack()
		)
		{
			return;
		}

		static::command('ChangeVisitDeal', self::authorId())->execute($visitId, (int)$newOwnerId);
	}

	/**
	 * The activity goes to the recycle bin: a visit not issued is cancelled and can come back with the activity
	 * (Р35); an issued visit stays with its driver as «activity deleted» and loses its badge (Р48, ERR-014).
	 */
	public static function processMovingToRecycleBin(array $activityFields, ?array $params = null): Result
	{
		$result = new Result();

		$activityId = (int)($activityFields['ID'] ?? 0);
		if ($activityId > 0)
		{
			self::$movedToRecycleBin[$activityId] = true;
		}

		$visitId = (int)($activityFields['ASSOCIATED_ENTITY_ID'] ?? 0);
		if ($visitId <= 0 || !static::canCallStaffTrack())
		{
			return $result;
		}

		$authorId = self::authorId();
		if (!static::visitProvider()->isIssued($visitId))
		{
			return $result->addErrors(static::command('CancelVisit', $authorId)->execute($visitId)->getErrors());
		}

		$result->addErrors(static::command('DeleteVisit', $authorId)->execute($visitId)->getErrors());

		// The recycle bin keeps the badge of the activity for its restoration, an issued visit loses it (ERR-014).
		$dealId = self::dealIdOfBindings(self::bindingsOf($activityFields));
		$recyclingEntityId = $activityId > 0 ? ActivityRecycling::getInstance()->getRecyclingEntityId($activityId) : 0;
		if ($dealId !== null && $recyclingEntityId > 0)
		{
			$deal = new ItemIdentifier(CCrmOwnerType::Deal, $dealId);
			BadgeTable::deleteByIdentifiersAndType(
				$deal,
				new SourceIdentifier(
					SourceIdentifier::CRM_OWNER_TYPE_PROVIDER,
					CCrmOwnerType::SuspendedActivity,
					$recyclingEntityId,
				),
				Badge::STAFFTRACK_VISIT_STATUS_TYPE,
			);
			Container::getInstance()->getPullEventsQueue()->onBadgeChange($deal);
		}

		return $result;
	}

	/**
	 * The recycle bin is about to add the activity again: the add that follows is a restoration.
	 */
	public static function processRestorationFromRecycleBin(array $activityFields, ?array $params = null): Result
	{
		$visitId = (int)($activityFields['ASSOCIATED_ENTITY_ID'] ?? 0);
		if ($visitId > 0 && !VisitWriteScope::isActive())
		{
			self::$restoringVisits[$visitId] = true;
		}

		return new Result();
	}

	/**
	 * The activity is deleted for good: a visit not issued is deleted, an issued one stays as «activity deleted»
	 * and loses its badge (Р33, Р48). Erasing from the recycle bin deletes the visit cancelled there.
	 */
	public static function deleteAssociatedEntity($entityId, array $activity, array $options = []): Result
	{
		$result = new Result();
		$visitId = (int)$entityId;
		$activityId = (int)($activity['ID'] ?? 0);

		$isErasing = (bool)($options['IS_ERASING_FROM_RECYCLE_BIN'] ?? false);
		$isMovedToRecycleBin = (bool)($options['MOVED_TO_RECYCLE_BIN'] ?? false)
			|| isset(self::$movedToRecycleBin[$activityId])
		;
		unset(self::$movedToRecycleBin[$activityId]);

		if ($visitId <= 0 || $isMovedToRecycleBin || !static::canCallStaffTrack())
		{
			return $result;
		}

		$visit = static::visitProvider()->get($visitId);
		$isOtherActivity = $activityId > 0 && $visit !== null && $visit['activityId'] !== null
			&& $visit['activityId'] !== $activityId
		;
		if ($visit === null || $isOtherActivity)
		{
			return $result;
		}

		if ($isErasing && $visit['state'] !== self::VISIT_STATE_CANCELLED)
		{
			return $result;
		}

		$result->addErrors(static::command('DeleteVisit', self::authorId($options))->execute($visitId)->getErrors());

		if ($activityId > 0 && !$isErasing)
		{
			$dealId = self::dealIdOfBindings(self::bindingsOf($activity)) ?? (int)$visit['dealId'];
			if ($dealId > 0)
			{
				StaffTrackVisitStatus::remove(new ItemIdentifier(CCrmOwnerType::Deal, $dealId), $activityId);
			}
		}

		return $result;
	}

	/**
	 * The activity came back from the recycle bin — the cancelled visit is active again with the new activity and the
	 * deal of its bindings (Р35); an issued visit is only tied to the new activity; the visit of a closed activity
	 * stays cancelled. An activity added for a draft visit outside the module of visits is tied to it.
	 */
	public static function onAfterAdd($activityFields, ?array $params = null)
	{
		$activityId = (int)($activityFields['ID'] ?? 0);
		$visitId = (int)($activityFields['ASSOCIATED_ENTITY_ID'] ?? 0);
		if ($activityId <= 0 || $visitId <= 0 || !static::canCallStaffTrack())
		{
			return;
		}

		$authorId = self::authorId();
		if (!($params['IS_RESTORATION'] ?? false))
		{
			static::command('LinkVisitActivity', $authorId)->execute($visitId, $activityId);

			return;
		}

		unset(self::$restoringVisits[$visitId]);
		if (self::isIssuedWithoutActivity($visitId))
		{
			// An issued visit stays as it is with its driver and only gets its activity back.
			static::command('LinkVisitActivity', $authorId)->execute($visitId, $activityId);

			return;
		}

		if (($activityFields['COMPLETED'] ?? 'N') === 'Y')
		{
			// Closing the activity cancelled the visit (Р54): the closed activity does not bring it back to the dates,
			// the visit only follows the activity to its new ID so that deleting the activity deletes it.
			self::relinkCancelledVisit($visitId, $activityId, $authorId);

			return;
		}

		$restored = static::command('RestoreVisit', $authorId)->execute($visitId, $activityId);
		$dealId = self::dealIdOfBindings(self::bindingsOf($activityFields));
		if ($restored->isSuccess() && $dealId !== null)
		{
			// The deal of the activity may come back from the recycle bin under another ID.
			static::command('ChangeVisitDeal', $authorId)->execute($visitId, $dealId);
		}
	}

	/**
	 * The class of the public provider of visits; a test puts a missing class in its place.
	 */
	protected static function visitProviderClass(): string
	{
		return self::VISIT_PROVIDER_CLASS;
	}

	/**
	 * @return \Bitrix\StaffTrack\Public\Provider\Delivery\VisitProvider
	 */
	protected static function visitProvider(): object
	{
		$class = static::visitProviderClass();

		return new $class(self::authorId());
	}

	/**
	 * A public command of the module of visits for the hooks of the activity: `CancelVisit`, `RestoreVisit`,
	 * `DeleteVisit`, `ChangeVisitDeal`, `LinkVisitActivity`, `RelinkCancelledVisit`.
	 */
	protected static function command(string $name, int $authorId): object
	{
		$class = self::COMMAND_NAMESPACE . $name;

		return new $class($authorId);
	}

	/**
	 * Ties the cancelled visit to the restored activity when the activity it is tied to is gone from CRM: an activity
	 * may not take the visit of another living activity.
	 */
	private static function relinkCancelledVisit(int $visitId, int $activityId, int $authorId): void
	{
		if (!class_exists(self::COMMAND_NAMESPACE . 'RelinkCancelledVisit'))
		{
			return;
		}

		$visit = static::visitProvider()->get($visitId);
		$oldActivityId = (int)($visit['activityId'] ?? 0);
		if (
			$oldActivityId <= 0
			|| $oldActivityId === $activityId
			|| $visit['state'] !== self::VISIT_STATE_CANCELLED
			|| \CCrmActivity::GetByID($oldActivityId, false) !== false
		)
		{
			return;
		}

		static::command('RelinkCancelledVisit', $authorId)->execute($visitId, $oldActivityId, $activityId);
	}

	/**
	 * An issued visit whose activity was deleted: it waits for its activity from the recycle bin only.
	 */
	private static function isIssuedWithoutActivity(int $visitId): bool
	{
		$visit = static::visitProvider()->get($visitId);

		return $visit !== null && $visit['isIssued'] && $visit['isActivityDeleted'] && $visit['activityId'] === null;
	}

	private static function canCallStaffTrack(): bool
	{
		return !VisitWriteScope::isActive() && static::isAvailable();
	}

	private static function error(string $code): Error
	{
		$messageCode = match ($code)
		{
			self::ERROR_VISIT_NOT_AWAITING => 'CRM_ACTIVITY_PROVIDER_STAFFTRACK_VISIT_ERROR_NOT_AWAITING',
			self::ERROR_DEAL_BINDING => 'CRM_ACTIVITY_PROVIDER_STAFFTRACK_VISIT_ERROR_DEAL_BINDING',
			default => 'CRM_ACTIVITY_PROVIDER_STAFFTRACK_VISIT_ERROR_ISSUED',
		};

		return new Error((string)Loc::getMessage($messageCode), $code);
	}

	private static function authorId(array $options = []): int
	{
		$userId = (int)($options['CURRENT_USER'] ?? 0);

		return $userId > 0 ? $userId : Container::getInstance()->getContext()->getUserId();
	}

	/**
	 * @return list<array{OWNER_TYPE_ID: int, OWNER_ID: int}>
	 */
	private static function bindingsOf(array $fields): array
	{
		$bindings = [];
		if (is_array($fields['BINDINGS'] ?? null) && !empty($fields['BINDINGS']))
		{
			foreach ($fields['BINDINGS'] as $binding)
			{
				$bindings[] = [
					'OWNER_TYPE_ID' => (int)($binding['OWNER_TYPE_ID'] ?? 0),
					'OWNER_ID' => (int)($binding['OWNER_ID'] ?? 0),
				];
			}

			return $bindings;
		}

		if ((int)($fields['OWNER_TYPE_ID'] ?? 0) > 0 && (int)($fields['OWNER_ID'] ?? 0) > 0)
		{
			$bindings[] = ['OWNER_TYPE_ID' => (int)$fields['OWNER_TYPE_ID'], 'OWNER_ID' => (int)$fields['OWNER_ID']];
		}

		return $bindings;
	}

	/**
	 * @param list<array{OWNER_TYPE_ID: int, OWNER_ID: int}> $bindings
	 * @return int|null the deal of the only binding; null when it is not exactly one binding to a deal
	 */
	private static function dealIdOfBindings(array $bindings): ?int
	{
		if (count($bindings) !== 1)
		{
			return null;
		}

		$binding = reset($bindings);

		return $binding['OWNER_TYPE_ID'] === CCrmOwnerType::Deal && $binding['OWNER_ID'] > 0
			? $binding['OWNER_ID']
			: null
		;
	}

	private static function changesFieldsOfIssuedVisit(array $fields, array $previousFields): bool
	{
		foreach (self::FIELDS_OF_ISSUED_VISIT as $name)
		{
			if (array_key_exists('~' . $name, $fields))
			{
				return true;
			}

			if (!array_key_exists($name, $fields))
			{
				continue;
			}

			if ($name === 'BINDINGS')
			{
				$bindings = self::bindingKeys(self::bindingsOf($fields));
				if ($bindings !== self::bindingKeys(self::bindingsOf($previousFields)))
				{
					return true;
				}

				continue;
			}

			$isTime = in_array($name, self::TIME_FIELDS, true);
			if (self::normalize($fields[$name], $isTime) !== self::normalize($previousFields[$name] ?? null, $isTime))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * @param list<array{OWNER_TYPE_ID: int, OWNER_ID: int}> $bindings
	 * @return list<string>
	 */
	private static function bindingKeys(array $bindings): array
	{
		$keys = array_map(
			static fn (array $binding): string => $binding['OWNER_TYPE_ID'] . ':' . $binding['OWNER_ID'],
			$bindings,
		);
		sort($keys);

		return $keys;
	}

	private static function normalize(mixed $value, bool $isTime): string
	{
		if ($value instanceof DateTime)
		{
			return (string)$value->getTimestamp();
		}

		if ($isTime)
		{
			$timestamp = is_string($value) && $value !== '' ? MakeTimeStamp($value) : false;

			return $timestamp === false ? '' : (string)$timestamp;
		}

		if (is_array($value))
		{
			return serialize(self::sortKeys($value));
		}

		return trim((string)$value);
	}

	private static function sortKeys(array $value): array
	{
		ksort($value);
		foreach ($value as $key => $item)
		{
			if (is_array($item))
			{
				$value[$key] = self::sortKeys($item);
			}
			elseif ($item !== null && !is_bool($item))
			{
				$value[$key] = (string)$item;
			}
		}

		return $value;
	}
}
