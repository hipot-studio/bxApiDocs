<?php

namespace Bitrix\BIConnector\Access\Rule;

use Bitrix\BIConnector\Access\ActionDictionary;
use Bitrix\BIConnector\Access\Model\TableAccessItem;
use Bitrix\BIConnector\Access\Model\UserAccessItem;
use Bitrix\BIConnector\Access\Permission\PermissionDictionary;
use Bitrix\BIConnector\Access\Rls\RlsAccess;
use Bitrix\BIConnector\Access\Rls\RlsConditionResolver;
use Bitrix\BIConnector\Access\Rls\RlsLinkSource;
use Bitrix\BIConnector\Access\Service\TableGroupMembershipService;
use Bitrix\BIConnector\Access\TableGroup\TableGroupTable;
use Bitrix\BIConnector\Configuration\Feature;
use Bitrix\BIConnector\Internal\Services\TableLink\TableLinkGraph;
use Bitrix\Main\Access\AccessibleItem;

class TableRule extends AbstractVariableRule
{
	/** @var array<string, array{codes: string[], index: array<string, true>}> */
	private static array $allowedTableCodes = [];

	protected static function loadAllGroupIds(): array
	{
		$groups = TableGroupTable::getList([
			'select' => ['ID'],
			'cache' => ['ttl' => 3600],
		]);

		return array_column($groups->fetchAll(), 'ID');
	}

	protected static function getGroupPermissionId(int $groupId): string
	{
		return PermissionDictionary::getTableGroupPermissionId($groupId);
	}

	protected static function getGroupCacheKey(): string
	{
		return self::class;
	}

	/**
	 * A question about a single table is answered by the list of allowed tables. That list already lets
	 * the administrator through to every table with a group, so the early pass of the base rule is not
	 * taken here: it would open a table without groups as well.
	 *
	 * @param AccessibleItem|null $item
	 * @param null $params
	 *
	 * @return bool
	 */
	public function execute(?AccessibleItem $item = null, $params = null): bool
	{
		if ($item === null)
		{
			return parent::execute($item, $params);
		}

		if (empty($params['action']))
		{
			return false;
		}

		$permissionId = $this->getPermissionId($params['action']);
		if (empty($permissionId))
		{
			return false;
		}

		$params['item'] = $item;
		$params['value'] = $item->getId();
		$params['permissionId'] = $permissionId;

		return $this->check($params);
	}

	/**
	 * Without an item the axis answers by groups: whether any group is allowed. A table is answered by its
	 * code; any other item is refused, the group answer being wider than the question.
	 *
	 * @param array $params
	 *
	 * @return bool
	 */
	public function check(array $params): bool
	{
		$item = $params['item'] ?? null;
		if ($item instanceof TableAccessItem)
		{
			$tableCode = $item->getCode();

			return $tableCode !== '' && isset($this->getAllowedTableCodesEntry($params)['index'][$tableCode]);
		}

		if ($item !== null)
		{
			return false;
		}

		return parent::check($params);
	}

	/**
	 * The operations of every role are a set of their own: the export of one role is not completed by
	 * the view of another, as in the answer by table codes.
	 *
	 * @param int $groupId
	 *
	 * @return int[][]
	 */
	protected function getGroupActionSets(int $groupId): array
	{
		if (!$this->user instanceof UserAccessItem)
		{
			return parent::getGroupActionSets($groupId);
		}

		if ($this->user->isAdmin())
		{
			return [[PermissionDictionary::VALUE_VARIATION_ALL]];
		}

		// no split means no table right in any role, and then the united map has none of them either
		$rightsByRole = $this->user->getTableRightsByRole();
		if (empty($rightsByRole))
		{
			return parent::getGroupActionSets($groupId);
		}

		$sets = [];
		foreach ($rightsByRole as $roleRights)
		{
			if (!empty($roleRights['groups'][$groupId]))
			{
				$sets[] = $roleRights['groups'][$groupId];
			}
		}

		return $sets;
	}

