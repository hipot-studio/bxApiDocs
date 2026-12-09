<?php

declare(strict_types=1);

namespace Bitrix\Sale\Infrastructure\Rest\Service;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Rest\V3\Structure\Filtering\FilterStructure;
use Bitrix\Rest\V3\Structure\Ordering\OrderStructure;
use Bitrix\Rest\V3\Structure\PaginationStructure;
use Bitrix\Sale\Infrastructure\Rest\Dto\Mapping\TradeBindingMapper;
use Bitrix\Sale\Infrastructure\Rest\Support\FilterStructureSupport;
use Bitrix\Sale\Infrastructure\Rest\Support\LegacyQueryConverter;
use Bitrix\Sale\Infrastructure\Rest\Support\PaginationSupport;
use Bitrix\Sale\Registry;
use Bitrix\Sale\TradeBindingCollection;

/**
 * Bindings of orders to trading platforms: sale.tradebinding.list.
 *
 * The list is the one of the V1 controller (`Bitrix\Sale\Controller\TradeBinding`): the bindings of
 * every order, read through the collection of the order registry, under the right to read the
 * module, in the order of the identifier unless told otherwise. A binding is written with its order,
 * as in V1, so the resource only lists them.
 */
final class TradeBindingService
{
	/** The column of the key of a row: the order of a list always ends with it. */
	private const KEY_COLUMN = 'ID';

	public function __construct(
		private readonly AccessSupport $accessSupport,
	)
	{
	}

	public function list(
		?FilterStructure $filter = null,
		?OrderStructure $order = null,
		?PaginationStructure $pagination = null,
	): Result
	{
		$access = $this->accessSupport->ensureModuleRead();
		if (!$access->isSuccess())
		{
			return $access;
		}

		if (!PaginationSupport::isLimitAcceptable($pagination))
		{
			return ServiceResult::validation(new Error('The pagination limit must be a positive number'));
		}

		$unsupported = FilterStructureSupport::findUnsupportedSemantics($filter);
		if ($unsupported !== null)
		{
			return ServiceResult::validation($unsupported);
		}

		// The filter is one conjunction, so an empty `in` list leaves it unsatisfiable.
		if (FilterStructureSupport::hasEmptyInCondition($filter))
		{
			return ServiceResult::ok(['items' => []]);
		}

		$legacyOrder = LegacyQueryConverter::orderToLegacy($order, TradeBindingMapper::COLUMN_MAP);
		$legacyOrder[self::KEY_COLUMN] ??= 'ASC';

		$registry = Registry::getInstance(Registry::REGISTRY_TYPE_ORDER);
		/** @var class-string<TradeBindingCollection> $collectionClass */
		$collectionClass = $registry->get(Registry::ENTITY_TRADE_BINDING_COLLECTION);

		$rows = $collectionClass::getList([
			'select' => TradeBindingMapper::getSelect(),
			'filter' => LegacyQueryConverter::filterToLegacy($filter, TradeBindingMapper::COLUMN_MAP),
			'order' => $legacyOrder,
			'limit' => PaginationSupport::getLimit($pagination),
			'offset' => PaginationSupport::getOffset($pagination),
		]);

		return ServiceResult::ok(['items' => $rows->fetchAll()]);
	}
}
