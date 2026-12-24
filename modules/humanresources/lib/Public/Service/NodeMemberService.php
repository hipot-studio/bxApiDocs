<?php

namespace Bitrix\HumanResources\Public\Service;

use Bitrix\HumanResources\Enum\NodeActiveFilter;
use Bitrix\HumanResources\Internals\Service\Container as InternalContainer;
use Bitrix\HumanResources\Item\Collection\NodeMemberCollection;
use Bitrix\HumanResources\Type\MemberEntityType;
use Bitrix\HumanResources\Type\NodeEntityType;
use Bitrix\HumanResources\Type\StructureAction;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\ORM\Query\Query;

class NodeMemberService
{
	/**
	 * Membership lookup by user IDs feeds permission and integrity contours, so virtual
	 * (system) users are included by default; pass $withVirtualUsers = false for real users only.
	 */
	public function findAllByEntityIds(
		array $entityIds,
		MemberEntityType $memberEntityType = MemberEntityType::USER,
		?array $nodeIds = null,
		array $nodeTypes = [NodeEntityType::DEPARTMENT],
		?int $structureId = null,
		?StructureAction $structureAction = null,
		NodeActiveFilter $nodeActiveFilter = NodeActiveFilter::ONLY_GLOBAL_ACTIVE,
		bool $withVirtualUsers = true,
		?bool $memberActive = true,
	): NodeMemberCollection
	{
		return InternalContainer::getNodeMemberRepository()->findAllByEntityIds(
			entityIds: $entityIds,
			memberEntityType: $memberEntityType,
			nodeIds: $nodeIds,
			nodeTypes: $nodeTypes,
			structureId: $structureId,
			structureAction: $structureAction,
			nodeActiveFilter: $nodeActiveFilter,
			withVirtualUsers: $withVirtualUsers,
			memberActive: $memberActive,
		);
	}

	/**
	 * Virtual (system) users are hidden by default; pass $withVirtualUsers = true to include them.
	 */
	public function findAllByRoleIdAndNodeId(
		int $roleId,
		int $nodeId,
		MemberEntityType $memberEntityType = MemberEntityType::USER,
		?int $limit = null,
		?int $offset = null,
		bool $ascendingSort = true,
		bool $withVirtualUsers = false,
	): NodeMemberCollection
	{
		return InternalContainer::getNodeMemberRepository()->findAllByRoleIdAndNodeId(
			$roleId,
			$nodeId,
			$memberEntityType,
			$limit,
			$offset,
			$ascendingSort,
			$withVirtualUsers,
		);
	}

	/**
	 * Returns members of DEPARTMENT nodes where the user is head or deputy head.
	 *
	 * @return NodeMemberCollection
	 */
	public function getManagedDepartmentNodes(int $userId, ?int $structureId = null): NodeMemberCollection
	{
		return InternalContainer::getNodeMemberService()->getManagedDepartmentNodes($userId, $structureId);
	}

	/**
	 * Inject sort fields for UserTable query to prioritize users from the same departments
	 * as $userId, with heads appearing first.
	 *
	 * Requires injectUserNodeSubquery() to be called first (registers USER_NODE_MEMBER reference).
	 *
	 * @param Query $query
	 * @param int $userId User ID whose departments should be prioritized
	 * @return Query
	 */
	public function injectUserNodeSort(
		Query $query,
		int $userId,
	): Query
	{
		return InternalContainer::getNodeMemberRepository()->injectUserNodeSort(
			$query,
			$userId,
		);
	}

	/**
	 * Ids of the nodes holding an active membership of at least one entity of the subquery,
	 * without repeats, ascending. One statement; the result is not cached.
	 *
	 * @param Query $entityIdQuery selects exactly one column of entity ids; embedded as IN (...) unchanged
	 * @param NodeEntityType[] $nodeTypes
	 *
	 * @return int[]
	 */
	public function findNodeIdsByEntityQuery(
		Query $entityIdQuery,
		int $structureId,
		MemberEntityType $memberEntityType = MemberEntityType::USER,
		array $nodeTypes = [NodeEntityType::DEPARTMENT],
		NodeActiveFilter $nodeActiveFilter = NodeActiveFilter::ONLY_GLOBAL_ACTIVE,
	): array
	{
		return InternalContainer::getNodeMemberRepository()->findNodeIdsByEntityQuery(
			entityIdQuery: $entityIdQuery,
			structureId: $structureId,
			memberEntityType: $memberEntityType,
			nodeTypes: $nodeTypes,
			nodeActiveFilter: $nodeActiveFilter,
		);
	}

