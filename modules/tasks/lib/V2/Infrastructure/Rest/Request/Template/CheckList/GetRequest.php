<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Rest\Request\Template\CheckList;

use Bitrix\Rest\V3\Interaction\Request\Request;
use Bitrix\Rest\V3\Structure\SelectStructure;

class GetRequest extends Request
{
	public int $templateId;

	public ?SelectStructure $select = null;
}
