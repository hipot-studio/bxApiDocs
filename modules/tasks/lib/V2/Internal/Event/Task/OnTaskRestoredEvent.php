<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Event\Task;

use Bitrix\Tasks\V2\Internal\Entity;
use Bitrix\Tasks\V2\Internal\EventDispatcher\ListenBy;
use Bitrix\Tasks\V2\Internal\EventHandler\Task\OnTaskRestored;

#[ListenBy(
	OnTaskRestored\NotifyChat::class,
	OnTaskRestored\RebuildExpiredSoonTriggerSchedule::class,
)]
class OnTaskRestoredEvent
{
	public function __construct(
		public readonly Entity\Task $task,
		public readonly Entity\User $triggeredBy,
	)
	{
	}
}
