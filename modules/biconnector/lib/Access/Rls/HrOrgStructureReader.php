<?php

namespace Bitrix\BIConnector\Access\Rls;

use Bitrix\HumanResources\Builder\Structure\Filter\Column\IdFilter;
use Bitrix\HumanResources\Builder\Structure\Filter\NodeFilter;
use Bitrix\HumanResources\Builder\Structure\Filter\NodeMemberFilter;
use Bitrix\HumanResources\Builder\Structure\NodeMemberDataBuilder;
use Bitrix\HumanResources\Enum\DepthLevel;
use Bitrix\HumanResources\Enum\NodeActiveFilter;
use Bitrix\HumanResources\Public\Service\Container;
use Bitrix\HumanResources\Type\MemberEntityType;
use Bitrix\HumanResources\Type\NodeEntityType;
use Bitrix\Main\Loader;

/**
 * Reads the org structure through the public API of humanresources, as row conditions see it: active departments
 * and active memberships only.
 *
 * Every method returns sorted unique ids; an empty input gives an empty output. A portal without the module has
 * no org structure, so every answer is empty; a failure of the module is reported as RlsAccess::ERROR_ORG_FAILED.
 */
class HrOrgStructureReader
{
	/**
	 * @return int[] Globally active departments the user is an active member of.
	 *
	 * @throws RlsException
	 */
	public function getMemberNodeIds(int $userId): array
	{
		return $this->read(static fn(): array => Container::getNodeMemberService()
			->findAllByEntityIds(
				[$userId],
				nodeTypes: [NodeEntityType::DEPARTMENT],
				nodeActiveFilter: NodeActiveFilter::ONLY_GLOBAL_ACTIVE,
				memberActive: true,
			)
			->getNodeIds()
		);
	}

	/**
	 * @return int[] Departments the user is the head of, deputies excluded.
	 *
	 * @throws RlsException
	 */
	public function getHeadNodeIds(int $userId): array
	{
		return $this->read(static fn(): array => Container::getUserDepartmentService()
			->getDepartmentIdsWhereUserIsHead($userId)
		);
	}

	/**
	 * @param int[] $nodeIds
	 *
	 * @return int[] Globally active departments of the subtrees, the given nodes included.
	 *
	 * @throws RlsException
	 */
	public function getSubtreeNodeIds(array $nodeIds): array
	{
		if ($nodeIds === [])
		{
			return [];
		}

		return $this->read(static fn(): array => Container::getNodeService()
			->findChildrenByNodeIds(
				$nodeIds,
				nodeTypes: [NodeEntityType::DEPARTMENT],
				depthLevel: DepthLevel::FULL,
				activeFilter: NodeActiveFilter::ONLY_GLOBAL_ACTIVE,
			)
			->getIds()
		);
	}

	/**
	 * @param int[] $nodeIds
	 *
	 * @return int[] The given ids that are globally active departments.
	 *
	 * @throws RlsException
	 */
	public function filterActiveDepartmentIds(array $nodeIds): array
	{
		if ($nodeIds === [])
		{
			return [];
		}

		return $this->read(static fn(): array => Container::getNodeService()
			->findAllByIds(
				$nodeIds,
				nodeTypes: [NodeEntityType::DEPARTMENT],
				activeFilter: NodeActiveFilter::ONLY_GLOBAL_ACTIVE,
			)
			->getIds()
		);
	}

	/**
	 * @param int[] $nodeIds
	 *
	 * @return int[] Users that are active members of the nodes.
	 *
	 * @throws RlsException
	 */
	public function getMemberUserIds(array $nodeIds): array
	{
		if ($nodeIds === [])
		{
			return [];
		}

		return $this->read(static function () use ($nodeIds): array {
			// only distinct employees are needed: whole subtrees are read, so members are not built as objects
			$rows = NodeMemberDataBuilder::createWithFilter(
				new NodeMemberFilter(
					entityType: MemberEntityType::USER,
					nodeFilter: new NodeFilter(idFilter: IdFilter::fromIds(array_map('intval', $nodeIds))),
					active: true,
					withVirtualUsers: true,
				),
			)
				->prepareQuery()
				->setSelect(['ENTITY_ID'])
				->setDistinct()
				->exec();

			$userIds = [];
			while ($row = $rows->fetch())
			{
				$userIds[] = (int)$row['ENTITY_ID'];
			}

			return $userIds;
		});
	}

	/**
	 * @param \Closure(): array $query
	 *
	 * @return int[]
	 *
	 * @throws RlsException
	 */
	private function read(\Closure $query): array
	{
		if (!Loader::includeModule('humanresources'))
		{
			return [];
		}

		try
		{
			$ids = $query();
		}
		catch (\Throwable $exception)
		{
			throw new RlsException(RlsAccess::ERROR_ORG_FAILED, $exception);
		}

		$ids = array_unique(array_map('intval', $ids));
		sort($ids, SORT_NUMERIC);

		return $ids;
	}
}
