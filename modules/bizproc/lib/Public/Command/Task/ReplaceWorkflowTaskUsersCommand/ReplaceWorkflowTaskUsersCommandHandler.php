<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Command\Task\ReplaceWorkflowTaskUsersCommand;

use Bitrix\Bizproc\UI\WorkflowUserView;
use Bitrix\Bizproc\Workflow\Entity\WorkflowUserTable;
use Bitrix\Bizproc\Workflow\Task\TaskTable;
use Bitrix\Bizproc\Workflow\Task\TaskUserTable;
use Bitrix\Main\Application;
use Bitrix\Main\Diag\ExceptionHandlerLog;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;

class ReplaceWorkflowTaskUsersCommandHandler
{
	/** {@see \CBPTaskNodeActivity::ACTIVITY}: the activity file is not loaded outside of the runtime. */
	private const ACTIVITY_TASK_NODE = 'TaskNode';

	private const ACTIVITY_APPROVE = 'ApproveActivity';
	private const ACTIVITY_REVIEW = 'ReviewActivity';
	private const ACTIVITY_REQUEST_INFORMATION = 'RequestInformationActivity';
	private const ACTIVITY_REQUEST_INFORMATION_OPTIONAL = 'RequestInformationOptionalActivity';

	private const TYPE_ANY = 'any';

	private const TASK_CHUNK_SIZE = 50;

	private bool $isRefusalLogged = false;

	/**
	 * The name of the process for the notifications, read once per call: null - not read yet, an empty list - the
	 * process has no state and nobody is notified, otherwise the name as the only element.
	 *
	 * @var array{0?: mixed}|null
	 */
	private ?array $processName = null;

	public function __invoke(ReplaceWorkflowTaskUsersCommand $command): ReplaceWorkflowTaskUsersCommandResult
	{
		$this->isRefusalLogged = false;
		$this->processName = null;

		$workflowId = $command->workflowId;
		$toUserId = $command->toUserId;
		if ($workflowId === '' || $toUserId <= 0)
		{
			return new ReplaceWorkflowTaskUsersCommandResult();
		}

		$tasksWithWaiting = 0;
		$tasksReplaced = 0;
		$errors = [];
		$isAnyChanged = false;

		$lastTaskId = 0;
		do
		{
			$tasks = $this->readRunningTasks($workflowId, $lastTaskId);
			if (!$tasks)
			{
				break;
			}

			$taskIds = array_map('intval', array_column($tasks, 'ID'));
			$lastTaskId = end($taskIds);
			$waitingCounts = $this->countWaiting($taskIds);

			foreach ($tasks as $task)
			{
				$taskId = (int)$task['ID'];
				$waitingCount = $waitingCounts[$taskId] ?? 0;
				if ($waitingCount <= 0)
				{
					continue;
				}

				$tasksWithWaiting++;
				$task['WORKFLOW_ID'] = $workflowId;
				if (!$this->isTransferable($task, $waitingCount))
				{
					continue;
				}

				try
				{
					$replaced = \CBPTaskService::replaceWaitingUsers($taskId, $toUserId);
				}
				catch (\Throwable $refusal)
				{
					$this->logRefusal($refusal);
					$errors[] = new Error($refusal->getMessage(), (int)$refusal->getCode());

					continue;
				}

				if ($replaced === null)
				{
					continue;
				}

				$tasksReplaced++;
				if (!$replaced['changed'])
				{
					continue;
				}

				$isAnyChanged = true;
				$this->writeTracking(
					$workflowId,
					$task,
					$command->initiatorUserId,
					$replaced['removedUserIds'],
					$toUserId,
				);
				$this->notify($workflowId, $task, $command->initiatorUserId, $toUserId);
			}
		}
		while (count($tasks) === self::TASK_CHUNK_SIZE);

		if ($isAnyChanged)
		{
			WorkflowUserTable::syncOnTaskUpdated($workflowId);
		}

		$result = new ReplaceWorkflowTaskUsersCommandResult($tasksWithWaiting, $tasksReplaced);
		$result->addErrors($errors);

		return $result;
	}

