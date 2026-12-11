<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Integration\Im;

use Bitrix\Tasks\V2\Internal\Entity;
use Bitrix\Tasks\V2\Internal\Result\Result;

interface ForumCommentsMessageRetrySchedulerInterface
{
	public function notifyNewChat(Entity\Task $task): Result;

	public function schedule(int $taskId, int $chatId, array $scanState = []): bool;

	public function scheduleLocked(int $taskId, int $chatId, array $scanState = []): bool;
}
