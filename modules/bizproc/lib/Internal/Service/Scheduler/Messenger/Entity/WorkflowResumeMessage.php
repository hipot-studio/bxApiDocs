<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Scheduler\Messenger\Entity;

use Bitrix\Main\Messenger\Entity\AbstractMessage;

class WorkflowResumeMessage extends AbstractMessage
{
	public readonly array $eventParameters;

	public function __construct(
		public readonly string $workflowId,
		public readonly string $eventName,
		?array $eventParameters = null,
	)
	{
		$this->eventParameters = $eventParameters ?? [];
	}

	public function jsonSerialize(): array
	{
		return [
			'workflowId' => $this->workflowId,
			'eventName' => $this->eventName,
			'eventParameters' => $this->eventParameters,
		];
	}
}