	/**
	 * Export of a group is granted only together with its view: the export alone would hand out
	 * the data of tables the role is not allowed to see.
	 *
	 * @param int $actionPermissionCode
	 * @param array $groupActions
	 *
	 * @return bool
	 */
	protected static function isActionAllowedInGroup(int $actionPermissionCode, array $groupActions): bool
	{
		if (!parent::isActionAllowedInGroup($actionPermissionCode, $groupActions))
		{
			return false;
		}

		return
			$actionPermissionCode !== PermissionDictionary::BIC_TABLE_EXPORT
			|| parent::isActionAllowedInGroup(PermissionDictionary::BIC_TABLE_VIEW, $groupActions)
		;
	}

	/**
	 * Codes of the tables allowed for the operation of the action.
	 *
	 * A cell of a role replaces the group rights of that role for its table: "nothing" or a broken cell
	 * closes the table, a cell with view opens it even in a group the role has no right to. The answers
	 * of the roles are united. A table without groups is closed to everybody.
	 *
	 * @param array $params
	 *
	 * @return string[]
	 */
	public function getPermissionAllowedTableCodes(array $params): array
	{
		return $this->getAllowedTableCodesEntry($params)['codes'];
	}

	/**
	 * Access of the user to the rows of the tables. Never throws: a failure is answered per table.
	 *
	 * @param string[] $tableCodes
	 *
	 * @return array<string, RlsAccess> By table code, repeated codes collapsed.
	 */
	public function getRlsAccess(array $tableCodes): array
	{
		$result = [];
		foreach ($tableCodes as $tableCode)
		{
			$result[(string)$tableCode] = null;
		}

		try
		{
			if (!Feature::isTablePermissionsEnabled())
			{
				return array_map(static fn(): RlsAccess => RlsAccess::unrestricted(), $result);
			}

			$viewable = $this->getAllowedTableCodesByOperation(PermissionDictionary::BIC_TABLE_VIEW)['index'];
			$isUnrestricted = !Feature::isRowRulesEnabled() || $this->isAbleToSkipChecking();
			$viewRoleRuleIds = [];
			foreach ($result as $tableCode => $access)
			{
				$tableCode = (string)$tableCode;
				if (!isset($viewable[$tableCode]))
				{
					$result[$tableCode] = RlsAccess::noAccess();
				}
				elseif ($isUnrestricted)
				{
					$result[$tableCode] = RlsAccess::unrestricted();
				}
				else
				{
					$viewRoleRuleIds[$tableCode] = $this->getViewRoleRuleIds($tableCode);
				}
			}

			if ($viewRoleRuleIds !== [])
			{
				$links = null;
				$parentViewRoleRuleIds = [];
				if (Feature::isTableLinksEnabled())
				{
					$links = $this->createRlsLinkSource();
					$parentViewRoleRuleIds = $this->getParentViewRoleRuleIds($links, $viewRoleRuleIds);
				}

				$result = array_replace(
					$result,
					$this->createRlsConditionResolver()->resolve($viewRoleRuleIds, $links, $parentViewRoleRuleIds),
				);
			}
		}
		catch (\Throwable $exception)
		{
			// the tables left without an answer fail below
			foreach ($result as $tableCode => $access)
			{
				if ($access === null)
				{
					RlsConditionResolver::logFailure($tableCode, RlsAccess::ERROR_EVAL_FAILED, $exception);
				}
			}
		}

		foreach ($result as $tableCode => $access)
		{
			$result[$tableCode] = $access ?? RlsAccess::failed(RlsAccess::ERROR_EVAL_FAILED);
		}

		return $result;
	}

	protected function createRlsConditionResolver(): RlsConditionResolver
	{
		return new RlsConditionResolver($this->user->getUserId());
	}

	protected function createRlsLinkSource(): RlsLinkSource
	{
		return new RlsLinkSource();
	}