	/**
	 * One keyset page of the entity ids of the subquery that are active members of the node:
	 * ids greater than $afterEntityId, ascending, at most $limit. A node filtered out by structure,
	 * type or activity gives an empty page; a non-positive $limit, $nodeId or $structureId gives
	 * an empty page without a query. The result is not cached.
	 *
	 * @param Query $entityIdQuery selects exactly one column of entity ids; embedded as IN (...) unchanged
	 * @param NodeEntityType[] $nodeTypes
	 *
	 * @return int[]
	 */
	public function findEntityIdsPageInNodeByEntityQuery(
		Query $entityIdQuery,
		int $nodeId,
		int $structureId,
		int $afterEntityId,
		int $limit,
		MemberEntityType $memberEntityType = MemberEntityType::USER,
		array $nodeTypes = [NodeEntityType::DEPARTMENT],
		NodeActiveFilter $nodeActiveFilter = NodeActiveFilter::ONLY_GLOBAL_ACTIVE,
	): array
	{
		return InternalContainer::getNodeMemberRepository()->findEntityIdsPageInNodeByEntityQuery(
			entityIdQuery: $entityIdQuery,
			nodeId: $nodeId,
			structureId: $structureId,
			afterEntityId: $afterEntityId,
			limit: $limit,
			memberEntityType: $memberEntityType,
			nodeTypes: $nodeTypes,
			nodeActiveFilter: $nodeActiveFilter,
		);
	}

	/**
	 * Condition for the caller's own query: its row has an active membership in the structure
	 * (optionally in one of $nodeIds). Built as one correlated EXISTS on the column of $entityIdField
	 * under the base alias of $ownerQuery. Negate it with ->negative() and combine with OR on the caller's
	 * side; an empty $nodeIds gives a condition that matches no row. The result is not cached.
	 *
	 * @param string $entityIdField scalar column field of the base entity of $ownerQuery holding the entity id
	 * @param int[]|null $nodeIds
	 * @param NodeEntityType[] $nodeTypes
	 *
	 * @throws ArgumentException when $entityIdField is not a column of the base entity of $ownerQuery
	 */
	public function getMembershipCondition(
		Query $ownerQuery,
		string $entityIdField,
		int $structureId,
		?array $nodeIds = null,
		MemberEntityType $memberEntityType = MemberEntityType::USER,
		array $nodeTypes = [NodeEntityType::DEPARTMENT],
		NodeActiveFilter $nodeActiveFilter = NodeActiveFilter::ONLY_GLOBAL_ACTIVE,
	): ConditionTree
	{
		return InternalContainer::getNodeMemberRepository()->getMembershipCondition(
			ownerQuery: $ownerQuery,
			entityIdField: $entityIdField,
			structureId: $structureId,
			nodeIds: $nodeIds,
			memberEntityType: $memberEntityType,
			nodeTypes: $nodeTypes,
			nodeActiveFilter: $nodeActiveFilter,
		);
	}

	/**
	 * Inject a subquery for UserTable
	 * It joins b_hr_structure_node_member, so keep in mind a possibility of duplication
	 *
	 * @param Query $query
	 * @param array<NodeEntityType>|NodeEntityType|null $nodeTypes
	 * @param bool|null $active
	 * @param array|null $nodeIds
	 * @return Query
	 */
	public function injectUserNodeSubquery(
		Query $query,
		array|NodeEntityType|null $nodeTypes = NodeEntityType::DEPARTMENT,
		?bool $active = true,
		?array $nodeIds = null,
	): Query
	{
		return InternalContainer::getNodeMemberRepository()->injectUserNodeSubquery(
			$query,
			$nodeTypes,
			$active,
			$nodeIds,
		);
	}
}
