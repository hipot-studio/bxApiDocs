<?php

declare(strict_types=1);

namespace Bitrix\Rest\Infrastructure\Rest\Request\Application;

use Bitrix\Rest\V3\Interaction\Request\Request;
use Bitrix\Rest\V3\Structure\FieldsStructure;

class UpdatePersonalAppRequest extends Request
{
	public string $id;

	public FieldsStructure $fields;
}
