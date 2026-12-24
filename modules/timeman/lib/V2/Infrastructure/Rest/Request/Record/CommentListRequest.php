<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Infrastructure\Rest\Request\Record;

use Bitrix\Main\Validation\Rule\NotEmpty;
use Bitrix\Rest\V3\Interaction\Request\ListRequest;
use Bitrix\Rest\V3\Structure\Filtering\FilterStructure;

/**
 * The filter names the workday records by recordId, one by "=" or a list by "in". The field is required by the
 * mapper: #[FilterRequired] counts equalities only, so it would refuse a list, the form the relation of comments
 * asks in.
 *
 * @see \Bitrix\Timeman\V2\Infrastructure\Rest\Dto\Mapping\CommentMapper::mapQuery()
 */
class CommentListRequest extends ListRequest
{
	#[NotEmpty]
	public ?FilterStructure $filter = null;
}
