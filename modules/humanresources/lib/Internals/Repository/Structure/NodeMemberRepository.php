<?php

declare(strict_types=1);

namespace Bitrix\HumanResources\Internals\Repository\Structure;

use Bitrix\HumanResources\Builder\Structure\Filter\Column\EntityIdFilter;
use Bitrix\HumanResources\Builder\Structure\Filter\Column\IdFilter;
use Bitrix\HumanResources\Builder\Structure\Filter\Column\Node\NodeTypeFilter;
use Bitrix\HumanResources\Builder\Structure\Filter\NodeFilter;
use Bitrix\HumanResources\Builder\Structure\Filter\NodeMemberFilter;
use Bitrix\HumanResources\Builder\Structure\Filter\SelectionCondition\Node\NodeAccessFilter;
use Bitrix\HumanResources\Builder\Structure\NodeMemberDataBuilder;
use Bitrix\HumanResources\Builder\Structure\Sort\NodeMemberSort;
use Bitrix\HumanResources\Enum\EventName;
use Bitrix\HumanResources\Enum\NodeActiveFilter;
use Bitrix\HumanResources\Enum\SortDirection;
use Bitrix\HumanResources\Internals\Repository\Query\RealUserFilter;
use Bitrix\HumanResources\Item\Collection\NodeMemberCollection;
use Bitrix\HumanResources\Item\NodeMember;
use Bitrix\HumanResources\Item\Role;
use Bitrix\HumanResources\Model\NodeMember as NodeMemberModel;
use Bitrix\HumanResources\Model\NodeMemberTable;
use Bitrix\HumanResources\Model\NodePathTable;
use Bitrix\HumanResources\Model\NodeTable;
use Bitrix\HumanResources\Service\Container;
use Bitrix\HumanResources\Type\MemberEntityType;
use Bitrix\HumanResources\Type\NodeEntityType;
use Bitrix\HumanResources\Type\StructureAction;
use Bitrix\HumanResources\Type\StructureRole;
use Bitrix\Main;
use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\ObjectPropertyException;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Fields\ScalarField;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\SystemException;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\ORM\Query\Query;

final class NodeMemberRepository
{
	private const CACHE_TTL = 86400;
	public const NODE_MEMBER_CACHE_DIR = '/node/member/';

	/**
	 * @param bool|null $memberActive Activity of the membership record itself and not of the node:
	 *                                true - only active memberships (default), false - only inactive,
	 *                                null - no ACTIVE filter. A dismissal turns the membership off before
	 *                                the event about it is raised, so the filter of that event reads with null.
	 */
	public function findAllByEntityIds(
		array $entityIds,
		MemberEntityType $memberEntityType = MemberEntityType::USER,
		?array $nodeIds = null,
		array $nodeTypes = [NodeEntityType::DEPARTMENT],
		?int $structureId = null,
		?StructureAction $structureAction = null,
		NodeActiveFilter $nodeActiveFilter = NodeActiveFilter::ONLY_GLOBAL_ACTIVE,
		?int $userId = null,
		bool $withVirtualUsers = true,
		?bool $memberActive = true,
	): NodeMemberCollection
	{
		$entityIds = array_map('intval', array_filter($entityIds, 'is_numeric'));
		if (empty($entityIds))
		{
			return new NodeMemberCollection();
		}

		$accessFilter = $structureAction ? new NodeAccessFilter($structureAction, $userId) : null;

		$nodeFilter = new NodeFilter(
			idFilter: $nodeIds ? idFilter::fromIds($nodeIds) : null,
			entityTypeFilter: NodeTypeFilter::fromNodeTypes($nodeTypes),
			structureId: $structureId,
			active: $nodeActiveFilter,
			accessFilter: $accessFilter,
		);


		return
			(new NodeMemberDataBuilder())
				->addFilter(
					new NodeMemberFilter(
						entityIdFilter: EntityIdFilter::fromEntityIds($entityIds),
						entityType: $memberEntityType,
						nodeFilter: $nodeFilter,
						active: $memberActive,
						withVirtualUsers: $withVirtualUsers,
					),
				)
				->getAll()
		;
	}