	/**
	 * Whether the task may go to one employee. A task of the node «Задание» counts its executors by the current
	 * rows of the task, so any rule of its completion survives the hand-over; a task of the old activities with
	 * several waiting waits for the answer of each of them, and only the ones one answer completes are handed over.
	 */
	private function isTransferable(array $task, int $waitingCount): bool
	{
		if ((int)$task['DELEGATION_TYPE'] === \CBPTaskDelegationType::ExactlyNone)
		{
			return false;
		}

		$activity = (string)$task['ACTIVITY'];
		if ($activity === self::ACTIVITY_TASK_NODE || $waitingCount === 1)
		{
			return true;
		}

		$parameters = is_array($task['PARAMETERS'] ?? null) ? $task['PARAMETERS'] : [];

		return match ($activity)
		{
			self::ACTIVITY_APPROVE, self::ACTIVITY_REVIEW => ($parameters['ApproveType'] ?? null) === self::TYPE_ANY,
			self::ACTIVITY_REQUEST_INFORMATION => true,
			self::ACTIVITY_REQUEST_INFORMATION_OPTIONAL =>
				$this->readCancelType((string)$task['WORKFLOW_ID'], (string)$task['ACTIVITY_NAME']) === self::TYPE_ANY,
			default => false,
		};
	}

	/**
	 * The type of the refusal of the optional request lives on the activity of the instance and is not written
	 * into the parameters of the task. The instance is read silently - no lock, no owner written - and not
	 * through the runtime, which would keep it until the process completes: a later call of the same hit would
	 * then save that stale copy over the real one. The root read here is not kept anywhere.
	 */
	private function readCancelType(string $workflowId, string $activityName): ?string
	{
		try
		{
			$root = \CBPWorkflowPersister::getPersister()->loadWorkflow($workflowId, true);
			if (!$root instanceof \CBPActivity)
			{
				return null;
			}

			foreach ($root->walkRecursive() as $activity)
			{
				if ($activity->getName() === $activityName)
				{
					// the raw value: an expression would need the runtime to be calculated
					$value = $activity->getRawPropertyValue('CancelType');

					return is_string($value) ? $value : null;
				}
			}
		}
		catch (\Throwable)
		{
			return null;
		}

		return null;
	}

	/**
	 * The next chunk of the running tasks of the process, in the order of their ids.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function readRunningTasks(string $workflowId, int $afterTaskId): array
	{
		return TaskTable::query()
			->setSelect(['ID', 'NAME', 'ACTIVITY', 'ACTIVITY_NAME', 'PARAMETERS', 'DELEGATION_TYPE'])
			->where('WORKFLOW_ID', $workflowId)
			->where('STATUS', \CBPTaskStatus::Running)
			->where('ID', '>', $afterTaskId)
			->setOrder(['ID' => 'ASC'])
			->setLimit(self::TASK_CHUNK_SIZE)
			->fetchAll()
		;
	}

	/**
	 * @param list<int> $taskIds
	 * @return array<int, int> task id => how many people have not answered it yet
	 */
	private function countWaiting(array $taskIds): array
	{
		$counts = [];
		$rows = TaskUserTable::query()
			->setSelect(['TASK_ID', 'USER_ID'])
			->whereIn('TASK_ID', $taskIds)
			->where('STATUS', \CBPTaskUserStatus::Waiting)
			->where('USER_ID', '>', 0)
			->fetchAll()
		;
		foreach ($rows as $row)
		{
			$taskId = (int)$row['TASK_ID'];
			$counts[$taskId] = ($counts[$taskId] ?? 0) + 1;
		}

		return $counts;
	}

