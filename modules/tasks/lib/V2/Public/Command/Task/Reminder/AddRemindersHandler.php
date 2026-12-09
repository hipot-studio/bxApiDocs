<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Public\Command\Task\Reminder;

use Bitrix\Tasks\V2\Internal\Entity\Task\ReminderCollection;
use Bitrix\Tasks\V2\Internal\Repository\ReminderReadRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Service\Task\ReminderService;
use RuntimeException;

final class AddRemindersHandler
{
	public function __construct(
		private readonly ReminderService $reminderService,
		private readonly ReminderReadRepositoryInterface $reminderReadRepository,
	)
	{
	}

	public function __invoke(AddRemindersCommand $command): ReminderCollection
	{
		$ids = $this->reminderService->addMulti($command->reminders);
		$savedById = [];
		foreach ($this->reminderReadRepository->getByIds($ids) as $reminder)
		{
			$savedById[$reminder->getId()] = $reminder;
		}

		$reminders = [];
		foreach ($ids as $id)
		{
			$reminders[] = $savedById[(int)$id]
				?? throw new RuntimeException('Failed to read saved reminder')
			;
		}

		return new ReminderCollection(...$reminders);
	}
}
