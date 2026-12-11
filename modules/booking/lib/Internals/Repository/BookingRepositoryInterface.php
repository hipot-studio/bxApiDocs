<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Repository;

use Bitrix\Booking\Entity;
use Bitrix\Booking\Entity\Booking\BookingDeletionScenario;
use Bitrix\Booking\Entity\Booking\BookingCollection;
use Bitrix\Booking\Provider\Params\FilterInterface;
use Bitrix\Main\ORM\Query\Query;

interface BookingRepositoryInterface
{
	public function getQuery(FilterInterface|null $filter = null): Query;
	public function getList(
		int|null $limit = null,
		int|null $offset = null,
		FilterInterface|null $filter = null,
		array|null $sort = null,
		array|null $select = null,
		int|null $userId = null,
	): Entity\Booking\BookingCollection;

	/**
	 * Sku link rows of the filtered bookings, grouped by a service and a crm product row pair.
	 *
	 * @return array<int, array{skuId: int, productRowId: int|null, count: int}>
	 */
	public function getSkuUsage(FilterInterface|null $filter = null): array;

	/**
	 * $afterId continues from the previous chunk: bookings leave the resource, so an offset would skip some.
	 *
	 * @return int[]
	 */
	public function getIdsOfResourceInPeriod(
		int $resourceId,
		int $from,
		int $to,
		int|null $limit = null,
		int|null $afterId = null,
	): array;

	public function getCountOfResourceInPeriod(int $resourceId, int $from, int $to): int;

	public function getIntersectionsList(
		Entity\Booking\Booking $booking,
		int|null $userId = null,
		int|null $limit = null
	): Entity\Booking\BookingCollection;

	public function getById(
		int $id,
		int $userId = 0,
		bool $withCounters = true,
		bool $withClientsData = true,
		bool $withExternalData = true,
		bool $withSkus = true,
	): Entity\Booking\Booking|null;

	/**
	 * @param int[] $ids
	 */
	public function getByIds(
		array $ids,
		int $userId = 0,
		bool $withCounters = true,
		bool $withClientsData = true,
		bool $withExternalData = true,
		bool $withSkus = true,
	): Entity\Booking\BookingCollection;

	public function getByIdForManager(int $id): Entity\Booking\Booking|null;

	public function save(Entity\Booking\Booking $booking): int;

	public function remove(
		int $id,
		BookingDeletionScenario|null $deletionScenario = null,
	): void;

	public function withSkus(Entity\Booking\BookingCollection $collection): self;

	public function withClientData(BookingCollection $collection): self;
}
