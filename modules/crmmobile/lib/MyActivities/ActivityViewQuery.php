<?php

declare(strict_types=1);

namespace Bitrix\CrmMobile\MyActivities;

use Bitrix\Crm\Activity\Provider\Email;
use Bitrix\Crm\Service\Container;
use Bitrix\Mobile\Provider\UserRepository;

/**
 * One activity for the read only view of "My activities".
 */
final class ActivityViewQuery
{
	/** @var \Closure(int $activityId): bool */
	private \Closure $canRead;
	/** @var \Closure(array $activity): bool */
	private \Closure $canComplete;
	/** @var \Closure(int $activityId): ?array */
	private \Closure $reader;
	/** @var \Closure(int $userId): ?array{id: int, name: string, avatarUrl: string} */
	private \Closure $responsibleLoader;
	private ListItemMapper $mapper;
	private ActivityFiles $files;
	/** @var \Closure(int $activityId): bool */
	private \Closure $isVisibleInList;
	/** @var \Closure(array $activity): array */
	private \Closure $mailBodyRestorer;

	/**
	 * Read access defaults to the facade of crm (Container::getUserPermissions()->activity()) together with
	 * the permission SQL of the list, so the view does not show an activity the list hides.
	 * Completion is checked by the main owner, the same way crm.timeline.activity.complete does it.
	 */
	public function __construct(
		int $userId,
		?\Closure $canRead = null,
		?\Closure $canComplete = null,
		?\Closure $reader = null,
		?\Closure $responsibleLoader = null,
		?ListItemMapper $mapper = null,
		?ActivityFiles $files = null,
		?\Closure $isVisibleInList = null,
		?\Closure $mailBodyRestorer = null,
	)
	{
		$this->canRead = $canRead
			?? static fn(int $id): bool => self::getActivityPermissions($userId)->canRead($id);
		$this->canComplete = $canComplete
			?? static fn(array $activity): bool => self::canCompleteByOwner($userId, $activity);
		$this->reader = $reader ?? self::readActivity(...);
		$this->responsibleLoader = $responsibleLoader ?? self::loadResponsible(...);
		$this->mapper = $mapper ?? new ListItemMapper();
		$this->files = $files ?? new ActivityFiles($userId);
		$this->isVisibleInList = $isVisibleInList
			?? static fn(int $id): bool => self::isVisibleWithPermissionSql($userId, $id);
		$this->mailBodyRestorer = $mailBodyRestorer ?? self::restoreMailBody(...);
	}

	/**
	 * @return ActivityView|null null when the activity is absent or the user cannot read it
	 */
	public function execute(int $activityId): ?ActivityView
	{
		if (
			$activityId <= 0
			|| !($this->canRead)($activityId)
			|| !($this->isVisibleInList)($activityId)
		)
		{
			return null;
		}

		$row = ($this->reader)($activityId);
		if (!is_array($row))
		{
			return null;
		}
		$row = ($this->mailBodyRestorer)($row);

		$item = $this->mapper->map([$row])[0];
		$responsibleId = (int)($row['RESPONSIBLE_ID'] ?? 0);

		return new ActivityView(
			item: $item,
			startTime: ListItemMapper::toTimestamp($row['START_TIME'] ?? null),
			endTime: ListItemMapper::toTimestamp($row['END_TIME'] ?? null),
			location: (string)($row['LOCATION'] ?? ''),
			description: DescriptionText::toPlain(
				(string)($row['DESCRIPTION'] ?? ''),
				(int)($row['DESCRIPTION_TYPE'] ?? \CCrmContentType::PlainText),
			),
			responsible: $responsibleId > 0 ? ($this->responsibleLoader)($responsibleId) : null,
			canComplete: ($this->canComplete)($row),
			files: $this->files->get($row),
		);
	}

	private static function getActivityPermissions(int $userId): \Bitrix\Crm\Service\UserPermissions\Activity
	{
		return Container::getInstance()->getUserPermissions($userId)->activity();
	}

	/**
	 * The same permission SQL as ActivityListQuery uses, narrowed to one id.
	 */
	private static function isVisibleWithPermissionSql(int $userId, int $activityId): bool
	{
		$result = \CCrmActivity::GetList(
			[],
			['=ID' => $activityId, 'CHECK_PERMISSIONS' => 'Y'],
			false,
			['nTopCount' => 1],
			['ID'],
			['PERMS' => Container::getInstance()->getUserPermissions($userId)->getCrmPermissions()],
		);

		return $result instanceof \CAllDBResult && is_array($result->Fetch());
	}

	/**
	 * crm.timeline.activity.complete needs a readable owner and the complete permission on it.
	 */
	private static function canCompleteByOwner(int $userId, array $activity): bool
	{
		$ownerTypeId = (int)($activity['OWNER_TYPE_ID'] ?? 0);
		$ownerId = (int)($activity['OWNER_ID'] ?? 0);
		if ($ownerTypeId <= 0 || $ownerId <= 0)
		{
			return false;
		}

		$permissions = Container::getInstance()->getUserPermissions($userId)->getCrmPermissions();

		return
			\CCrmActivity::CheckReadPermission($ownerTypeId, $ownerId, $permissions)
			&& \CCrmActivity::CheckCompletePermission($ownerTypeId, $ownerId, $permissions, ['FIELDS' => $activity])
		;
	}

	/**
	 * Read access is checked before, so the row is read without the permission SQL.
	 */
	private static function readActivity(int $activityId): ?array
	{
		$row = \CCrmActivity::GetByID($activityId, false);

		return is_array($row) ? $row : null;
	}

	/**
	 * A compressed mail keeps only a preview in DESCRIPTION, its body is stored apart.
	 */
	private static function restoreMailBody(array $activity): array
	{
		Email::uncompressActivityDescription($activity);

		return $activity;
	}

	private static function loadResponsible(int $userId): ?array
	{
		$user = UserRepository::getByIds([$userId])[0] ?? null;
		if ($user === null)
		{
			return null;
		}

		return [
			'id' => $user->id,
			'name' => (string)$user->fullName,
			'avatarUrl' => (string)$user->avatarSize100,
		];
	}
}
