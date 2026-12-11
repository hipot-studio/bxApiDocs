<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Rest\Request\Template\Task;

class AddRequest extends \Bitrix\Rest\V3\Interaction\Request\AddRequest
{
	public int $templateId;

	public bool $withSubTasks = false;

	public bool $view = false;
}
