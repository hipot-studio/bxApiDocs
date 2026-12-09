<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\CheckList\Async\Message;

use Bitrix\Tasks\V2\Internal\Async\AbstractBaseMessage;
use Bitrix\Tasks\V2\Internal\Async\QueueId;

class SaveNotification extends AbstractBaseMessage
{
	public function __construct(
		public readonly string $operationId,
		public readonly int $taskId,
		public readonly array $taskBefore,
		public readonly array $taskAfter,
		public readonly int $updatedBy,
		public readonly string $revision,
		public readonly ?array $pushCheckList,
		public readonly bool $skipNotification,
		public readonly bool $fromAi,
		public readonly bool $sendPull,
		public readonly ?array $triggeredUser = null,
		public array $completedEffects = [],
	)
	{
	}

	protected function getQueueId(): QueueId
	{
		return QueueId::SaveCheckListNotification;
	}

	public function sendNotification(): void
	{
		$this->sendByItem($this->taskId, $this->operationId);
	}
}
