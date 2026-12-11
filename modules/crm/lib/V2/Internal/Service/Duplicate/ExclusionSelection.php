<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate;

use Bitrix\Crm\Category\PermissionEntityTypeHelper;
use Bitrix\Crm\Item;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Factory;
use Bitrix\Crm\Service\UserPermissions;
use Bitrix\Crm\V2\Internal\Access\Duplicate\SearchAccess;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\ExclusionQuery;
use Bitrix\Crm\V2\Internal\Repository\Duplicate\ExclusionRepository;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\ORM\Fields\ExpressionField;

final class ExclusionSelection
{
	// Reserve one row for lookahead within the 500-row database batch.
	public const MAX_SCAN_SIZE = 499;
	private const TITLE_VALUE = 'EXCLUSION_SORT_TITLE';

	public function __construct(
		private readonly ExclusionRepository $repository = new ExclusionRepository(),
		private readonly SearchAccess $access = new SearchAccess(),
	)
	{
	}

	/** @return Item[] */
	public function read(int $userId, int $typeId, ExclusionQuery $query, ?int $bound = null, int $offset = 0): array
	{
		$factory = $this->readableFactory($userId, $typeId);
		if ($factory === null)
		{
			return [];
		}

		$parameters = $this->parameters($factory, $typeId, $query, $bound, $query->pageSize + 1, true);
		$parameters['offset'] = max(0, $offset);

		return $factory->getItemsFilteredByPermissions(
			$parameters,
			$userId,
			UserPermissions::OPERATION_READ,
		);
	}

	/** @return array{entityIds: int[], nextScanId: int, hasMore: bool} */
	public function scan(
		int $userId,
		int $typeId,
		array $filter,
		int $afterId = 0,
		int $limit = self::MAX_SCAN_SIZE,
		?int $bound = null,
		?array $entityIds = null,
	): array
	{
		if ($afterId < 0 || $limit <= 0 || $limit > self::MAX_SCAN_SIZE)
		{
			throw new \InvalidArgumentException('INVALID_ARGUMENT');
		}
		if ($entityIds === [])
		{
			return ['entityIds' => [], 'nextScanId' => $afterId, 'hasMore' => false];
		}
		$query = new ExclusionQuery($filter, cursor: $afterId > 0 ? ['entityId' => $afterId] : null);
		$factory = $this->readableFactory($userId, $typeId);
		if ($factory === null)
		{
			return ['entityIds' => [], 'nextScanId' => $afterId, 'hasMore' => false];
		}

		$items = $factory->getItemsFilteredByPermissions(
			$this->parameters($factory, $typeId, $query, $bound, $limit + 1, false, $entityIds),
			$userId,
			UserPermissions::OPERATION_READ,
		);
		$hasMore = count($items) > $limit;
		if ($hasMore)
		{
			array_pop($items);
		}
		$ids = array_map(static fn(Item $item): int => $item->getId(), $items);

		return [
			'entityIds' => $this->eligibleIds($userId, $typeId, $ids),
			'nextScanId' => $ids === [] ? $afterId : end($ids),
			'hasMore' => $hasMore,
		];
	}

	/** @param int[] $ids
	 * @return int[]
	 */
	public function eligibleIds(int $userId, int $typeId, array $ids): array
	{
		$permissions = Container::getInstance()->getUserPermissions($userId)->item();
		$permissions->startPermissionAttributesBatch();
		try
		{
			$permissions->preloadPermissionAttributes($typeId, $ids);

			return array_values(array_filter(
				$ids,
				fn(int $id): bool => $this->access->canWrite($userId, $typeId, $id),
			));
		}
		finally
		{
			$permissions->stopPermissionAttributesBatch();
		}
	}

	/** Fast UI estimate; restoration and batch preparation check exact item permissions. */
	public function countEligible(int $userId, int $typeId, ExclusionQuery $query, ?int $bound = null): int
	{
		$factory = $this->readableFactory($userId, $typeId);
		if ($factory === null)
		{
			return 0;
		}

		$parameters = $this->parameters($factory, $typeId, $query, $bound, 1, false);
		$permissionEntityTypes = (new PermissionEntityTypeHelper($typeId))->getAllPermissionEntityTypesForEntity();
		$readFilter = Container::getInstance()->getUserPermissions($userId)->itemsList()->applyAvailableItemsFilter(
			$parameters['filter'],
			$permissionEntityTypes,
			UserPermissions::OPERATION_READ,
		);

		return $factory->getItemsCountFilteredByPermissions(
			$readFilter,
			$userId,
			UserPermissions::OPERATION_UPDATE,
			$parameters['runtime'],
		);
	}

	public function countReadable(int $userId, int $typeId, ExclusionQuery $query): int
	{
		$factory = $this->readableFactory($userId, $typeId);
		if ($factory === null)
		{
			return 0;
		}

		$parameters = $this->parameters($factory, $typeId, $query, null, 1, false);

		return $factory->getItemsCountFilteredByPermissions(
			$parameters['filter'],
			$userId,
			UserPermissions::OPERATION_READ,
			$parameters['runtime'],
		);
	}

	private function readableFactory(int $userId, int $typeId): ?Factory
	{
		if (!(new SearchStorageSchema())->isTypeAvailable($typeId) || !$this->access->canRead($userId, $typeId))
		{
			return null;
		}

		return Container::getInstance()->getFactory($typeId);
	}

	private function parameters(
		Factory $factory,
		int $typeId,
		ExclusionQuery $query,
		?int $bound,
		int $limit,
		bool $withTitle,
		?array $entityIds = null,
	): array
	{
		$filter = ['@ID' => new SqlExpression($this->repository->getEntityIdsQuery($typeId, $bound)->getQuery())];
		if ($entityIds !== null)
		{
			$filter[] = ['@ID' => $entityIds];
		}
		$runtime = [];
		if ($query->sortBy === 'name' || isset($query->filter['name']))
		{
			$runtime[] = new ExpressionField(self::TITLE_VALUE, "COALESCE(%s, '')", [
				$factory->getEntityFieldNameByMap(Item::FIELD_NAME_TITLE),
			]);
		}
		if (isset($query->filter['entityId']))
		{
			$filter['=ID'] = $query->filter['entityId'];
		}
		if (isset($query->filter['name']))
		{
			$literal = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $query->filter['name']);
			$filter['%=' . self::TITLE_VALUE] = '%' . $literal . '%';
		}
		$direction = strtoupper($query->direction);
		$comparison = $query->direction === 'asc' ? '>' : '<';
		if ($query->cursor !== null)
		{
			if ($query->sortBy === 'id')
			{
				$filter[$comparison . 'ID'] = $query->cursor['entityId'];
			}
			else
			{
				$filter[] = [
					'LOGIC' => 'OR',
					[$comparison . self::TITLE_VALUE => $query->cursor['titleValue']],
					[
						'=' . self::TITLE_VALUE => $query->cursor['titleValue'],
						$comparison . 'ID' => $query->cursor['entityId'],
					],
				];
			}
		}

		return [
			'select' => $withTitle ? [Item::FIELD_NAME_ID, Item::FIELD_NAME_TITLE] : [Item::FIELD_NAME_ID],
			'filter' => $filter,
			'runtime' => $runtime,
			'order' => $query->sortBy === 'name'
				? [self::TITLE_VALUE => $direction, 'ID' => $direction]
				: ['ID' => $direction],
			'limit' => $limit,
		];
	}
}
