<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Rest\Request\Template\CheckList;

use Bitrix\Rest\V3\Interaction\Request\Request;

class SaveRequest extends Request
{
	public int $templateId;

	public array $items;
}
