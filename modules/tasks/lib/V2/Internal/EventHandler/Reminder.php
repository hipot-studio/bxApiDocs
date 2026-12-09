<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\EventHandler;

use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Entity\Task;
use Bitrix\Tasks\V2\Internal\Service\Reminder\ReminderLifecycleService;

final class Reminder
{
	public static function onTaskUpdate(Task $before, Task $after, ?int $changedAt = null): void
	{
		Container::getInstance()
			->get(ReminderLifecycleService::class)
			->onTaskUpdate($before, $after, $changedAt)
		;
	}
}
