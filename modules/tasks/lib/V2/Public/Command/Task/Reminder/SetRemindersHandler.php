<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Public\Command\Task\Reminder;

use Bitrix\Tasks\V2\Internal\Service\Consistency\ConsistencyResolverInterface;
use Bitrix\Tasks\V2\Internal\Service\Task\ReminderService;

class SetRemindersHandler
{
	public function __construct(
		private readonly ReminderService $reminderService,
		private readonly ConsistencyResolverInterface $consistencyResolver,
	)
	{

	}

	public function __invoke(SetRemindersCommand $command): void
	{
		if ($command->useConsistency)
		{
			$this->consistencyResolver->resolve('task.reminder')->wrap(
				fn() => $this->updateReminders($command),
			);
		}
		else
		{
			$this->updateReminders($command);
		}
	}

	private function updateReminders(SetRemindersCommand $command): void
	{
		$reminders = $command->reminders->cloneWith(['userId' => $command->userId, 'taskId' => $command->taskId]);

		$this->reminderService->replaceMulti($command->taskId, $command->userId, $reminders);
	}
}
