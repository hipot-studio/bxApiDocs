<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Infrastructure\Rest\V3\Request;

use Bitrix\Rest\V3\Interaction\Request\Request;
use Bitrix\Rest\V3\Structure\FieldsStructure;

final class UpdateScheduledTaskRequest extends Request
{
	public int $id;
	public int $expectedVersion;
	public FieldsStructure $fields;
}