	/**
	 * @param NodeEntityType $nodeType
	 * @param bool $active
	 *
	 * @return array
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	public function getMultipleNodeMembers(
		NodeEntityType $nodeType,
		bool $active = true,
		bool $withVirtualUsers = false,
	): array
	{
		$subQuery = NodeMemberTable::query()
			->setSelect(['ENTITY_ID'])
			->where('ENTITY_TYPE', MemberEntityType::USER->value)
			->where('NODE.TYPE', $nodeType->name)
			->where('ACTIVE', $active ? 'Y' : 'N')
			->registerRuntimeField(
				new ExpressionField('MEMBER_CNT', 'COUNT(DISTINCT %s)', ['NODE_ID'])
			)
			->setGroup(['ENTITY_ID'])
			->where('MEMBER_CNT', '>=', 2)
		;

		if (!$withVirtualUsers)
		{
			RealUserFilter::applyToMemberQuery($subQuery);
		}

		$nodeMemberQuery = NodeMemberTable::query()
			->setSelect(['ENTITY_ID', 'NODE_ID'])
			->whereIn('ENTITY_ID', $subQuery)
			->where('NODE.TYPE', $nodeType->name)
			->cacheJoins(true)
			->setCacheTtl(self::CACHE_TTL)
		;

		$nodeMemberArray = [];
		foreach ($nodeMemberQuery->fetchAll() as $nodeMember)
		{
			if (
				$nodeMember['ENTITY_ID'] ?? null
				&& $nodeMember['NODE_ID'] ?? null
			)
			{
				$nodeMemberArray[(int)$nodeMember['ENTITY_ID']][] = (int)$nodeMember['NODE_ID'];
			}
		}

		return $nodeMemberArray;
	}

	public function getExistingEntityIds(
		array $entityIds,
		MemberEntityType $memberEntityType = MemberEntityType::USER,
		?NodeEntityType $nodeType = NodeEntityType::DEPARTMENT,
	): array
	{
		if (empty($entityIds))
		{
			return [];
		}

		$query = NodeMemberTable::query()
			->setSelect(['ENTITY_ID'])
			->where('ENTITY_TYPE', $memberEntityType->value)
			->whereIn('ENTITY_ID', $entityIds)
			->setGroup(['ENTITY_ID'])
			->setCacheTtl(self::CACHE_TTL)
		;

		if ($nodeType)
		{
			$query->where('NODE.TYPE', $nodeType->value);
		}

		$result = [];
		foreach ($query->fetchAll() as $row)
		{
			$result[] = (int)$row['ENTITY_ID'];
		}

		return $result;
	}

	/**
	 * Returns USER entity IDs of all members in the given node — one SELECT
	 * without ORM hydration. Suitable for snapshots and broadcast recipient
	 * lists on large nodes.
	 *
	 * @param int[] $excludeUserIds entity IDs to skip (NOT IN at the SQL level).
	 * @return int[]
	 */
	public function getUserIdsByNodeId(int $nodeId, array $excludeUserIds = []): array
	{
		$query = NodeMemberTable::query()
			->setSelect(['ENTITY_ID'])
			->where('NODE_ID', $nodeId)
			->where('ENTITY_TYPE', MemberEntityType::USER->value)
		;

		if (!empty($excludeUserIds))
		{
			$query->whereNotIn('ENTITY_ID', $excludeUserIds);
		}

		$rows = $query->fetchAll();

		return array_map(static fn (array $row): int => (int)$row['ENTITY_ID'], $rows);
	}

	public function countUniqueUsersByNodeIdWithSubNodes(int $nodeId, bool $withVirtualUsers = false): int
	{
		$cacheManager = Container::getCacheManager();

		$cacheId = 'node_with_subnodes_member_unique_user_count_' . $nodeId
			. RealUserFilter::cacheKeySuffix($withVirtualUsers);
		$cacheDir = NodeMemberRepository::NODE_MEMBER_CACHE_DIR;

		$result = $cacheManager->getData($cacheId, $cacheDir);
		if ($result !== null)
		{
			return (int)$result;
		}

		$node = Container::getNodeRepository()->getById($nodeId);
		if (!$node)
		{
			return 0;
		}

		try
		{
			$countQuery =
				NodeMemberTable::query()
					->setSelect(['CNT'])
					->registerRuntimeField(
						'',
						new ExpressionField(
							'CNT',
							'COUNT(DISTINCT %s)',
							['ENTITY_ID']
						)
					)
					->where('ACTIVE', 'Y')
					->where('ENTITY_TYPE', MemberEntityType::USER->value)
					->where('NODE.CHILD_NODES.PARENT_ID', $nodeId)
					->where('NODE.TYPE', $node->type->value)
					->setCacheTtl(self::CACHE_TTL)
					->cacheJoins(true)
			;

			if (!$withVirtualUsers)
			{
				RealUserFilter::applyToMemberQuery($countQuery);
			}

			$result = $countQuery->fetch();
		}
		catch (\Exception $e)
		{
			return 0;
		}

		$cacheManager->setData($cacheId, $cacheDir, $result['CNT'] ?? 0);

		return (int)($result['CNT'] ?? 0);
	}