	/**
	 * Links of the cells of the roles that view the tables of the chains above the linked tables, by table code.
	 * A chain is followed no further than one step past the deepest one the graph allows and stops at a table
	 * it has passed: saved links may still hold a cycle or a longer chain, which the resolver refuses.
	 *
	 * @param RlsLinkSource $links
	 * @param array<string, array<int, int[]>> $viewRoleRuleIds
	 *
	 * @return array<string, array<int, int[]>>
	 */
	private function getParentViewRoleRuleIds(RlsLinkSource $links, array $viewRoleRuleIds): array
	{
		$result = [];
		foreach ($viewRoleRuleIds as $tableCode => $roleRuleIds)
		{
			if ($roleRuleIds === [])
			{
				continue;
			}

			$visited = [(string)$tableCode => true];
			$current = (string)$tableCode;
			for ($step = 0; $step <= TableLinkGraph::MAX_DEPTH; $step++)
			{
				$parentTableCode = $links->findLink($current)?->getParentTableCode();
				if ($parentTableCode === null || isset($visited[$parentTableCode]))
				{
					break;
				}

				$visited[$parentTableCode] = true;
				$result[$parentTableCode] ??= $this->getViewRoleRuleIds($parentTableCode);
				$current = $parentTableCode;
			}
		}

		return $result;
	}

	/**
	 * @param array $params
	 *
	 * @return array{codes: string[], index: array<string, true>}
	 */
	private function getAllowedTableCodesEntry(array $params): array
	{
		$permissionCode = static::getPermissionCode($params);
		if ($permissionCode === null)
		{
			return ['codes' => [], 'index' => []];
		}

		return $this->getAllowedTableCodesByOperation((int)$permissionCode);
	}

	/**
	 * @param int $operation
	 *
	 * @return array{codes: string[], index: array<string, true>}
	 */
	private function getAllowedTableCodesByOperation(int $operation): array
	{
		$cacheKey = static::class . '_' . $this->user->getUserId() . '_' . $operation;
		if (array_key_exists($cacheKey, self::$allowedTableCodes))
		{
			return self::$allowedTableCodes[$cacheKey];
		}

		$tableCodes = $this->isAbleToSkipChecking()
			? TableGroupMembershipService::getTableCodesByGroupIds(static::getAllGroups())
			: $this->collectRoleTableCodes($operation)
		;

		$index = [];
		foreach ($tableCodes as $tableCode)
		{
			$index[(string)$tableCode] = true;
		}

		self::$allowedTableCodes[$cacheKey] = [
			'codes' => array_map('strval', array_keys($index)),
			'index' => $index,
		];

		return self::$allowedTableCodes[$cacheKey];
	}

	/**
	 * @param int $operation
	 *
	 * @return string[]
	 */
	private function collectRoleTableCodes(int $operation): array
	{
		$existingGroupIds = $this->getExistingGroupIds();

		$tableCodes = [];
		foreach ($this->user->getTableRightsByRole() as $roleRights)
		{
			$candidateGroupIds = [];
			foreach ($roleRights['groups'] as $groupId => $values)
			{
				if (self::isGroupGranting((int)$groupId, $values, $operation, $existingGroupIds))
				{
					$candidateGroupIds[] = $groupId;
				}
			}

			$candidateCodes = array_merge(
				array_map('strval', array_keys($roleRights['cells'])),
				TableGroupMembershipService::getTableCodesByGroupIds($candidateGroupIds),
			);
			foreach ($candidateCodes as $tableCode)
			{
				$tableCode = (string)$tableCode;
				if (
					!isset($tableCodes[$tableCode])
					&& self::isTableAllowedForRole($roleRights, $tableCode, $operation, $existingGroupIds)
				)
				{
					$tableCodes[$tableCode] = $tableCode;
				}
			}
		}

		return array_values($tableCodes);
	}

	/**
	 * Links of the cells to row rules of every role that may view the table, one list per such role.
	 * A role that views the table without links gives an empty list; links are given as stored, a link to a
	 * missing rule included. The administrator is not special here: the caller decides about him.
	 *
	 * @param string $tableCode
	 *
	 * @return array<int, int[]> By role.
	 */
	private function getViewRoleRuleIds(string $tableCode): array
	{
		if ($tableCode === '')
		{
			return [];
		}

		$existingGroupIds = $this->getExistingGroupIds();

		$result = [];
		foreach ($this->user->getTableRightsByRole() as $roleId => $roleRights)
		{
			if (self::isTableAllowedForRole(
				$roleRights,
				$tableCode,
				PermissionDictionary::BIC_TABLE_VIEW,
				$existingGroupIds,
			))
			{
				$result[(int)$roleId] = $roleRights['rules'][$tableCode] ?? [];
			}
		}

		return $result;
	}

