<?php

declare(strict_types=1);

namespace Bitrix\Sign\Rest\V3\Request\B2e;

use Bitrix\Rest\V3\Structure\PaginationStructure;
use Bitrix\Sign\Rest\V3\Request\SignRestRequest;

/**
 * Input of sign.b2e.template.list: a page only. The list has no select, filter or order,
 * so such keys are refused instead of being silently ignored.
 */
final class ListTemplatesRequest extends SignRestRequest
{
	public ?PaginationStructure $pagination = null;

	protected static function getNestedShapes(): array
	{
		return [
			'pagination' => ['limit' => 'int', 'offset' => 'int', 'page' => 'int'],
		];
	}
}