	/**
	 * One keyset page of the USER members of a node, ordered by ID, or by (path DEPTH, ID) with all child nodes.
	 * Pass lastId/lastDepth of the previous page as afterId/afterDepth to get the next one.
	 *
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	public function findEmployeesPageAfter(
		int $nodeId,
		NodeEntityType $nodeType,
		bool $withAllChildNodes,
		bool $onlyActive,
		int $limit,
		?int $afterId = null,
		?int $afterDepth = null,
	): NodeMemberKeysetPage
	{
		// Invariant: a row of the page query is exactly one membership. ROLE is not joined here and ncn is unique
		// by UX (PARENT_ID, CHILD_ID), so rowCount < limit really means the last page; a join that multiplies
		// rows would make the caller stop early and lose members. Roles come from a separate query by ID IN
		// without LIMIT and ORDER.
		$query = NodeMemberTable::query()
			->setSelect(['ID', 'ENTITY_TYPE', 'ENTITY_ID', 'NODE_ID', 'ACTIVE', 'ADDED_BY', 'CREATED_AT', 'UPDATED_AT'])
			->where('ENTITY_TYPE', MemberEntityType::USER->value)
			->where('NODE.TYPE', $nodeType->value)
			->setLimit($limit)
			->setCacheTtl(self::CACHE_TTL)
			->cacheJoins(true)
		;

		if ($onlyActive)
		{
			$query->where('ACTIVE', 'Y');
		}

		if ($withAllChildNodes)
		{
			$query
				->registerRuntimeField(
					'ncn',
					new Reference('ncn', NodePathTable::class, Join::on('this.NODE_ID', 'ref.CHILD_ID')),
				)
				->addSelect('ncn.DEPTH', 'NCN_DEPTH')
				->where('ncn.PARENT_ID', $nodeId)
				->addOrder('ncn.DEPTH')
			;

			if ($afterId !== null)
			{
				// Expanded form of (DEPTH, ID) > (afterDepth, afterId): row constructors are not portable.
				$query->where(
					Query::filter()
						->logic('or')
						->where('ncn.DEPTH', '>', (int)$afterDepth)
						->where(
							Query::filter()
								->where('ncn.DEPTH', (int)$afterDepth)
								->where('ID', '>', $afterId),
						),
				);
			}
		}
		else
		{
			$query->where('NODE_ID', $nodeId);

			if ($afterId !== null)
			{
				$query->where('ID', '>', $afterId);
			}
		}

		$query->addOrder('ID');
		RealUserFilter::applyToMemberQuery($query);

		$rows = $query->fetchAll();
		if (empty($rows))
		{
			return new NodeMemberKeysetPage(new NodeMemberCollection(), 0, null, null);
		}

		$roleIdsByMemberId = $this->findRoleIdsByMemberIds(
			array_map(static fn(array $row): int => (int)$row['ID'], $rows),
		);

		$members = new NodeMemberCollection();
		foreach ($rows as $row)
		{
			$members->add($this->buildEmployeeItem($row, $roleIdsByMemberId[(int)$row['ID']] ?? []));
		}

		$lastRow = $rows[array_key_last($rows)];

		return new NodeMemberKeysetPage(
			$members,
			count($rows),
			(int)$lastRow['ID'],
			$withAllChildNodes ? (int)$lastRow['NCN_DEPTH'] : null,
		);
	}

	/**
	 * @param list<int> $memberIds
	 *
	 * @return array<int, list<int>> role ids by member id; a member without roles is absent
	 */
	private function findRoleIdsByMemberIds(array $memberIds): array
	{
		$models = NodeMemberTable::query()
			->setSelect(['ID', 'ROLE'])
			->whereIn('ID', $memberIds)
			->setCacheTtl(self::CACHE_TTL)
			->cacheJoins(true)
			->fetchCollection()
		;

		$result = [];
		foreach ($models as $model)
		{
			$result[$model->getId()] = array_values(array_map('intval', $model->getRole()?->getIdList() ?? []));
		}

		return $result;
	}

