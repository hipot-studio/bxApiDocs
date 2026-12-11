<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Rest\Request\Template\Relation\Related;

use Bitrix\Rest\V3\Documentation\Attributes\Hidden;
use Bitrix\Rest\V3\Structure\Filtering\FilterStructure;
use Bitrix\Rest\V3\Structure\Ordering\OrderStructure;
use Bitrix\Rest\V3\Structure\PaginationStructure;

class ListRequest extends \Bitrix\Rest\V3\Interaction\Request\ListRequest
{
	public int $templateId;

	#[Hidden]
	public ?FilterStructure $filter = null;

	#[Hidden]
	public ?OrderStructure $order = null;

	public ?PaginationStructure $pagination = null;
}
