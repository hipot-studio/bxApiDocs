<?php

declare(strict_types=1);

namespace Bitrix\CrmMobile\MyActivities;

use Bitrix\Crm\Activity\Provider\Bizproc\Task as BizprocTask;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Timeline\Item\Activity\Bizproc\Task as BizprocTaskItem;
use Bitrix\Main\Loader;

/**
 * Whether the user may complete an activity of the list: crm.timeline.activity.complete needs a readable main owner
 * and the complete permission on it. The checks are memoized for a page: the read check by owner, the complete check
 * by owner and provider fields, because a provider (of tasks, for instance) decides by the fields of the activity.
 * A provider that decides by SETTINGS of the activity is checked per activity, its rows need SETTINGS.
 * The owners of a page are preloaded at once ({@see canCompleteRows()}): the checks read the category and
 * the permission attributes of an owner, one by one they cost queries per owner. So are the users of the running
 * tasks of business processes: the provider reads them by task, the bizproc service keeps them read for the hit.
 */
final class ActivityCompleteAccess
{
	/** @var array<string, bool> */
	private array $readByOwner = [];
	/** @var array<string, bool> */
	private array $completeByOwnerAndProvider = [];

	/**
	 * @param \Closure(int $ownerTypeId, int $ownerId): bool $canReadOwner
	 * @param \Closure(int $ownerTypeId, int $ownerId, array $row): bool $canCompleteRow
	 * @param (\Closure(array<int, int[]>): (\Closure(): void))|null $preloadOwners preloads what the checks read
	 *     about the owners, by owner type, and returns the release of the preload
	 * @param (\Closure(int[] $taskIds): void)|null $preloadTaskUsers preloads the users of the running tasks
	 *     of business processes the complete check reads
	 */
	public function __construct(
		private readonly \Closure $canReadOwner,
		private readonly \Closure $canCompleteRow,
		private readonly ?\Closure $preloadOwners = null,
		private readonly ?\Closure $preloadTaskUsers = null,
	)
	{
	}

	public static function forPermissions(\CCrmPerms $permissions): self
	{
		$userId = (int)$permissions->GetUserID();

		return new self(
			static fn(int $ownerTypeId, int $ownerId): bool => (bool)\CCrmActivity::CheckReadPermission(
				$ownerTypeId,
				$ownerId,
				$permissions,
			),
			static fn(int $ownerTypeId, int $ownerId, array $row): bool => (bool)\CCrmActivity::CheckCompletePermission(
				$ownerTypeId,
				$ownerId,
				$permissions,
				['FIELDS' => $row],
			),
			static fn(array $ownerIdsByType): \Closure => self::preloadOwners($userId, $ownerIdsByType),
			static function (array $taskIds): void {
				if (Loader::includeModule('bizproc'))
				{
					// The service keeps the users read by task: the provider takes them from there
					\CBPTaskService::getTaskUsers($taskIds);
				}
			},
		);
	}

	/**
	 * The categories and the permission attributes of the owners, one query per owner type for each.
	 * The categories are released after the page: a later check reads them anew.
	 *
	 * @param array<int, int[]> $ownerIdsByType
	 * @return \Closure(): void
	 */
	private static function preloadOwners(int $userId, array $ownerIdsByType): \Closure
	{
		$container = Container::getInstance();
		$itemPermissions = $container->getUserPermissions($userId)->item();
		$preloadedFactories = [];
		foreach ($ownerIdsByType as $ownerTypeId => $ownerIds)
		{
			$factory = $container->getFactory($ownerTypeId);
			if ($factory !== null)
			{
				$factory->preloadItemCategoryIds($ownerIds);
				$preloadedFactories[] = [$factory, $ownerIds];
			}
			$itemPermissions->preloadPermissionAttributes($ownerTypeId, $ownerIds);
		}

		return static function () use ($preloadedFactories): void {
			foreach ($preloadedFactories as [$factory, $ownerIds])
			{
				$factory->releasePreloadedItemCategoryIds($ownerIds);
			}
		};
	}