	/**
	 * Keep in sync with {@see self::convertModelToItem}: both map a row to the NodeMember item.
	 *
	 * @param list<int> $roleIds
	 */
	private function buildEmployeeItem(array $row, array $roleIds): NodeMember
	{
		return new NodeMember(
			entityType: MemberEntityType::tryFrom($row['ENTITY_TYPE']),
			entityId: (int)$row['ENTITY_ID'],
			nodeId: (int)$row['NODE_ID'],
			// fetchAll returns the storage value of the boolean field
			active: $row['ACTIVE'] === true || $row['ACTIVE'] === 'Y',
			roles: $roleIds,
			id: (int)$row['ID'],
			addedBy: isset($row['ADDED_BY']) ? (int)$row['ADDED_BY'] : null,
			createdAt: $row['CREATED_AT'] ?? null,
			updatedAt: $row['UPDATED_AT'] ?? null,
		);
	}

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
		$nodeMemberCollection = new NodeMemberCollection();
		if ($roleId === 0 || $nodeId === 0)
		{
			return $nodeMemberCollection;
		}


		$cacheManager = Container::getCacheManager();
		$cacheDir = NodeMemberRepository::NODE_MEMBER_CACHE_DIR;
		$limit = (int)$limit;
		$offset = (int)$offset;
		$ascendingSort = (int)$ascendingSort;

		$cacheKey =
			"role_{$roleId}"
			. "_node_{$nodeId}"
			. "_memberType_{$memberEntityType->value}"
			. "_limit_{$limit}"
			. "_offset_{$offset}"
			. "_sort_{$ascendingSort}"
			. RealUserFilter::cacheKeySuffix($withVirtualUsers)
		;

		$cacheData = $cacheManager->getData($cacheKey, $cacheDir);
		if (isset($cacheData['nodeMembersArray']))
		{
			return NodeMemberCollection::wakeUp($cacheData['nodeMembersArray']);
		}

		$node = Container::getNodeRepository()->getById($nodeId);
		if (!$node)
		{
			return $nodeMemberCollection;
		}

		$role = Container::getRoleHelperService()->getById($roleId);
		$structureRole = $this->getStructureRoleByRoleItem($role);
		if (!$structureRole)
		{
			return $nodeMemberCollection;
		}

		$nodeFilter = new NodeFilter(
			idFilter: IdFilter::fromId($node->id),
			structureId: $node->structureId,
		);
		$nodeMemberDataBuilder =
			(new NodeMemberDataBuilder())
				->addFilter(
					new NodeMemberFilter(
						entityType: $memberEntityType,
						nodeFilter: $nodeFilter,
						withVirtualUsers: $withVirtualUsers,
					),
				)
				->addStructureRole($structureRole)
		;

		if ($limit)
		{
			$nodeMemberDataBuilder->setLimit($limit);
		}

		if ($offset)
		{
			$nodeMemberDataBuilder->setOffset($offset);
		}

		if (!$ascendingSort)
		{
			$nodeMemberDataBuilder->setSort(new NodeMemberSort(id: SortDirection::Desc));
		}

		$nodeMemberCollection = $nodeMemberDataBuilder->getAll();
		$cacheManager->setData($cacheKey, ['nodeMembersArray' => $nodeMemberCollection->getValues()], $cacheDir);

