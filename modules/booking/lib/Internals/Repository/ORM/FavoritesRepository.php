<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Repository\ORM;

use Bitrix\Booking\Entity\Favorites\Favorites;
use Bitrix\Booking\Entity\Favorites\FavoritesType;
use Bitrix\Booking\Entity\Resource\Resource;
use Bitrix\Booking\Entity\Resource\ResourceCollection;
use Bitrix\Booking\Internals\Container;
use Bitrix\Booking\Internals\Exception\Exception;
use Bitrix\Booking\Internals\Model\FavoritesTable;
use Bitrix\Booking\Internals\Model\ResourceTable;
use Bitrix\Booking\Internals\Repository\FavoritesRepositoryInterface;
use Bitrix\Booking\Internals\Repository\ORM\Mapper\FavoritesMapper;
use Bitrix\Booking\Internals\Repository\ORM\Mapper\ResourceMapper;
use Bitrix\Booking\Internals\Repository\ResourceOrderRepositoryInterface;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\ORM\Query\Query;

class FavoritesRepository implements FavoritesRepositoryInterface
{
	private ResourceMapper $resourceMapper;
	private ResourceOrderRepositoryInterface $resourceOrderRepository;

	public function __construct(FavoritesMapper $mapper)
	{
		$this->resourceMapper = Container::getResourceRepositoryMapper();
		$this->resourceOrderRepository = Container::getResourceOrderRepository();
	}

	public function getList(int $managerId): Favorites
	{
		$ormResourceCollection = ResourceTable::query()
			->setSelect([
				'*',
				'TYPE',
				'DATA',
				'SETTINGS',
				'NOTIFICATION_SETTINGS',
				'ENTITIES',
				'SKUS',
			])
			->where($this->buildVisibleResourcesFilter($managerId))
			->exec()
			->fetchCollection()
		;

		$resources = [];
		foreach ($ormResourceCollection as $ormResource)
		{
			$resources[] = $this->resourceMapper->convertFromOrm($ormResource);
		}

		return (new Favorites())
			->setResources(new ResourceCollection(...$this->applyPersonalOrder($managerId, $resources)))
			->setManagerId($managerId)
		;
	}

	public function getVisibleResourceIds(int $managerId, array|null $resourceIds = null): array
	{
		if ($resourceIds === [])
		{
			return [];
		}

		$query = ResourceTable::query()
			->setSelect(['ID'])
			->where($this->buildVisibleResourcesFilter($managerId))
		;

		if ($resourceIds !== null)
		{
			$query->whereIn('ID', $resourceIds);
		}

		$rows = $query->exec()->fetchAll();

		return array_map(static fn(array $row): int => (int)$row['ID'], $rows);
	}

	public function removePrimary(int $managerId, array $resourcesIds): void
	{
		if (empty($resourcesIds))
		{
			return;
		}

		FavoritesTable::deleteByFilter([
			'=MANAGER_ID' => $managerId,
			'@RESOURCE_ID' => $resourcesIds,
		]);

		FavoritesTable::insertIgnoreMulti(
			array_map(
				static fn(int $resourceId) => [
					'MANAGER_ID' => $managerId,
					'RESOURCE_ID' => $resourceId,
					'TYPE' => FavoritesType::Removed->value,
				],
				$resourcesIds,
			),
		);
	}

	public function removeSecondary(int $managerId, array $resourcesIds): void
	{
		if (empty($resourcesIds))
		{
			return;
		}

		FavoritesTable::deleteByFilter([
			'=MANAGER_ID' => $managerId,
			'@RESOURCE_ID' => $resourcesIds,
		]);
	}

	public function addPrimary(int $managerId, array $resourceIds): void
	{
		if (empty($resourceIds))
		{
			return;
		}

		FavoritesTable::deleteByFilter([
			'=MANAGER_ID' => $managerId,
			'@RESOURCE_ID' => $resourceIds,
		]);
	}

	public function addSecondary(int $managerId, array $resourceIds): void
	{
		if (empty($resourceIds))
		{
			return;
		}

		FavoritesTable::deleteByFilter([
			'=MANAGER_ID' => $managerId,
			'@RESOURCE_ID' => $resourceIds,
		]);

		$result = FavoritesTable::addMulti(
			array_map(
				static fn(int $resourceId) => [
					'MANAGER_ID' => $managerId,
					'RESOURCE_ID' => $resourceId,
					'TYPE' => FavoritesType::Added->value,
				],
				$resourceIds,
			),
			true
		);
		if (!$result->isSuccess())
		{
			throw new Exception($result->getErrors()[0]->getMessage());
		}
	}

	public function filterSecondary(array $resourceIds, array $primaryResourceIds): array
	{
		if (empty($primaryResourceIds))
		{
			return $resourceIds;
		}

		return array_filter($resourceIds, function($resourceId) use ($primaryResourceIds) {
			return !in_array($resourceId, $primaryResourceIds);
		});
	}

	public function pushPrimary(array $resourceIds): void
	{
		if (empty($resourceIds))
		{
			return;
		}

		FavoritesTable::deleteByFilter([
			'@RESOURCE_ID' => $resourceIds,
		]);
	}

	/**
	 * Sorting lives here and not in the query on purpose. The weightless rows would fall out in a
	 * different order on MySQL and on PostgreSQL, the collection is materialized in full anyway, and
	 * ResourceCollection cannot be reordered afterwards - rebuilding it would drop its primary.
	 *
	 * @param Resource[] $resources
	 * @return Resource[]
	 */
	private function applyPersonalOrder(int $managerId, array $resources): array
	{
		$orderedIds = $this->resourceOrderRepository->getResourceIds($managerId);
		$position = array_flip($orderedIds);

		$ranked = [];
		$unranked = [];

		foreach ($resources as $resource)
		{
			$resourceId = $resource->getId();

			if (isset($position[$resourceId]))
			{
				$ranked[$position[$resourceId]] = $resource;
			}
			else
			{
				$unranked[$resourceId] = $resource;
			}
		}

		ksort($ranked);
		ksort($unranked);

		return array_merge(array_values($ranked), array_values($unranked));
	}

	private function buildVisibleResourcesFilter(int $managerId): ConditionTree
	{
		$addedResourceQuery = FavoritesTable::query()
			->setSelect(['RESOURCE_ID'])
			->where('TYPE', FavoritesType::Added->value)
			->where('MANAGER_ID', '=', $managerId)
			->getQuery()
		;

		$removedResourceQuery = FavoritesTable::query()
			->setSelect(['RESOURCE_ID'])
			->where('TYPE', FavoritesType::Removed->value)
			->where('MANAGER_ID', '=', $managerId)
			->getQuery()
		;

		return Query::filter()
			->where(Query::filter()
				->logic('OR')
				->where(Query::filter()
					->logic('AND')
					->where('IS_MAIN', '=', 'Y')
					->whereNotIn('ID', new SqlExpression($removedResourceQuery))
				)
				->where(Query::filter()
					->logic('AND')
					->where('IS_MAIN', '=', 'N')
					->whereIn('ID', new SqlExpression($addedResourceQuery))
				)
			)
			->where('DATA.IS_DELETED', '=', 'N')
		;
	}
}
