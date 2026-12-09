<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Infrastructure\Rest\Dto;

use Bitrix\Rest\V3\Dto\Dto;

/**
 * Schema of a workflow observer for the standard field.list and field.get methods; responses do not use it.
 */
final class WorkflowObserverDto extends Dto
{
	public string $workflowId;

	public int $userId;
}
