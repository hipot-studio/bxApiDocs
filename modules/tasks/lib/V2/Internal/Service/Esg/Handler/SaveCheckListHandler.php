<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Esg\Handler;

use Bitrix\Tasks\V2\Internal\Integration\Im\ChatNotificationInterface;
use Bitrix\Tasks\V2\Internal\Integration\Pull\Push\Service as PullService;
use Bitrix\Tasks\V2\Internal\Repository\UserRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Service\Esg\Detector\ChecklistOperationDetector;
use Bitrix\Tasks\V2\Internal\Service\Esg\Detector\ChecklistOperationGrouper;
use Bitrix\Tasks\V2\Internal\Logger;
use Bitrix\Tasks\V2\Internal\Service\CheckList\Async\Message\SaveNotification;
use Bitrix\Tasks\V2\Public\Command\CheckList\SaveCheckListCommand;

class SaveCheckListHandler
{
	public function __construct(
		private readonly UserRepositoryInterface $userRepository,
		ChatNotificationInterface $chatNotification,
		ChecklistOperationDetector $operationDetector,
		ChecklistOperationGrouper $operationGrouper,
		Logger $logger,
		private readonly PullService $pullService,
	)
	{
	}

	public function handle(SaveCheckListCommand $command): void
	{
		$taskId = $command->task->getId();
		if ($taskId === null)
		{
			return;
		}

		$triggeredUser = $command->skipNotification
			? null
			: $this->userRepository->getByIds([$command->updatedBy])->findOneById($command->updatedBy)?->toArray();
		$sendPull = $command->pushCheckList !== null
			&& $command->revision !== null
			&& $this->pullService->isEnabled();

		(new SaveNotification(
			operationId: bin2hex(random_bytes(16)),
			taskId: $taskId,
			taskBefore: $command->taskBeforeUpdate?->toArray() ?? ['id' => $taskId, 'checklist' => []],
			taskAfter: $command->task->toArray(),
			updatedBy: $command->updatedBy,
			revision: $command->revision ?? '',
			pushCheckList: $command->pushCheckList?->toArray(),
			skipNotification: $command->skipNotification,
			fromAi: $command->fromAi,
			sendPull: $sendPull,
			triggeredUser: $triggeredUser,
		))->sendNotification();
	}
}
