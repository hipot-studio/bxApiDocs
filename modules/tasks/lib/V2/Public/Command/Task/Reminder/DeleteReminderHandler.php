<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Public\Command\Task\Reminder;

use Bitrix\Tasks\V2\Internal\Service\Task\ReminderService;

class DeleteReminderHandler
{
	public function __construct(
		private readonly ReminderService $reminderService,
	)
	{

	}

	public function __invoke(DeleteReminderCommand $command): void
	{
		$this->reminderService->delete(
			$command->id,
			$command->scope,
			$command->occurrenceId,
			$command->expectedSeriesVersion,
		);
	}
}
