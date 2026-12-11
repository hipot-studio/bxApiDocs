<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Request\Activity;

use Bitrix\Crm\V2\Infrastructure\Rest\Request\Structure\ActivityBindingListFilterStructure;
use Bitrix\Rest\V3\Interaction\Request\OffsetPaginatedListRequest;
use Bitrix\Rest\V3\Interaction\Request\Request;
use Bitrix\Rest\V3\Structure\PaginationStructure;

/**
 * `crm.activity.binding.list`: the activity whose bindings to answer, named by the filter.
 *
 * The answer is the whole set of the activity, so there is neither a select nor an order. The page is the one a
 * list of REST takes and is accepted for that reason only: the set is never cut by it.
 */
final class ListActivityBindingRequest extends Request implements OffsetPaginatedListRequest
{
	public ActivityBindingListFilterStructure $filter;

	public ?PaginationStructure $pagination = null;
}
