<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Integration\HumanResources\Structure;

use Bitrix\HumanResources\Builder\Structure\Filter\Column\IdFilter;
use Bitrix\HumanResources\Builder\Structure\Filter\Column\Node\NodeTypeFilter;
use Bitrix\HumanResources\Builder\Structure\Filter\NodeFilter;
use Bitrix\HumanResources\Builder\Structure\NodeDataBuilder;
use Bitrix\HumanResources\Config\Feature;
use Bitrix\HumanResources\Enum\DepthLevel;
use Bitrix\HumanResources\Enum\Direction;
use Bitrix\HumanResources\Item\Collection\NodeCollection;
use Bitrix\HumanResources\Item\Node;
use Bitrix\HumanResources\Item\NodeMember;
use Bitrix\HumanResources\Public\Service\Container as PublicContainer;
use Bitrix\HumanResources\Public\Service\NodeMemberService as PublicNodeMemberService;
use Bitrix\HumanResources\Service\Container;
use Bitrix\HumanResources\Type\MemberEntityType;
use Bitrix\HumanResources\Type\MemberSubordinateRelationType;
use Bitrix\HumanResources\Type\NodeEntityType;
use Bitrix\HumanResources\Type\NodeSettingsAuthorityType;
use Bitrix\HumanResources\Util\StructureHelper;
use Bitrix\Main\Loader;

final class HumanResourcesStructureDirectory implements StructureDirectory
{
	/**
	 * @param \Closure(): bool|null $isModuleIncluded replaces Loader::includeModule('humanresources')
	 */
	public function __construct(private readonly ?\Closure $isModuleIncluded = null)
	{
	}

	public function isAvailable(): bool
	{
		return $this->isModuleIncluded === null
			? Loader::includeModule('humanresources')
			: (bool)($this->isModuleIncluded)()
		;
	}

	public function getNodeNames(array $nodeIds, ?StructureBranch $branch = null): array
	{
		$nodeIds = $this->normalizeIds($nodeIds);
		if (!$nodeIds || !$this->isAvailable())
		{
			return [];
		}

		$builder = $branch === null
			? NodeDataBuilder::createWithFilter(new NodeFilter(IdFilter::fromIds($nodeIds)))->setLimit(count($nodeIds))
			: NodeDataBuilder::createWithFilter(
				new NodeFilter(
					idFilter: IdFilter::fromIds($nodeIds),
					entityTypeFilter: $this->nodeTypeFilter($branch),
					direction: Direction::ROOT,
					depthLevel: DepthLevel::NONE,
				),
			)
		;

		$names = [];
		foreach ($builder->getAll() as $node)
		{
			$names[(int)$node->id] = (string)$node->name;
		}

		return $names;
	}

	public function getDescendantNodeIds(array $nodeIds, StructureBranch $branch): array
	{
		$nodeIds = $this->normalizeIds($nodeIds);
		if (!$nodeIds || !$this->isAvailable())
		{
			return [];
		}

		// Nodes of every type are read: the path from a node of the branch up to a node asked for may go
		// through a node of the other branch, and the paths are rebuilt by parentId without another query.
		$nodes = NodeDataBuilder::createWithFilter(
			new NodeFilter(
				idFilter: IdFilter::fromIds($this->withoutNestedNodes($nodeIds)),
				entityTypeFilter: null,
				direction: Direction::CHILD,
				depthLevel: DepthLevel::FULL,
			),
		)->getAll();

		/** @var array<int, Node> $byId */
		$byId = [];
		foreach ($nodes as $node)
		{
			if ($node->id !== null)
			{
				$byId[(int)$node->id] = $node;
			}
		}

		$asked = array_flip($nodeIds);
		$type = $this->nodeType($branch);
		$map = [];
		foreach ($byId as $nodeId => $node)
		{
			if ($node->type !== $type)
			{
				continue;
			}

			foreach ($this->buildPath($nodeId, $byId) as $ancestorId)
			{
				if (isset($asked[$ancestorId]))
				{
					$map[$ancestorId][] = $nodeId;
				}
			}
		}

		return $map;
	}

	/**
	 * A node below another node asked for is left out of the subtree read: it comes with the subtree of its
	 * ancestor, and reading it again would load every node below it once more.
	 *
	 * @param int[] $nodeIds
	 * @return int[]
	 */
	private function withoutNestedNodes(array $nodeIds): array
	{
		$nested = NodeDataBuilder::createWithFilter(new NodeFilter(IdFilter::fromIds($nodeIds)))
			->addFilter(
				new NodeFilter(
					idFilter: IdFilter::fromIds($nodeIds),
					direction: Direction::CHILD,
					depthLevel: DepthLevel::WITHOUT_PARENT,
				),
			)
			->setSelect(['ID'])
			->getAll()
		;

		$nestedIds = [];
		foreach ($nested as $node)
		{
			$nestedIds[(int)$node->id] = true;
		}

		return array_values(array_filter($nodeIds, static fn(int $nodeId) => !isset($nestedIds[$nodeId])));
	}

