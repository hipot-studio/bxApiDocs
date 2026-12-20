<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Integration\HumanResources;

use Bitrix\HumanResources\Builder\Structure\Filter\Column\IdFilter;
use Bitrix\HumanResources\Builder\Structure\Filter\Column\Node\NodeTypeFilter;
use Bitrix\HumanResources\Builder\Structure\Filter\NodeFilter;
use Bitrix\HumanResources\Builder\Structure\NodeDataBuilder;
use Bitrix\HumanResources\Enum\DepthLevel;
use Bitrix\HumanResources\Enum\Direction;
use Bitrix\HumanResources\Type\NodeEntityType;

/**
 * Departments together with their ancestor departments, read with one query whatever the number of departments.
 * The public NodeService reads the ancestors of a single node only, hence the builder.
 */
class DepartmentAncestorsReader
{
	/**
	 * @param int[] $departmentIds
	 *
	 * @return array<int, true>
	 */
	public function readWithAncestors(array $departmentIds, ?int $structureId = null): array
	{
		$departmentIds = array_values(array_unique(array_filter(
			array_map('intval', $departmentIds),
			static fn (int $departmentId): bool => $departmentId > 0,
		)));
		if ($departmentIds === [])
		{
			return [];
		}

		// Active as findParentsByNodeId reads them: globally active nodes, no access filter.
		$ancestorIds = (new NodeDataBuilder())
			->addFilter(
				new NodeFilter(
					idFilter: IdFilter::fromIds($departmentIds),
					entityTypeFilter: NodeTypeFilter::fromNodeTypes([NodeEntityType::DEPARTMENT]),
					structureId: $structureId,
					direction: Direction::ROOT,
					depthLevel: DepthLevel::FULL,
					active: true,
				),
			)
			->getAll()
			->getIds()
		;

		return array_fill_keys($departmentIds, true) + array_fill_keys(array_map('intval', $ancestorIds), true);
	}
}
