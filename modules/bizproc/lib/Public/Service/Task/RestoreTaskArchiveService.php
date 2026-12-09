<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\Task;

use Bitrix\Bizproc\Internal\Repository\TaskArchiveRepository\RestoreTaskArchiveRepository;
use Bitrix\Bizproc\Workflow\Task\TaskTable;
use Bitrix\Bizproc\Workflow\Task\TaskUserTable;
use Bitrix\Main\ORM\Data\AddStrategy\InsertIgnore;
use Bitrix\Main\Type\DateTime;

class RestoreTaskArchiveService
{
	/**
	 * A DESCRIPTION is a text column (up to 64 KB, up to 128 KB escaped): 25 rows stay below
	 * the 4 MB max_allowed_packet of MySQL 5.6.
	 */
	private const INSERT_BATCH_SIZE = 25;

	private RestoreTaskArchiveRepository $repository;

	public function __construct()
	{
		$this->repository = new RestoreTaskArchiveRepository();
	}

	public function restoreChunk(int $archiveId, string $workflowId, string $tasksData, int $chunkSize): int
	{
		$remainingIds = $this->repository->getTaskIdsByArchiveId($archiveId, $chunkSize + 1);
		if (empty($remainingIds))
		{
			$this->repository->deleteArchive($archiveId);

			return 0;
		}

		$unArchiveService = new UnArchiveTaskService($tasksData);
		$allSorted = $unArchiveService->getTasks(sort: ['MODIFIED' => SORT_ASC], raw: true);

		$remainingSet = array_flip($remainingIds);
		$remaining = array_filter(
			$allSorted,
			static fn($task) => isset($remainingSet[$task[ArchiveTaskService::TASK_ID]]),
		);
		$chunk = array_slice($remaining, 0, $chunkSize, true);

		if (empty($chunk))
		{
			$this->repository->deleteArchive($archiveId);

			return 0;
		}

		$this->insertTasks($chunk, $workflowId);

		$taskIds = array_map(
			static fn($task) => (int)$task[ArchiveTaskService::TASK_ID],
			$chunk,
		);
		$this->repository->deleteTaskLinks($archiveId, $taskIds);

		if (count($chunk) >= count($remaining))
		{
			$this->repository->deleteArchive($archiveId);
		}

		return count($chunk);
	}

	private function insertTasks(array $tasks, string $workflowId): void
	{
		$taskRows = [];
		$userRows = [];

		foreach ($tasks as $taskRaw)
		{
			$taskId = (int)$taskRaw[ArchiveTaskService::TASK_ID];

			$taskRows[] = [
				'ID' => $taskId,
				'WORKFLOW_ID' => $workflowId,
				'ACTIVITY' => 'ARCHIVED',
				'ACTIVITY_NAME' => 'ARCHIVED',
				'CREATED_DATE' =>
					isset($taskRaw[ArchiveTaskService::TASK_CREATED_DATE])
						? DateTime::createFromTimestamp($taskRaw[ArchiveTaskService::TASK_CREATED_DATE])
						: null,
				'MODIFIED' => DateTime::createFromTimestamp($taskRaw[ArchiveTaskService::TASK_MODIFIED]),
				'NAME' => (string)($taskRaw[ArchiveTaskService::TASK_NAME] ?? ''),
				'DESCRIPTION' => (string)($taskRaw[ArchiveTaskService::TASK_DESCRIPTION] ?? ''),
				'STATUS' => (int)($taskRaw[ArchiveTaskService::TASK_STATUS] ?? 0),
				'IS_INLINE' => 'N',
				'DELEGATION_TYPE' => 0,
			];

			$users = $taskRaw[ArchiveTaskService::TASK_USERS] ?? [];
			foreach ($users as $userData)
			{
				$userId = (int)($userData[ArchiveTaskService::USER_ID] ?? 0);

				$userRows[] = [
					'USER_ID' => $userId,
					'TASK_ID' => $taskId,
					'STATUS' => (int)($userData[ArchiveTaskService::USER_STATUS] ?? 0),
					'DATE_UPDATE' =>
						isset($userData[ArchiveTaskService::USER_DATE_UPDATE])
							? DateTime::createFromTimestamp($userData[ArchiveTaskService::USER_DATE_UPDATE])
							: null
					,
					'ORIGINAL_USER_ID' => $userId,
				];
			}
		}

		if (!empty($taskRows))
		{
			$taskStrategy = new InsertIgnore(TaskTable::getEntity());
			foreach (array_chunk($taskRows, self::INSERT_BATCH_SIZE) as $batch)
			{
				$taskStrategy->addMulti($batch);
			}
		}

		if (!empty($userRows))
		{
			(new InsertIgnore(TaskUserTable::getEntity()))->addMulti($userRows);
		}
	}
}
