<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Infrastructure\Rest\Request;

use Bitrix\Rest\V3\Interaction\Request\Request;

/**
 * The input of bizproc.workflow.observer.list: a plain request, not a ListRequest - the answer has no paging.
 */
final class ObserverListRequest extends Request
{
	public string $workflowId;
}
