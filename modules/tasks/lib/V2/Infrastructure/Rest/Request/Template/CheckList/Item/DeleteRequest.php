<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Rest\Request\Template\CheckList\Item;

use Bitrix\Rest\V3\Documentation\Attributes\Hidden;
use Bitrix\Rest\V3\Structure\Filtering\FilterStructure;

class DeleteRequest extends \Bitrix\Rest\V3\Interaction\Request\DeleteRequest
{
	public int $templateId;

	#[Hidden]
	public ?FilterStructure $filter = null;
}
