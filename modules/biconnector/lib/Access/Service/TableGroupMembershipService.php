<?php

namespace Bitrix\BIConnector\Access\Service;

use Bitrix\BIConnector\Access\TableGroup\SystemTableGroupMap;
use Bitrix\BIConnector\Access\TableGroup\TableGroupBindingTable;
use Bitrix\BIConnector\Access\TableGroup\TableGroupMembership;
use Bitrix\BIConnector\Access\TableGroup\TableGroupTable;

/**
 * The only read point of the table group membership.
 *
 * The tables of a group come in the order of the group - SORT of the binding, then its ID - and a union of
 * groups follows the order of the groups themselves - SORT of the group, then its ID. Every consumer shows
 * that order as it is and sorts nothing on top of it.
 *
 * The snapshot is built once per request and kept in a static field; the binding rows behind it
 * are read through the query cache of the data layer. Both layers are dropped by clearCache().
 */
final class TableGroupMembershipService
{
	private const CACHE_TTL = 3600;

	private static ?TableGroupMembership $membership = null;

	private static ?int $userTablesGroupId = null;

	/** @var array<int, int> Position of the group in the list of groups by its id. */
	private static array $groupPositions = [];

	/**
	 * Returns the union of the table codes of the given groups.
	 *
	 * Every group is answered by its binding rows, the user tables one included: the catalog takes no
	 * part in this path at all.
	 *
	 * The groups are united in their own order whatever order they are passed in, and a table held by
	 * several of them stays where the first of those groups puts it.
	 *
	 * @param int[] $groupIds
	 *
	 * @return string[]
	 */
	public static function getTableCodesByGroupIds(array $groupIds): array
	{
		$groupIds = array_map('intval', $groupIds);
		$positions = self::getGroupPositions();
		usort(
			$groupIds,
			static fn(int $left, int $right): int =>
				($positions[$left] ?? PHP_INT_MAX) <=> ($positions[$right] ?? PHP_INT_MAX),
		);

		$tableCodes = [];
		foreach ($groupIds as $groupId)
		{
			foreach (self::getTableCodesByGroupId($groupId) as $tableCode)
			{
				$tableCodes[$tableCode] = $tableCode;
			}
		}

		return array_values($tableCodes);
	}

	/**
	 * Returns the table codes of the group in the order of the group.
	 *
	 * An unknown or non-positive group id gives an empty list, not an exception: the id comes from
	 * the permission matrix and may outlive the group itself.
	 *
	 * @param int $groupId
	 *
	 * @return string[]
	 */
	public static function getTableCodesByGroupId(int $groupId): array
	{
		if ($groupId <= 0)
		{
			return [];
		}

		return self::getMembership()->getTableCodesByGroupId($groupId);
	}

	/**
	 * Returns the groups the table code belongs to.
	 *
	 * A code without binding rows belongs to no group at all - there is no remainder rule behind
	 * this answer any more, so the empty list means exactly what it says: no row of the permission
	 * matrix grants access to that table. Keeping that set empty is the work of
	 * TableGroupBindingInstaller and of the agent that repeats it.
	 *
	 * @param string $tableCode
	 *
	 * @return int[]
	 */
	public static function getGroupIdsByTableCode(string $tableCode): array
	{
		if ($tableCode === '')
		{
			return [];
		}

		return self::getMembership()->getGroupIdsByTableCode($tableCode);
	}

	/**
	 * @return int|null Id of the user tables group, null while the access subsystem is not installed.
	 */
	public static function getUserTablesGroupId(): ?int
	{
		self::getMembership();

		return self::$userTablesGroupId;
	}

	/**
	 * Drops both cache layers at once: the static snapshot and the query cache of the entities.
	 *
	 * @return void
	 */
	public static function clearCache(): void
	{
		self::$membership = null;
		self::$userTablesGroupId = null;
		self::$groupPositions = [];

		TableGroupBindingTable::cleanCache();
		TableGroupTable::cleanCache();
	}

	private static function getMembership(): TableGroupMembership
	{
		if (self::$membership === null)
		{
			self::$membership = self::loadMembership();
		}

		return self::$membership;
	}

	/**
	 * @return array<int, int>
	 */
	private static function getGroupPositions(): array
	{
		self::getMembership();

		return self::$groupPositions;
	}

	private static function loadMembership(): TableGroupMembership
	{
		$groups = TableGroupTable::getList([
			'select' => ['ID', 'CODE', 'TYPE'],
			'order' => ['SORT' => 'ASC', 'ID' => 'ASC'],
			'cache' => ['ttl' => self::CACHE_TTL],
		])->fetchAll();

		self::$userTablesGroupId = null;
		self::$groupPositions = [];
		foreach ($groups as $position => $group)
		{
			$groupId = (int)$group['ID'];
			self::$groupPositions[$groupId] = $position;

			$isUserTablesGroup =
				$group['TYPE'] === TableGroupTable::GROUP_TYPE_SYSTEM
				&& $group['CODE'] === SystemTableGroupMap::getUserTablesGroupCode()
			;
			if ($isUserTablesGroup && self::$userTablesGroupId === null)
			{
				self::$userTablesGroupId = $groupId;
			}
		}

		$rows = TableGroupBindingTable::getList([
			'select' => ['GROUP_ID', 'TABLE_CODE'],
			'order' => ['SORT' => 'ASC', 'ID' => 'ASC'],
			'cache' => ['ttl' => self::CACHE_TTL],
		])->fetchAll();

		return new TableGroupMembership($rows);
	}
}
