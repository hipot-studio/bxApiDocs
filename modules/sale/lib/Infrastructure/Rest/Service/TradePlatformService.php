<?php

declare(strict_types=1);

namespace Bitrix\Sale\Infrastructure\Rest\Service;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Rest\V3\Structure\Filtering\FilterStructure;
use Bitrix\Rest\V3\Structure\Ordering\OrderStructure;
use Bitrix\Rest\V3\Structure\PaginationStructure;
use Bitrix\Sale\Infrastructure\Rest\Dto\Mapping\TradePlatformMapper;
use Bitrix\Sale\Infrastructure\Rest\Support\FilterStructureSupport;
use Bitrix\Sale\Infrastructure\Rest\Support\LegacyQueryConverter;
use Bitrix\Sale\Infrastructure\Rest\Support\PaginationSupport;
use Bitrix\Sale\TradingPlatformTable;

/**
 * Trading platforms of the portal: sale.tradeplatform.list.
 *
 * The list is the one of the V1 controller (`Bitrix\Sale\Controller\TradePlatform`): the rows of
 * the same table under the right to read the module, in the order of the identifier unless told
 * otherwise. Platforms are read only, as in V1.
 */
final class TradePlatformService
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
		// Parity with V1 sale.tradeplatform.list: the settings of a platform, its secrets included, are
		// given out under the right to read; a key whose scope names the fields without them keeps them away.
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

		$legacyOrder = LegacyQueryConverter::orderToLegacy($order, TradePlatformMapper::COLUMN_MAP);
		$legacyOrder[self::KEY_COLUMN] ??= 'ASC';

		$rows = TradingPlatformTable::getList([
			'select' => array_values(TradePlatformMapper::COLUMN_MAP),
			'filter' => LegacyQueryConverter::convertBoolFilterValuesToYn(
				LegacyQueryConverter::filterToLegacy($filter, TradePlatformMapper::COLUMN_MAP),
				TradePlatformMapper::BOOLEAN_COLUMNS,
			),
			'order' => $legacyOrder,
			'limit' => PaginationSupport::getLimit($pagination),
			'offset' => PaginationSupport::getOffset($pagination),
		]);

		return ServiceResult::ok(['items' => $rows->fetchAll()]);
	}
}
