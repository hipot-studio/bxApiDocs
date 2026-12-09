<?php

declare(strict_types=1);

namespace Bitrix\Catalog\Internal\Service\Rest;

use Bitrix\Catalog\Infrastructure\Rest\Dto\StoreProductDto;
use Bitrix\Catalog\Infrastructure\Rest\Repository\CatalogOrmRepository;
use Bitrix\Catalog\Infrastructure\Rest\Support\FilterStructureSupport;
use Bitrix\Main\Result;
use Bitrix\Rest\V3\Structure\Filtering\FilterStructure;
use Bitrix\Rest\V3\Structure\Ordering\OrderStructure;
use Bitrix\Rest\V3\Structure\PaginationStructure;
use Bitrix\Rest\V3\Structure\SelectStructure;

/**
 * Read-only stock service. As in the Engine controller, the rows are not narrowed by the rights on
 * a particular store: narrowing only one of get / list would let the stock of an unreachable store
 * be probed by id.
 */
final readonly class StoreProductService
{
	private CatalogOrmRepository $repository;

	public function __construct(
		private AccessSupport $accessSupport,
	)
	{
		$this->repository = new CatalogOrmRepository(StoreProductDto::class);
	}

	public function get(int $id, ?SelectStructure $select = null): Result
	{
		$access = $this->accessSupport->ensureEntityRead();
		if (!$access->isSuccess())
		{
			return $access;
		}

		$entity = $this->repository->getEntityById($id, $select);
		if ($entity === null)
		{
			return ServiceResult::notFound($id);
		}

		return ServiceResult::success(['item' => $this->repository->mapEntity($entity)]);
	}

	/**
	 * A full export is cheaper as a keyset walk — `filter: {id: {gt: lastSeenId}}` with
	 * `order: {id: asc}` and a modest page size — than as a growing offset: a deep offset makes the
	 * database read and skip every preceding row of this table.
	 */
	public function list(
		?SelectStructure $select,
		?FilterStructure $filter,
		?OrderStructure $order,
		?PaginationStructure $pagination,
	): Result
	{
		$access = $this->accessSupport->ensureEntityRead();
		if (!$access->isSuccess())
		{
			return $access;
		}

		$unsupportedFilter = FilterStructureSupport::findUnsupportedSemantics($filter);
		if ($unsupportedFilter !== null)
		{
			return ServiceResult::validation($unsupportedFilter);
		}

		return ServiceResult::success([
			'items' => $this->repository->getAll($select, $filter, $order, $pagination),
		]);
	}
}
