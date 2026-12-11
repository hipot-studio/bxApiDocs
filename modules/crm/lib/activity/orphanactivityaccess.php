<?php

namespace Bitrix\Crm\Activity;

use Bitrix\Crm\ActivityBindingTable;
use Bitrix\Crm\Activity\Provider\Tasks\Task;
use Bitrix\Crm\Service\Container;
use Bitrix\Main\InvalidOperationException;
use CCrmActivity;
use CCrmActivityType;
use CCrmPerms;

/**
 * An orphan is an activity whose owner or a binding points to a CRM item that does not exist any more, while
 * the deferred cleaning of that item has not run yet. Permission checks by the owner alone fail for it,
 * so its actions are checked by all bindings, as the server actions do.
 */
final class OrphanActivityAccess
{
	/** @var array<int, array[]> Bindings of the last loaded candidates by activity id, as GetBindings() has them. */
	private array $bindingsByActivity = [];

	public function __construct(
		private readonly CCrmPerms $userPermissions,
		private readonly int $userId,
	)
	{
	}

	/**
	 * @param array[] $activities Raw rows with ID, TYPE_ID, OWNER_TYPE_ID, OWNER_ID and optionally PROVIDER_ID.
	 * @return array<int, array> Fields of the orphans among them, as CCrmActivity::GetByID($id, false) returns.
	 */
	public function loadOrphans(array $activities): array
	{
		$this->bindingsByActivity = [];
		$referencesByActivity = [];
		foreach ($activities as $activity)
		{
			if (self::isCandidate($activity))
			{
				$activityId = (int)$activity['ID'];
				$referencesByActivity[$activityId][] = [
					(int)$activity['OWNER_TYPE_ID'],
					(int)$activity['OWNER_ID'],
				];
				$this->bindingsByActivity[$activityId] = [];
			}
		}
		if (empty($referencesByActivity))
		{
			return [];
		}

		$bindings = ActivityBindingTable::getList([
			'select' => ['ID', 'ACTIVITY_ID', 'OWNER_TYPE_ID', 'OWNER_ID'],
			'filter' => ['@ACTIVITY_ID' => array_keys($referencesByActivity)],
		]);
		while ($binding = $bindings->fetch())
		{
			$activityId = (int)$binding['ACTIVITY_ID'];
			$referencesByActivity[$activityId][] = [
				(int)$binding['OWNER_TYPE_ID'],
				(int)$binding['OWNER_ID'],
			];
			$this->bindingsByActivity[$activityId][] = [
				'ID' => $binding['ID'],
				'OWNER_TYPE_ID' => $binding['OWNER_TYPE_ID'],
				'OWNER_ID' => $binding['OWNER_ID'],
			];
		}

		$missingItems = $this->findMissingItems($referencesByActivity);
		$danglingActivityIds = [];
		foreach ($referencesByActivity as $activityId => $references)
		{
			foreach ($references as [$entityTypeId, $entityId])
			{
				if (isset($missingItems[$entityTypeId][$entityId]))
				{
					$danglingActivityIds[] = $activityId;
					break;
				}
			}
		}
		if (empty($danglingActivityIds))
		{
			return [];
		}

		$orphans = [];
		$dbResult = CCrmActivity::GetList([], ['@ID' => $danglingActivityIds, 'CHECK_PERMISSIONS' => 'N']);
		while ($fields = $dbResult->Fetch())
		{
			if (self::isCandidate($fields))
			{
				$orphans[(int)$fields['ID']] = $fields;
			}
		}

		return $orphans;
	}

	/**
	 * @return array{CAN_COMPLETE: bool, CAN_EDIT: bool, CAN_DELETE: bool}
	 */
	public function getFlags(array $orphanFields): array
	{
		$bindings = $this->getLoadedBindings($orphanFields);
		$canUpdateOwner = (bool)CCrmActivity::CheckUpdatePermission(
			(int)$orphanFields['OWNER_TYPE_ID'],
			(int)$orphanFields['OWNER_ID'],
			$this->userPermissions,
		);

		return [
			'CAN_COMPLETE' => $this->canComplete($orphanFields),
			'CAN_EDIT' => CCrmActivity::CheckItemUpdatePermission($orphanFields, $this->userPermissions, $bindings)
				&& $canUpdateOwner,
			'CAN_DELETE' => CCrmActivity::CheckItemDeletePermission($orphanFields, $this->userPermissions, $bindings)
				&& $canUpdateOwner
				&& !CallDeletionRestriction::isDeletionRestricted(
					(int)$orphanFields['ID'],
					$orphanFields,
					$this->userId,
					$bindings,
				),
		];
	}

	public function canComplete(array $orphanFields): bool
	{
		return (bool)CCrmActivity::CheckItemCompletePermission(
			$orphanFields,
			$this->userPermissions,
			$this->getLoadedBindings($orphanFields),
		);
	}

	/**
	 * @return array[]|null Bindings read by the last loadOrphans() call; null if the activity was not among them.
	 */
	private function getLoadedBindings(array $orphanFields): ?array
	{
		return $this->bindingsByActivity[(int)($orphanFields['ID'] ?? 0)] ?? null;
	}

	private static function isCandidate(array $activity): bool
	{
		if (
			(int)($activity['OWNER_TYPE_ID'] ?? 0) <= 0
			|| (int)($activity['OWNER_ID'] ?? 0) <= 0
			|| (int)($activity['TYPE_ID'] ?? 0) === CCrmActivityType::Task
		)
		{
			return false;
		}

		// Without the provider in the row it is checked later, on the full fields.
		if (!array_key_exists('PROVIDER_ID', $activity))
		{
			return true;
		}

		if ((string)$activity['PROVIDER_ID'] === Task::getId())
		{
			return false;
		}

		$provider = CCrmActivity::GetActivityProvider($activity);

		return $provider !== null && $provider::checkOwner() === true;
	}

	/**
	 * Items in the recycle bin are not found by their factories and count as missing.
	 * Items of types without a factory or whose factory does not work with items count as existing.
	 *
	 * @param array<int, array<int, array{0: int, 1: int}>> $referencesByActivity
	 * @return array<int, array<int, true>> Missing item ids by entity type id.
	 */
	private function findMissingItems(array $referencesByActivity): array
	{
		$idsByType = [];
		foreach ($referencesByActivity as $references)
		{
			foreach ($references as [$entityTypeId, $entityId])
			{
				if ($entityTypeId > 0 && $entityId > 0)
				{
					$idsByType[$entityTypeId][$entityId] = true;
				}
			}
		}

		$missing = [];
		foreach ($idsByType as $entityTypeId => $ids)
		{
			$factory = Container::getInstance()->getFactory($entityTypeId);
			if ($factory === null)
			{
				continue;
			}

			try
			{
				$items = $factory->getItems([
					'select' => ['ID'],
					'filter' => ['@ID' => array_keys($ids)],
				]);
			}
			catch (InvalidOperationException)
			{
				continue;
			}

			foreach ($items as $item)
			{
				unset($ids[$item->getId()]);
			}

			if (!empty($ids))
			{
				$missing[$entityTypeId] = $ids;
			}
		}

		return $missing;
	}
}