	/**
	 * @return array<int, true>
	 */
	private function getExistingGroupIds(): array
	{
		$existingGroupIds = [];
		foreach (static::getAllGroups() as $groupId)
		{
			$existingGroupIds[(int)$groupId] = true;
		}

		return $existingGroupIds;
	}

	/**
	 * Whether one role may do the operation with the table. A cell of the role decides alone and never falls back
	 * to the groups; without a cell the existing groups of the table decide. A table without groups is closed.
	 *
	 * @param array{groups: array<int, int[]>, cells: array<string, int[]>} $roleRights
	 * @param string $tableCode
	 * @param int $operation
	 * @param array<int, true> $existingGroupIds
	 *
	 * @return bool
	 */
	private static function isTableAllowedForRole(
		array $roleRights,
		string $tableCode,
		int $operation,
		array $existingGroupIds,
	): bool
	{
		return self::isAllowedForRoleByGroups(
			$roleRights,
			$tableCode,
			TableGroupMembershipService::getGroupIdsByTableCode($tableCode),
			$operation,
			$existingGroupIds,
		);
	}

	/**
	 * The decision of isTableAllowedForRole on the data the caller has read itself: no cache is asked. A reader
	 * inside a transaction passes the bindings and the groups it has just read by a query.
	 *
	 * @param array{groups: array<int, int[]>, cells: array<string, int[]>} $roleRights
	 * @param string $tableCode
	 * @param int[] $tableGroupIds Groups the table is bound to.
	 * @param int $operation
	 * @param array<int, true> $existingGroupIds
	 *
	 * @return bool
	 */
	public static function isAllowedForRoleByGroups(
		array $roleRights,
		string $tableCode,
		array $tableGroupIds,
		int $operation,
		array $existingGroupIds,
	): bool
	{
		if (empty($tableGroupIds))
		{
			return false;
		}

		if (array_key_exists($tableCode, $roleRights['cells']))
		{
			return self::isCellGranting($roleRights['cells'][$tableCode], $operation);
		}

		foreach ($tableGroupIds as $groupId)
		{
			$values = $roleRights['groups'][(int)$groupId] ?? null;
			if ($values !== null && self::isGroupGranting((int)$groupId, $values, $operation, $existingGroupIds))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * @param int $groupId
	 * @param int[] $values
	 * @param int $operation
	 * @param array<int, true> $existingGroupIds
	 *
	 * @return bool
	 */
	private static function isGroupGranting(int $groupId, array $values, int $operation, array $existingGroupIds): bool
	{
		return
			isset($existingGroupIds[$groupId])
			&& static::isActionAllowedInGroup($operation, $values)
		;
	}

	/**
	 * A cell grants an operation only when it holds view and nothing but the operations of the axis.
	 *
	 * @param int[] $values
	 * @param int $operation
	 *
	 * @return bool
	 */
	private static function isCellGranting(array $values, int $operation): bool
	{
		$operations = PermissionDictionary::getTablePermissionCodes();
		foreach ($values as $value)
		{
			if (!in_array($value, $operations, true))
			{
				return false;
			}
		}

		return
			in_array(PermissionDictionary::BIC_TABLE_VIEW, $values, true)
			&& in_array($operation, $values, true)
		;
	}

	protected static function getPermissionCode(array $params): ?string
	{
		$permissionCode = ActionDictionary::getTablePermissionsMap()[$params['action']] ?? null;

		if (!$permissionCode)
		{
			return null;
		}

		return (string)$permissionCode;
	}

	public static function clearCache(): void
	{
		parent::clearCache();

		self::$allowedTableCodes = [];
	}
}