	/**
	 * @param list<int> $removedUserIds
	 */
	private function writeTracking(
		string $workflowId,
		array $task,
		int $initiatorUserId,
		array $removedUserIds,
		int $toUserId,
	): void
	{
		$this->loadDocumentMessages();

		$runtime = \CBPRuntime::getRuntime();
		$runtime->startRuntime();
		/** @var \CBPTrackingService $trackingService */
		$trackingService = $runtime->getService('TrackingService');

		$trackingService->write(
			$workflowId,
			\CBPTrackingType::Custom,
			(string)$task['ACTIVITY_NAME'],
			\CBPActivityExecutionStatus::Executing,
			\CBPActivityExecutionResult::None,
			(string)Loc::getMessage('BPCGDOC_DELEGATE_LOG_TITLE'),
			(string)Loc::getMessage(
				'BIZPROC_PUBLIC_COMMAND_REPLACE_TASK_USERS_LOG',
				[
					'#AUTHOR#' => self::userMention($initiatorUserId),
					'#NAME#' => (string)$task['NAME'],
					'#FROM#' => implode(', ', array_map(self::userMention(...), $removedUserIds)),
					'#TO#' => self::userMention($toUserId),
				],
			),
		);
	}

	/** The notification of a delegated task, as {@see \CBPDocument::delegateTasks()} sends it. */
	private function notify(string $workflowId, array $task, int $initiatorUserId, int $toUserId): void
	{
		if (!Loader::includeModule('im'))
		{
			return;
		}

		$this->processName ??= self::readProcessName($workflowId, $toUserId);
		if (!$this->processName)
		{
			return;
		}

		$this->loadDocumentMessages();

		$taskId = (int)$task['ID'];
		$taskName = (string)$task['NAME'];
		$processName = $this->processName[0];

		\CIMNotify::Add([
			'MESSAGE_TYPE' => IM_MESSAGE_SYSTEM,
			'FROM_USER_ID' => $initiatorUserId,
			'TO_USER_ID' => $toUserId,
			'NOTIFY_TYPE' => IM_NOTIFY_FROM,
			'NOTIFY_MODULE' => 'bizproc',
			'NOTIFY_EVENT' => 'delegate_task',
			'NOTIFY_TAG' => "BIZPROC|TASK|{$taskId}",
			'MESSAGE' => Loc::getMessage(
				'BPCGDOC_DELEGATE_NOTIFY_TEXT_SIMPLE',
				[
					'#TASK_NAME#' => $taskName,
					'#PROCESS_NAME#' => $processName,
				],
			),
			'PARAMS' => [
				'COMPONENT_ID' => 'BizprocEntity',
				'COMPONENT_PARAMS' => [
					'SUBJECT' => Loc::getMessage('BPCGDOC_DELEGATE_NOTIFY_TEXT_DEFAULT'),
					'ENTITY' => [
						'TITLE' => $processName,
						'HREF' => "/company/personal/bizproc/{$taskId}/",
						'CONTENT_TYPE' => 'text',
						'CONTENT' => [
							'VALUE' => $taskName,
						],
					],
				],
			],
		]);
	}

	/**
	 * @return array{0?: mixed} the name of the process as the only element, or an empty list for a process without
	 *     a state
	 */
	private static function readProcessName(string $workflowId, int $userId): array
	{
		$workflow = WorkflowUserView::create($workflowId, $userId);

		return $workflow !== null ? [$workflow->getProcessName()] : [];
	}

	/** The phrases of the delegation of a task belong to the old document service and are shared with it. */
	private function loadDocumentMessages(): void
	{
		Loc::loadLanguageFile(dirname(__DIR__, 5) . '/classes/general/document.php');
	}

	/**
	 * One record per call and not per task, as at TerminateWorkflowCommand: the log of the exception handler is
	 * shared with the whole portal, and every refusal still reaches the caller as an error of the result.
	 */
	private function logRefusal(\Throwable $refusal): void
	{
		if ($this->isRefusalLogged)
		{
			return;
		}

		Application::getInstance()->getExceptionHandler()->writeToLog(
			$refusal,
			ExceptionHandlerLog::CAUGHT_EXCEPTION,
		);
		$this->isRefusalLogged = true;
	}

	private static function userMention(int $userId): string
	{
		return '{=user:user_' . $userId . '}';
	}
}