		return $nodeMemberCollection;
	}

	private function getStructureRoleByRoleItem(?Role $role): ?StructureRole
	{
		return match ($role?->xmlId)
		{
			NodeMember::DEFAULT_ROLE_XML_ID['HEAD'] => StructureRole::HEAD,
			NodeMember::DEFAULT_ROLE_XML_ID['DEPUTY_HEAD'] => StructureRole::DEPUTY_HEAD,
			NodeMember::DEFAULT_ROLE_XML_ID['EMPLOYEE'] => StructureRole::EMPLOYEE,
			NodeMember::TEAM_ROLE_XML_ID['TEAM_HEAD'] => StructureRole::TEAM_HEAD,
			NodeMember::TEAM_ROLE_XML_ID['TEAM_DEPUTY_HEAD'] => StructureRole::TEAM_DEPUTY_HEAD,
			NodeMember::TEAM_ROLE_XML_ID['TEAM_EMPLOYEE'] => StructureRole::TEAM_EMPLOYEE,
			default => null,
		};
	}

	/**
	 * Get nodes that connect two users with the condition that the first user's node must not be lower
	 * in structure's hierarchy than the second user's node
	 *
	 * @param int $parentUserId - id of a user that have to be in a higher node than $childUserId.
	 * $parentUserId node must be connected to $childUserId node either directly or through a chain of child nodes
	 * @param int $childUserId - id of a user that have to be in a lower node than $childUserId
	 * @param array<NodeEntityType>|null $nodeTypes - optional filter by node entity types (e.g., DEPARTMENT, TEAM)
	 * @return array Array of arrays with keys:
	 * - MEMBER_1_ID: ID of the parent user's node member record
	 * - MEMBER_1_ROLE_ID: Role ID of the parent user in their node
	 * - PARENT_ID: Parent node ID in the path
	 * - CHILD_ID: Child node ID in the path
	 * - DEPTH: Depth level in the node hierarchy
	 * - MEMBER_2_ID: ID of the child user's node member record
	 * - MEMBER_2_ROLE_ID: Role ID of the child user in their node
	 * @throws \Bitrix\Main\DB\SqlQueryException
	 */
	public function getConnectedNodePathsForUsers(
		int $parentUserId,
		int $childUserId,
		?array $nodeTypes = null,
	): array
	{
		$connection = Application::getConnection();

		$nodeTypeCondition = '';
		if (!empty($nodeTypes))
		{
			$nodeTypeValues = array_map(
				static fn(NodeEntityType $type) => "'" . $connection->getSqlHelper()->forSql($type->value) . "'",
				$nodeTypes,
			);
			$nodeTypeCondition = ' AND b_hr_structure_node.TYPE IN (' . implode(', ', $nodeTypeValues) . ')';
		}

		// Query logic:
		// 1. select all node paths of the first user
		// 2. select all nodes for the second user
		// 3. for both selections get the role ID that the user performs in the node
		// 4. join two selections so that CHILD_ID from the first selection equals NODE_ID from the second selection
		$sql = <<<SQL
SELECT b_hr_structure_node_member.ID AS MEMBER_1_ID, 
	b_hr_structure_node_member_role.ROLE_ID AS MEMBER_1_ROLE_ID,
	b_hr_structure_node_path.PARENT_ID, 
	b_hr_structure_node_path.CHILD_ID,
	b_hr_structure_node_path.DEPTH,
	MEMBER_2.MEMBER_ID AS MEMBER_2_ID,
	MEMBER_2.ROLE_ID AS MEMBER_2_ROLE_ID
FROM b_hr_structure_node_member
JOIN b_hr_structure_node_member_role ON b_hr_structure_node_member.ID = b_hr_structure_node_member_role.MEMBER_ID
JOIN b_hr_structure_node_path ON b_hr_structure_node_path.PARENT_ID = b_hr_structure_node_member.NODE_ID
JOIN b_hr_structure_node ON b_hr_structure_node_member.NODE_ID = b_hr_structure_node.ID
JOIN (SELECT b_hr_structure_node_member.ID AS MEMBER_ID, 
		b_hr_structure_node_member_role.ROLE_ID, 
		b_hr_structure_node_member.NODE_ID, 
		b_hr_structure_node.STRUCTURE_ID
	FROM b_hr_structure_node_member
	JOIN b_hr_structure_node_member_role ON b_hr_structure_node_member.ID = b_hr_structure_node_member_role.MEMBER_ID
	JOIN b_hr_structure_node ON b_hr_structure_node_member.NODE_ID = b_hr_structure_node.ID
	WHERE b_hr_structure_node_member.ENTITY_TYPE = 'USER' AND b_hr_structure_node_member.ENTITY_ID = $childUserId{$nodeTypeCondition}
) AS MEMBER_2 ON b_hr_structure_node_path.CHILD_ID = MEMBER_2.NODE_ID
	AND MEMBER_2.STRUCTURE_ID = b_hr_structure_node.STRUCTURE_ID
WHERE b_hr_structure_node_member.ENTITY_TYPE = 'USER' AND b_hr_structure_node_member.ENTITY_ID = $parentUserId{$nodeTypeCondition};
SQL;

		return $connection->query($sql)->fetchAll();
	}

	/**
	 * Inject sort fields for UserTable query to prioritize users from the same departments
	 * as $userId, with heads appearing first.
	 *
	 * Requires injectUserNodeSubquery() to be called first (registers USER_NODE_MEMBER reference).
	 *
	 * Sort order:
	 * 1. Users from the same department(s) as $userId come first
	 * 2. Heads (MEMBER_HEAD role) come before other employees
	 *
	 * May produce duplicate rows if a user has multiple roles — caller should handle with GROUP BY / DISTINCT.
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
		$userNodeIds = NodeMemberTable::query()
			->setSelect(['NODE_ID'])
			->where('ENTITY_TYPE', MemberEntityType::USER->value)
			->where('ENTITY_ID', $userId)
			->where('ACTIVE', 'Y')
			->where('NODE.TYPE', NodeEntityType::DEPARTMENT->value)
			->fetchAll()
		;

		$nodeIds = array_map(
			static fn(array $row) => (int)$row['NODE_ID'],
			$userNodeIds,
		);

		if (!empty($nodeIds))
		{
			$nodeIdsList = implode(',', $nodeIds);
			$query->registerRuntimeField(
				new ExpressionField(
					'USER_NODE_DEPT_PRIORITY',
					"CASE WHEN %s IN ({$nodeIdsList}) THEN 0 ELSE 1 END",
					['USER_NODE_MEMBER.NODE_ID'],
				),
			);
			$query->addOrder('USER_NODE_DEPT_PRIORITY', 'ASC');
		}

		$query->registerRuntimeField(
			new Reference(
				'USER_NODE_MEMBER_ROLE_REF',
				\Bitrix\HumanResources\Model\NodeMemberRoleTable::class,
				Join::on('this.USER_NODE_MEMBER.ID', 'ref.MEMBER_ID'),
				['join_type' => 'LEFT'],
			),
		);

		$query->registerRuntimeField(
			new Reference(
				'USER_NODE_ROLE_REF',
				\Bitrix\HumanResources\Model\RoleTable::class,
				Join::on('this.USER_NODE_MEMBER_ROLE_REF.ROLE_ID', 'ref.ID'),
				['join_type' => 'LEFT'],
			),
		);

		$query->addOrder('USER_NODE_ROLE_REF.PRIORITY', 'DESC');

		return $query;
	}

	/**
	 * Returns (ENTITY_ID, ROLE_ID) pairs for all USER members of the given nodes.
	 * A user appears once per role per node. Caller is responsible for deduplication.
	 *
	 * @param int[] $nodeIds
	 * @param bool|null $active true — only active memberships (default), false — only inactive,
	 *                          null — no ACTIVE filter (both active and dismissed)
	 * @return array<array{ENTITY_ID: int, ROLE_ID: int}>
	 */
	public function getEntityIdsWithRoleIdsByNodeIds(array $nodeIds, ?bool $active = true): array
	{
		if (empty($nodeIds))
		{
			return [];
		}

		$query = NodeMemberTable::query()
			->setSelect(['ENTITY_ID', 'MEMBER_ROLE_REF.ROLE_ID'])
			->whereIn('NODE_ID', $nodeIds)
			->where('ENTITY_TYPE', MemberEntityType::USER->value)
			->registerRuntimeField(
				new Reference(
					'MEMBER_ROLE_REF',
					\Bitrix\HumanResources\Model\NodeMemberRoleTable::class,
					Join::on('this.ID', 'ref.MEMBER_ID'),
					['join_type' => 'INNER'],
				),
			)
		;

		if ($active !== null)
		{
			$query->where('ACTIVE', $active ? 'Y' : 'N');
		}

		$rows = $query->fetchAll();

		return array_map(
			static fn(array $row) => [
				'ENTITY_ID' => (int)$row['ENTITY_ID'],
				'ROLE_ID'   => (int)$row['HUMANRESOURCES_MODEL_NODE_MEMBER_MEMBER_ROLE_REF_ROLE_ID'],
			],
			$rows,
		);
	}

	/**
	 * Sets ACTIVE flag for a single node_member row by its ID and emits OnMemberUpdated
	 * with fields=['active'] — callers rely on the event to trigger UF_DEPARTMENT resync
	 * via {@see \Bitrix\HumanResources\Compatibility\Event\NewToOldEventHandler::onMemberUpdated}
	 * (which chains to onMemberAdded and the UF_DEPARTMENT background job).
	 *
	 * The event is fired regardless of whether ACTIVE actually changed — UF_DEPARTMENT
	 * may have drifted away from node_member state and needs forcing.
	 */
	public function setActiveById(int $memberId, bool $active): Main\Result
	{
		$result = new Main\Result();

		$model = NodeMemberTable::query()
			->setSelect(['ID', 'ACTIVE', 'ENTITY_TYPE', 'ENTITY_ID', 'NODE_ID', 'ROLE', 'ADDED_BY', 'CREATED_AT', 'UPDATED_AT'])
			->where('ID', $memberId)
			->fetchObject()
		;

		if ($model === null)
		{
			return $result->addError(new Main\Error('NodeMember not found'));
		}

		$previousMember = $this->convertModelToItem($model);

		if ($model->getActive() !== $active)
		{
			$model->setActive($active);
			$saveResult = $model->save();
			if (!$saveResult->isSuccess())
			{
				return $saveResult;
			}

			// Stored structure access codes may be stale for the new state of the link: rebuild them on the next check.
			Container::getStructureAuthProvider()->recalculateCodesForNodeMember($this->convertModelToItem($model));
		}

		Container::getEventSenderService()->send(
			EventName::OnMemberUpdated,
			[
				'member' => $this->convertModelToItem($model),
				'fields' => ['active'],
				'previousMember' => $previousMember,
			],
		);

		return $result;
	}

	/**
	 * Converts ORM model to Item. Mirrors the private converter in
	 * {@see \Bitrix\HumanResources\Repository\NodeMemberRepository::convertModelToItem}.
	 *
	 * Public so internal services can hydrate Items from already-fetched models without
	 * paying for a second SELECT through findById.
	 */
	public function convertModelToItem(NodeMemberModel $model): NodeMember
	{
		return new NodeMember(
			entityType: MemberEntityType::tryFrom($model->getEntityType()),
			entityId: $model->getEntityId(),
			nodeId: $model->getNodeId(),
			active: $model->getActive(),
			roles: $model->getRole()?->getIdList(),
			id: $model->getId(),
			addedBy: $model->getAddedBy(),
			createdAt: $model->getCreatedAt(),
			updatedAt: $model->getUpdatedAt(),
		);
	}

	/**
	 * Ids of the nodes holding an active membership of at least one entity of the subquery, ascending.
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
		if ($structureId < 1 || empty($nodeTypes))
		{
			return [];
		}

		$query = $this->buildActiveMembershipQuery(
			$structureId,
			$memberEntityType,
			$nodeTypes,
			$nodeActiveFilter,
		);
		$rows = $query
			->setSelect(['NODE_ID'])
			->whereIn('ENTITY_ID', $entityIdQuery)
			->setGroup(['NODE_ID'])
			->setOrder(['NODE_ID' => 'ASC'])
			->fetchAll()
		;

		return array_map(static fn(array $row): int => (int)$row['NODE_ID'], $rows);
	}

	/**
	 * One keyset page of the entity ids of the subquery that are active members of the node, ascending.
	 * A node outside the structure, of another type or filtered out by activity gives an empty page.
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
		if ($limit < 1 || $nodeId < 1 || $structureId < 1 || empty($nodeTypes))
		{
			return [];
		}

		// No DISTINCT: (NODE_ID, ENTITY_TYPE, ENTITY_ID) is unique, so a row is one entity of the node.
		$query = $this->buildActiveMembershipQuery(
			$structureId,
			$memberEntityType,
			$nodeTypes,
			$nodeActiveFilter,
		);
		$rows = $query
			->setSelect(['ENTITY_ID'])
			->where('NODE_ID', $nodeId)
			->where('ENTITY_ID', '>', $afterEntityId)
			->whereIn('ENTITY_ID', $entityIdQuery)
			->setOrder(['ENTITY_ID' => 'ASC'])
			->setLimit($limit)
			->fetchAll()
		;

		return array_map(static fn(array $row): int => (int)$row['ENTITY_ID'], $rows);
	}

	/**
	 * Condition for the caller's query: its row has an active membership in the structure. One correlated
	 * EXISTS on the column of $entityIdField under the base alias of $ownerQuery; the caller negates it
	 * or combines it with OR. An empty $nodeIds gives a condition that matches no row.
	 *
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
		$ownerField = $ownerQuery->getEntity()->getField($entityIdField);
		if (!$ownerField instanceof ScalarField)
		{
			throw new ArgumentException("Field {$entityIdField} is not a column of the owner entity", 'entityIdField');
		}

		$nodeIds = $nodeIds === null ? null : array_values(array_unique(array_map('intval', $nodeIds)));
		if ($structureId < 1 || empty($nodeTypes) || $nodeIds === [])
		{
			return (new ConditionTree())->whereExpr('1 = 0', []);
		}

		$typeValues = array_values(array_map(static fn(NodeEntityType $type): string => $type->value, $nodeTypes));
		$sql = 'SELECT 1 FROM ?# hr_mc_member INNER JOIN ?# hr_mc_node ON hr_mc_node.ID = hr_mc_member.NODE_ID'
			. ' WHERE hr_mc_member.ENTITY_ID = ?#.?#'
			. ' AND hr_mc_member.ENTITY_TYPE = ?s'
			. " AND hr_mc_member.ACTIVE = 'Y'"
			. ' AND hr_mc_node.STRUCTURE_ID = ?i'
			. ' AND hr_mc_node.TYPE IN (' . self::placeholders('?s', count($typeValues)) . ')'
		;
		$arguments = [
			NodeMemberTable::getTableName(),
			NodeTable::getTableName(),
			$ownerQuery->getInitAlias(),
			$ownerField->getColumnName(),
			$memberEntityType->value,
			$structureId,
			...$typeValues,
		];

		if ($nodeActiveFilter === NodeActiveFilter::ONLY_GLOBAL_ACTIVE)
		{
			$sql .= " AND hr_mc_node.GLOBAL_ACTIVE = 'Y'";
		}
		elseif ($nodeActiveFilter === NodeActiveFilter::ONLY_ACTIVE)
		{
			$sql .= " AND hr_mc_node.ACTIVE = 'Y'";
		}

		if ($nodeIds !== null)
		{
			$sql .= ' AND hr_mc_member.NODE_ID IN (' . self::placeholders('?i', count($nodeIds)) . ')';
			array_push($arguments, ...$nodeIds);
		}

		return (new ConditionTree())->whereExists(new SqlExpression($sql, ...$arguments));
	}

	private static function placeholders(string $placeholder, int $count): string
	{
		return implode(', ', array_fill(0, $count, $placeholder));
	}

	/**
	 * @param NodeEntityType[] $nodeTypes
	 */
	private function buildActiveMembershipQuery(
		int $structureId,
		MemberEntityType $memberEntityType,
		array $nodeTypes,
		NodeActiveFilter $nodeActiveFilter,
	): Query
	{
		$query = NodeMemberTable::query()
			->where('ENTITY_TYPE', $memberEntityType->value)
			->where('ACTIVE', 'Y')
			->where('NODE.STRUCTURE_ID', $structureId)
			->whereIn(
				'NODE.TYPE',
				array_values(array_map(static fn(NodeEntityType $type): string => $type->value, $nodeTypes)),
			)
		;

		if ($nodeActiveFilter === NodeActiveFilter::ONLY_GLOBAL_ACTIVE)
		{
			$query->where('NODE.GLOBAL_ACTIVE', 'Y');
		}
		elseif ($nodeActiveFilter === NodeActiveFilter::ONLY_ACTIVE)
		{
			$query->where('NODE.ACTIVE', 'Y');
		}

		return $query;
	}

	public function injectUserNodeSubquery(
		Query $query,
		array|NodeEntityType|null $nodeTypes = NodeEntityType::DEPARTMENT,
		?bool $active = true,
		?array $nodeIds = null,
	): Query
	{
		$query->registerRuntimeField(
			new Reference(
				'USER_NODE_MEMBER',
				\Bitrix\HumanResources\Model\NodeMember::class,
				Join::on('this.ID', 'ref.ENTITY_ID')
					->where('ref.ENTITY_TYPE', MemberEntityType::USER->value),
				['join_type' => 'INNER'],
			)
		);

		if (!empty($nodeTypes))
		{
			if (is_array($nodeTypes))
			{
				$query->whereIn(
					'USER_NODE_MEMBER.NODE.TYPE',
					array_map(fn(NodeEntityType $type) => $type->value, $nodeTypes),
				);
			}
			else
			{
				$query->where('USER_NODE_MEMBER.NODE.TYPE', $nodeTypes->value);
			}
		}

		if (!empty($nodeIds))
		{
			$query->whereIn('USER_NODE_MEMBER.NODE_ID', $nodeIds);
		}

		if ($active !== null)
		{
			$query->where('USER_NODE_MEMBER.ACTIVE', $active ? 'Y' : 'N');
		}

		return $query;
	}
}