	/**
	 * Whether the provider of the row decides by SETTINGS: a task of a business process may not be completed
	 * while it waits for the responsible.
	 */
	public static function needsSettings(array $row): bool
	{
		return (string)($row['PROVIDER_ID'] ?? '') === BizprocTask::getId();
	}

	/**
	 * {@see canComplete()} for the rows of a page, with their owners preloaded at once.
	 *
	 * @param array[] $rows rows as {@see canComplete()} takes them
	 * @return array<array-key, bool> by the keys of the rows
	 */
	public function canCompleteRows(array $rows): array
	{
		$release = $this->preloadOwnersOf($rows);
		try
		{
			$this->preloadTaskUsersOf($rows);
			$result = [];
			foreach ($rows as $key => $row)
			{
				$result[$key] = $this->canComplete($row);
			}

			return $result;
		}
		finally
		{
			$release();
		}
	}

	/**
	 * Owners checked before are not preloaded: their read check is memoized.
	 *
	 * @return \Closure(): void the release of the preload
	 */
	private function preloadOwnersOf(array $rows): \Closure
	{
		$ownerIdsByType = [];
		foreach ($rows as $row)
		{
			$ownerTypeId = (int)($row['OWNER_TYPE_ID'] ?? 0);
			$ownerId = (int)($row['OWNER_ID'] ?? 0);
			if ($ownerTypeId > 0 && $ownerId > 0 && !isset($this->readByOwner[$ownerTypeId . ':' . $ownerId]))
			{
				$ownerIdsByType[$ownerTypeId][$ownerId] = $ownerId;
			}
		}
		if ($this->preloadOwners === null || $ownerIdsByType === [])
		{
			return static function (): void {};
		}

		return ($this->preloadOwners)(array_map(array_values(...), $ownerIdsByType));
	}

	/**
	 * The users of the running tasks of business processes, as {@see BizprocTask::checkCompletePermission()} reads
	 * them.
	 */
	private function preloadTaskUsersOf(array $rows): void
	{
		if ($this->preloadTaskUsers === null)
		{
			return;
		}

		$taskIds = [];
		foreach ($rows as $row)
		{
			$settings = self::needsSettings($row) && is_array($row['SETTINGS'] ?? null) ? $row['SETTINGS'] : [];
			$taskId = (int)($settings['TASK_ID'] ?? 0);
			if ($taskId > 0 && ($settings['STATUS'] ?? null) === BizprocTaskItem::TASK_STATUS_RUNNING)
			{
				$taskIds[$taskId] = $taskId;
			}
		}
		if ($taskIds !== [])
		{
			($this->preloadTaskUsers)(array_values($taskIds));
		}
	}

	/**
	 * @param array $row row of CCrmActivity with OWNER_TYPE_ID, OWNER_ID, TYPE_ID, PROVIDER_ID, ASSOCIATED_ENTITY_ID,
	 *     RESPONSIBLE_ID, COMPLETED and SETTINGS when {@see needsSettings()}
	 */
	public function canComplete(array $row): bool
	{
		$ownerTypeId = (int)($row['OWNER_TYPE_ID'] ?? 0);
		$ownerId = (int)($row['OWNER_ID'] ?? 0);
		if ($ownerTypeId <= 0 || $ownerId <= 0)
		{
			return false;
		}

		$ownerKey = $ownerTypeId . ':' . $ownerId;
		$this->readByOwner[$ownerKey] ??= ($this->canReadOwner)($ownerTypeId, $ownerId);
		if (!$this->readByOwner[$ownerKey])
		{
			return false;
		}

		$completeKey = $ownerKey
			. ':' . (string)($row['PROVIDER_ID'] ?? '')
			. ':' . (int)($row['ASSOCIATED_ENTITY_ID'] ?? 0)
		;
		if (self::needsSettings($row))
		{
			$completeKey .= ':' . (int)($row['ID'] ?? 0);
		}
		$this->completeByOwnerAndProvider[$completeKey] ??= ($this->canCompleteRow)($ownerTypeId, $ownerId, $row);

		return $this->completeByOwnerAndProvider[$completeKey];
	}
}
