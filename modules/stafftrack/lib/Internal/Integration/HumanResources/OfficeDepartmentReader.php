<?php

namespace Bitrix\StaffTrack\Internal\Integration\HumanResources;

use Bitrix\HumanResources\Item\Node;
use Bitrix\HumanResources\Public\Service\Container;
use Bitrix\HumanResources\Type\MemberEntityType;
use Bitrix\HumanResources\Type\NodeEntityType;
use Bitrix\Main\Loader;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\ORM\Query\Query;

class OfficeDepartmentReader
{
	private const NO_ROW_CONDITION = '1 = 0';

	private ?Node $rootDepartment = null;
	private bool $isRootDepartmentRead = false;

	public function getRootDepartmentId(): ?int
	{
		$rootId = (int)$this->getRootDepartment()?->id;

		return $rootId > 0 ? $rootId : null;
	}

	/**
	 * Membership of a few named users, such as the viewer; the staff of an office is read through
	 * the subquery methods below.
	 *
	 * @param int[] $userIds
	 * @return array<int, int[]>
	 */
	public function getDepartmentIdsByUserIds(array $userIds): array
	{
		$userIds = IdNormalizer::normalize($userIds);
		if ($userIds === [])
		{
			return [];
		}

		$structureId = $this->getStructureId();
		if ($structureId === null)
		{
			return [];
		}

		$members = Container::getNodeMemberService()->findAllByEntityIds(
			$userIds,
			MemberEntityType::USER,
			null,
			[NodeEntityType::DEPARTMENT],
			$structureId,
		);

		$departmentIdsByUserId = [];
		foreach ($members as $member)
		{
			$departmentIdsByUserId[$member->entityId][$member->nodeId] = $member->nodeId;
		}

		return array_map('array_values', $departmentIdsByUserId);
	}

	/**
	 * Departments with at least one user of the subquery among their direct members.
	 *
	 * @param Query $userIdQuery selects one column of user identifiers
	 * @return int[]
	 */
	public function getDepartmentIdsWithMembers(Query $userIdQuery): array
	{
		$structureId = $this->getStructureId();
		if ($structureId === null)
		{
			return [];
		}

		return Container::getNodeMemberService()->findNodeIdsByEntityQuery($userIdQuery, $structureId);
	}

	/**
	 * A keyset page of the users of the subquery among the direct members of a department.
	 *
	 * @param Query $userIdQuery selects one column of user identifiers
	 * @return int[]
	 */
	public function getDepartmentMemberIdsPage(
		Query $userIdQuery,
		int $departmentId,
		int $afterUserId,
		int $limit,
	): array
	{
		$structureId = $this->getStructureId();
		if ($structureId === null)
		{
			return [];
		}

		return Container::getNodeMemberService()->findEntityIdsPageInNodeByEntityQuery(
			$userIdQuery,
			$departmentId,
			$structureId,
			$afterUserId,
			$limit,
		);
	}

	/**
	 * Condition of the root tab over the caller's query: a direct member of the root department
	 * or a member of no department at all.
	 */
	public function getRootTabCondition(Query $ownerQuery, string $userIdField): ConditionTree
	{
		$rootId = $this->getRootDepartmentId();
		$structureId = $this->getStructureId();
		if ($rootId === null || $structureId === null)
		{
			return $this->getNoRowCondition();
		}

		$service = Container::getNodeMemberService();
		$condition = (new ConditionTree())
			->where($service->getMembershipCondition($ownerQuery, $userIdField, $structureId, [$rootId]))
			->where($service->getMembershipCondition($ownerQuery, $userIdField, $structureId)->negative())
		;
		$condition->logic(ConditionTree::LOGIC_OR);

		return $condition;
	}

	/**
	 * Condition over the caller's query: a member of no department of the structure.
	 */
	public function getNoDepartmentCondition(Query $ownerQuery, string $userIdField): ConditionTree
	{
		$structureId = $this->getStructureId();
		if ($structureId === null)
		{
			return $this->getNoRowCondition();
		}

		return Container::getNodeMemberService()
			->getMembershipCondition($ownerQuery, $userIdField, $structureId)
			->negative()
		;
	}

	/**
	 * @param int[] $departmentIds
	 * @return array<int, string>
	 */
	public function getDepartmentTitles(array $departmentIds): array
	{
		$departmentIds = IdNormalizer::normalize($departmentIds);
		if ($departmentIds === [] || !Loader::includeModule('humanresources'))
		{
			return [];
		}

		$titles = [];
		foreach (Container::getNodeService()->findAllByIds($departmentIds) as $department)
		{
			$titles[(int)$department->id] = (string)$department->name;
		}

		return $titles;
	}

	private function getStructureId(): ?int
	{
		$structureId = (int)$this->getRootDepartment()?->structureId;

		return $structureId > 0 ? $structureId : null;
	}

	private function getNoRowCondition(): ConditionTree
	{
		return (new ConditionTree())->whereExpr(self::NO_ROW_CONDITION, []);
	}

	private function getRootDepartment(): ?Node
	{
		if (!$this->isRootDepartmentRead)
		{
			$this->rootDepartment = Loader::includeModule('humanresources')
				? Container::getNodeService()->getRootNode()
				: null
			;
			$this->isRootDepartmentRead = true;
		}

		return $this->rootDepartment;
	}
}
