<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Task;

interface TaskChatAvatarRetrySchedulerInterface
{
	public function scheduleRetry(int $taskId, int $chatId): bool;
}
