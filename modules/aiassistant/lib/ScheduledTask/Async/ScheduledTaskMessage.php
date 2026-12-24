<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\ScheduledTask\Async;

use Bitrix\Main\Messenger\Entity\AbstractMessage;
use Bitrix\Main\Messenger\Entity\ProcessingParam\ItemIdParam;

class ScheduledTaskMessage extends AbstractMessage
{
	public function __construct(public readonly int $runId)
	{
	}

	public function sendToQueue(): void
	{
		$this->send(QueueId::Execute->value, [new ItemIdParam((string)$this->runId)]);
	}
}
