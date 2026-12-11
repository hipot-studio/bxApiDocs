<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Relation;

use Bitrix\Crm\Restriction\RestrictionManager;
use Bitrix\Crm\Service\Container;

final class ParentRelationAvailability
{
	/** @var array<string, int[]> */
	private array $cache = [];

	/**
	 * @return int[] ids of the parent types in the order of the parent relations of the child type
	 */
	public function getAvailableParentEntityTypeIds(int $childEntityTypeId, ?int $userId = null): array
	{
		$container = Container::getInstance();
		$userId ??= $container->getContext()->getUserId();

		$cacheKey = $childEntityTypeId . '_' . $userId;
		if (isset($this->cache[$cacheKey]))
		{
			return $this->cache[$cacheKey];
		}

		$userPermissions = $container->getUserPermissions($userId);
		$toolsManager = $container->getIntranetToolsManager();
		$dynamicTypesLimit = RestrictionManager::getDynamicTypesLimitRestriction();

		$result = [];
		foreach ($container->getRelationManager()->getParentRelations($childEntityTypeId) as $relation)
		{
			if ($relation->isPredefined())
			{
				continue;
			}

			$parentEntityTypeId = $relation->getParentEntityTypeId();
			if (
				$container->getFactory($parentEntityTypeId) === null
				|| !$userPermissions->entityType()->canReadItems($parentEntityTypeId)
				|| !$toolsManager->checkEntityTypeAvailability($parentEntityTypeId)
				|| $dynamicTypesLimit->isUpdateItemRestricted($parentEntityTypeId)
			)
			{
				continue;
			}

			$result[] = $parentEntityTypeId;
		}

		$this->cache[$cacheKey] = $result;

		return $result;
	}
}
