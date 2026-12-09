<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Integration\HumanResources\Structure;

use Bitrix\HumanResources\Compatibility\Utils\DepartmentBackwardAccessCode;
use Bitrix\HumanResources\Enum\DepthLevel;
use Bitrix\HumanResources\Enum\NodeActiveFilter;
use Bitrix\HumanResources\Item\Node;
use Bitrix\HumanResources\Public\Service\Container as PublicContainer;
use Bitrix\HumanResources\Service\Container;
use Bitrix\HumanResources\Type\NodeEntityType;
use Bitrix\Main\Loader;

final class HumanResourcesLegacyDepartmentMap implements LegacyDepartmentMap
{
	/** @var array<int, StructureNode|false> department number => node, false for a department without one; memoized for the request */
	private static array $nodes = [];

	/**
	 * @param \Closure(): bool|null $isModuleIncluded replaces Loader::includeModule('humanresources')
	 */
	public function __construct(private readonly ?\Closure $isModuleIncluded = null)
	{
	}

	public static function resetNodeCache(): void
	{
		self::$nodes = [];
	}

	public function isAvailable(): bool
	{
		return $this->isModuleIncluded ? (bool)($this->isModuleIncluded)() : Loader::includeModule('humanresources');
	}

	public function findNodeByAccessCode(string $accessCode): ?StructureNode
	{
		if (!$this->isAvailable())
		{
			return null;
		}

		return $this->toStructureNode(Container::getNodeRepository()->getByAccessCode($accessCode));
	}

	public function findNodeByDepartmentId(int $departmentId): ?StructureNode
	{
		if (!$this->isAvailable())
		{
			return null;
		}

		if (!array_key_exists($departmentId, self::$nodes))
		{
			self::$nodes[$departmentId] = $this->toStructureNode($this->getDepartmentNode($departmentId)) ?? false;
		}

		return self::$nodes[$departmentId] ?: null;
	}

	public function findNodesByDepartmentIds(array $departmentIds): array
	{
		$departmentIds = array_values(array_unique(array_filter(
			array_map('intval', $departmentIds),
			static fn(int $id) => $id > 0,
		)));
		if (!$departmentIds || !$this->isAvailable())
		{
			return [];
		}

		$unknownIds = array_values(array_filter(
			$departmentIds,
			static fn(int $id) => !array_key_exists($id, self::$nodes),
		));
		if ($unknownIds)
		{
			$found = $this->queryNodesByDepartmentIds($unknownIds);
			foreach ($unknownIds as $departmentId)
			{
				self::$nodes[$departmentId] = $found[$departmentId] ?? false;
			}
		}

		$nodesByDepartmentId = [];
		foreach ($departmentIds as $departmentId)
		{
			if (self::$nodes[$departmentId])
			{
				$nodesByDepartmentId[$departmentId] = self::$nodes[$departmentId];
			}
		}

		return $nodesByDepartmentId;
	}

	public function getDepartmentChain(int $departmentId): array
	{
		if (!$this->isAvailable())
		{
			return [];
		}

		$node = $this->getDepartmentNode($departmentId);
		if (!$node)
		{
			return [];
		}

		$chain = [];
		foreach (Container::getNodeRepository()->getParentOf($node, DepthLevel::FULL) as $parent)
		{
			$idByAccessCode = DepartmentBackwardAccessCode::extractIdFromCode($parent->accessCode);
			if ($idByAccessCode !== null)
			{
				$chain[] = $idByAccessCode;
			}
		}

		return $chain;
	}

	public function getDepartmentNames(array $departmentIds): array
	{
		if (!$departmentIds || !$this->isAvailable())
		{
			return [];
		}

		$codes = array_map(
			static fn($id) => DepartmentBackwardAccessCode::makeById((int)$id),
			$departmentIds,
		);

		$names = [];
		foreach (Container::getNodeRepository()->findAllByAccessCodes($codes) as $node)
		{
			$departmentId = DepartmentBackwardAccessCode::extractIdFromCode($node->accessCode);
			if ($departmentId !== null)
			{
				$names[$departmentId] = (string)$node->name;
			}
		}

		return $names;
	}

	public function getDepartmentHeadId(int $departmentId): ?int
	{
		if (!$this->isAvailable())
		{
			return null;
		}

		$node = $this->getDepartmentNode($departmentId);
		if (!$node)
		{
			return null;
		}

		$head = current(Container::getNodeMemberService()->getDefaultHeadRoleEmployees($node->id)->getItemMap());
		$headId = $head->entityId ?? null;

		return $headId === null ? null : (int)$headId;
	}

	/**
	 * @param list<int> $departmentIds
	 * @return array<int, StructureNode> department number => node
	 */
	private function queryNodesByDepartmentIds(array $departmentIds): array
	{
		// the same reach as the single lookup: every node type, inactive nodes included
		$nodes = PublicContainer::getNodeService()->findAllByAccessCodes(
			accessCodes: array_map(DepartmentBackwardAccessCode::makeById(...), $departmentIds),
			nodeTypes: NodeEntityType::cases(),
			activeFilter: NodeActiveFilter::ALL,
		);

		$nodesByDepartmentId = [];
		foreach ($nodes as $node)
		{
			$departmentId = DepartmentBackwardAccessCode::extractIdFromCode($node->accessCode);
			$structureNode = $this->toStructureNode($node);
			if ($departmentId === null || $structureNode === null)
			{
				continue;
			}

			$known = $nodesByDepartmentId[$departmentId] ?? null;
			if ($known === null || $structureNode->id < $known->id)
			{
				$nodesByDepartmentId[$departmentId] = $structureNode;
			}
		}

		return $nodesByDepartmentId;
	}

	private function getDepartmentNode(int $departmentId): ?Node
	{
		return Container::getNodeRepository()->getByAccessCode(DepartmentBackwardAccessCode::makeById($departmentId));
	}

	private function toStructureNode(?Node $node): ?StructureNode
	{
		return $node?->id === null ? null : new StructureNode((int)$node->id, (string)$node->name);
	}
}
