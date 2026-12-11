<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Controller\Copy;

use Bitrix\Tasks\V2\Infrastructure\Controller\BaseController;
use Bitrix\Tasks\V2\Infrastructure\Controller\Response\CheckList\SaveCheckListResponse;
use Bitrix\Tasks\V2\Internal\Access\CheckList\Permission;
use Bitrix\Tasks\V2\Internal\Access\Task;
use Bitrix\Tasks\V2\Internal\Entity;
use Bitrix\Tasks\V2\Internal\Service\CheckList\Copy\CopySource;
use Bitrix\Tasks\V2\Public\Command\CheckList\SaveCheckListCommand;
use Bitrix\Tasks\V2\Public\Provider\CheckListProvider;

class CheckList extends BaseController
{
	/**
	 * @ajaxAction tasks.V2.Copy.CheckList.copy
	 */
	public function copyAction(
		#[Permission\Save]
		Entity\Task $task,
		#[Task\Permission\Read]
		Entity\Task $sourceTask,
		int $sourceCheckListId,
		CheckListProvider $checkListProvider,
		bool $skipNotification = false,
		?string $baseRevision = null,
	): ?array
	{
		$result = (new SaveCheckListCommand(
			task: $task,
			updatedBy: $this->userId,
			useConsistency: true,
			skipNotification: $skipNotification,
			baseRevision: $baseRevision,
			strictV2: true,
			copySource: new CopySource(
				type: Entity\CheckList\Type::Task,
				entityId: (int)$sourceTask->getId(),
				checkListId: $sourceCheckListId,
			),
		))->run();

		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return (new SaveCheckListResponse(
			result: $result,
			taskId: (int)$task->getId(),
			userId: $this->userId,
			checkListProvider: $checkListProvider,
		))->toArray();
	}
}
