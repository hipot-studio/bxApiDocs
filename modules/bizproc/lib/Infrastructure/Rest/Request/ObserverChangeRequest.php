<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Infrastructure\Rest\Request;

use Bitrix\Rest\V3\Interaction\Request\Request;

/**
 * The input of bizproc.workflow.observer.add|delete|set. The values are checked once more by
 * {@see \Bitrix\Bizproc\Infrastructure\Rest\Service\ObserverInputValidator} on the raw JSON.
 */
final class ObserverChangeRequest extends Request
{
	public string $workflowId;
	public array $userIds;
}
