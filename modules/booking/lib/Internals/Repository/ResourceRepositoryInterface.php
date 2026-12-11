<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Repository;

use Bitrix\Booking\Entity;
use Bitrix\Booking\Entity\Resource\ResourceCollection;
use Bitrix\Booking\Provider\Params\FilterInterface;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\ORM\Query\Query;

interface ResourceRepositoryInterface
{
	public function getQuery(FilterInterface|null $filter = null): Query;
	public function getList(
		int|null $limit = null,
		int|null $offset = null,
		FilterInterface $filter = null,
		array|null $sort = null,
		array|null $select = null,
		int|null $userId = null,
	): Entity\Resource\ResourceCollection;
	public function getTotal(ConditionTree|null $filter = null, int|null $userId = null): int;

	/**
	 * @return int[] Identifiers of the resources of the source type, collected before the move.
	 */
	public function changeType(int $fromTypeId, int $toTypeId): array;
	public function getById(int $id, int|null $userId = null): Entity\Resource\Resource|null;

	/**
	 * A close and a booking write cannot pass each other; outside a transaction this locks nothing.
	 *
	 * @param int[] $resourceIds
	 */
	public function lockUnavailability(array $resourceIds): void;
	public function save(Entity\Resource\Resource $resource): int;
	public function remove(int $resourceId): void;
	public function withSkus(ResourceCollection $collection): self;
	public function withSkusYandex(ResourceCollection $collection): self;
}