	/**
	 * @param array<int, Node> $byId
	 * @return int[] the node and its ancestors found among the nodes read
	 */
	private function buildPath(int $nodeId, array $byId): array
	{
		$path = [$nodeId];
		$current = $byId[$nodeId];
		while ($current->parentId !== null)
		{
			$parentId = (int)$current->parentId;
			if (!isset($byId[$parentId]) || in_array($parentId, $path, true))
			{
				break;
			}

			$path[] = $parentId;
			$current = $byId[$parentId];
		}

		return $path;
	}

	public function getNode(int $nodeId): ?StructureNode
	{
		if (!$this->isAvailable())
		{
			return null;
		}

		return $this->toStructureNode(Container::getNodeRepository()->getById($nodeId));
	}

	public function getRootDepartment(): ?StructureNode
	{
		if (!$this->isAvailable())
		{
			return null;
		}

		return $this->toStructureNode(StructureHelper::getRootStructureDepartment());
	}

	public function getUserNodeIds(int $userId): array
	{
		if (!$this->isAvailable())
		{
			return [];
		}

		return array_values(array_map(
			static fn(Node $node) => (int)$node->id,
			[...Container::getNodeRepository()->findAllByUserId($userId)->getItemMap()],
		));
	}

	public function getEmployeeIds(int $nodeId, bool $recursive): array
	{
		if (!$this->isAvailable())
		{
			return [];
		}

		// older humanresources versions have no light read of node employees
		if (!method_exists(PublicNodeMemberService::class, 'getEmployeeIdsByNodeIds'))
		{
			$employees = Container::getNodeMemberService()->getAllEmployees($nodeId, $recursive);

			return array_values(array_unique(array_map(
				static fn(NodeMember $member) => (int)$member->entityId,
				[...$employees->getItemMap()],
			)));
		}

		return PublicContainer::getNodeMemberService()->getEmployeeIdsByNodeIds([$nodeId], $recursive);
	}

	public function isUserSubordinate(int $headUserId, int $subUserId): bool
	{
		if (!$this->isAvailable())
		{
			return false;
		}

		$headNodes = Container::getNodeMemberRepository()->findAllByEntityIdAndEntityType(
			$headUserId,
			MemberEntityType::USER,
		);
		$subNodes = Container::getNodeMemberRepository()->findAllByEntityIdAndEntityType(
			$subUserId,
			MemberEntityType::USER,
		);

		foreach ($headNodes as $headNode)
		{
			foreach ($subNodes as $subNode)
			{
				$relation = Container::getNodeMemberService()->getMemberSubordination($headNode->id, $subNode->id);
				if ($relation === MemberSubordinateRelationType::RELATION_HIGHER)
				{
					return true;
				}
			}
		}

		return false;
	}

	public function areTeamsAvailable(): bool
	{
		if (!$this->isAvailable())
		{
			return false;
		}

		return (
			method_exists(Feature::class, 'isCrossFunctionalTeamsAvailable')
			&& method_exists(PublicContainer::class, 'getUserTeamService')
			&& Feature::instance()->isCrossFunctionalTeamsAvailable()
		);
	}

	public function getTeamHeadChains(int $userId): array
	{
		if (!$this->isAvailable())
		{
			return [];
		}

		return array_map(
			fn(NodeCollection $chain) => $this->readTeamHeads($chain),
			PublicContainer::getUserTeamService()->getTeamChainsByUserId($userId),
		);
	}

	/**
	 * @return \Generator<int, list<int>>
	 */
	private function readTeamHeads(NodeCollection $chain): \Generator
	{
		foreach ($chain as $node)
		{
			$settings = Container::getNodeSettingsService()->getBusinessProcAuthoritySettings($node->id);
			if (!$settings->has(NodeSettingsAuthorityType::TeamHead))
			{
				return;
			}

			yield (int)$node->id => array_column(StructureHelper::getNodeHeads($node), 'id');
		}
	}

	private function nodeType(StructureBranch $branch): NodeEntityType
	{
		return match ($branch)
		{
			StructureBranch::Department => NodeEntityType::DEPARTMENT,
			StructureBranch::Team => NodeEntityType::TEAM,
		};
	}

	private function nodeTypeFilter(StructureBranch $branch): NodeTypeFilter
	{
		return match ($branch)
		{
			StructureBranch::Department => NodeTypeFilter::createForDepartment(),
			StructureBranch::Team => NodeTypeFilter::fromNodeTypes([NodeEntityType::TEAM]),
		};
	}

	private function toStructureNode(?Node $node): ?StructureNode
	{
		return $node?->id === null ? null : new StructureNode((int)$node->id, (string)$node->name);
	}

	/**
	 * @return int[]
	 */
	private function normalizeIds(array $ids): array
	{
		$normalized = [];
		foreach ($ids as $id)
		{
			if ((int)$id > 0)
			{
				$normalized[] = (int)$id;
			}
		}

		return array_values(array_unique($normalized));
	}
}
