<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Provider\TestRun;

use Bitrix\Bizproc\Public\Service\TestRun\Dto\PendingTask;
use Bitrix\Bizproc\Workflow\Task\TaskTable;
use Bitrix\Bizproc\Workflow\Task\TaskUserTable;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\UserTable;
use Throwable;

/**
 * The tasks the process of a test run waits for, read by the table of the tasks of the process and not by the type
 * of a node: a task of a nested action is listed as well. A task over the limit is answered from the list of tasks.
 */
final class PendingTaskProvider
{
	public const LIMIT = 10;
	public const WAITING_NAMES_LIMIT = 3;

	private const LOGGER_ID = 'bizproc.test_run';
	private const TASK_SELECT = ['ID', 'WORKFLOW_ID', 'ACTIVITY', 'ACTIVITY_NAME', 'NAME', 'PARAMETERS', 'IS_INLINE'];
	private const USER_SELECT = ['ID', 'NAME', 'LAST_NAME', 'SECOND_NAME', 'LOGIN', 'TITLE'];

	/** @var \Closure(array, int): mixed the controls of a task for a user */
	private readonly \Closure $taskControlsOf;

	public function __construct(?\Closure $taskControlsOf = null)
	{
		$this->taskControlsOf = $taskControlsOf
			?? static fn(array $task, int $userId): mixed => \CBPDocument::getTaskControls($task, $userId)
		;
	}

	/**
	 * @param string[] $canvasBlockIds the blocks of the canvas of the run a task is bound to
	 * @return PendingTask[] the oldest first
	 */
	public function listForRun(int $ownerId, string $workflowId, array $canvasBlockIds): array
	{
		if ($workflowId === '')
		{
			return [];
		}

		$tasks = $this->listRunningTasks($workflowId);
		if ($tasks === [])
		{
			return [];
		}

		$waitingUsers = $this->waitingUsersOf(array_keys($tasks));
		$names = $this->namesOf($this->usersToName($waitingUsers, $ownerId));
		$pendingTasks = [];
		foreach ($tasks as $taskId => $task)
		{
			$userIds = $waitingUsers[$taskId] ?? [];
			if ($userIds === [])
			{
				continue;
			}

			$activityName = (string)$task['ACTIVITY_NAME'];
			$blockId = in_array($activityName, $canvasBlockIds, true) ? $activityName : null;
			$title = (string)$task['NAME'];

			if (!in_array($ownerId, $userIds, true))
			{
				$pendingTasks[] = new PendingTask(
					taskId: $taskId,
					blockId: $blockId,
					title: $title,
					isInline: $task['IS_INLINE'] === 'Y',
					isOwnTask: false,
					waitingUserNames: array_values(array_filter(array_map(
						static fn(int $userId): ?string => $names[$userId] ?? null,
						array_slice($userIds, 0, self::WAITING_NAMES_LIMIT),
					), 'is_string')),
					waitingUserCount: count($userIds),
				);

				continue;
			}

			$buttons = $this->inlineButtonsOf($task, $ownerId);

			$pendingTasks[] = new PendingTask(
				taskId: $taskId,
				blockId: $blockId,
				title: $title,
				isInline: $buttons !== null,
				isOwnTask: true,
				buttons: $buttons ?? [],
			);
		}

		return $pendingTasks;
	}

	/**
	 * The rule the panel gives the buttons of a task by, so an answer from the run takes no other task.
	 */
	public function isAnsweredByButtons(int $taskId, int $userId): bool
	{
		$task = TaskTable::query()->setSelect(self::TASK_SELECT)->where('ID', $taskId)->fetch();

		return is_array($task) && $this->inlineButtonsOf($task, $userId) !== null;
	}

	/**
	 * A task nobody waits for is left out before the limit, without a join that multiplies the rows by executors.
	 *
	 * @return array<int, array> by the id of the task
	 */
	private function listRunningTasks(string $workflowId): array
	{
		$query = TaskTable::query()
			->setSelect(self::TASK_SELECT)
			->where('WORKFLOW_ID', $workflowId)
			->where('STATUS', \CBPTaskStatus::Running)
			->setOrder(['ID' => 'ASC'])
			->setLimit(self::LIMIT)
		;
		$query->whereExists(
			$this->waitingExecutorsQuery()
				->registerRuntimeField('', new ExpressionField('ONE', '1'))
				->setSelect(['ONE'])
				->where('TASK_ID', new SqlExpression('?#.?#', $query->getInitAlias(), 'ID'))
		);

		$tasks = [];
		foreach ($query->fetchAll() as $task)
		{
			$tasks[(int)$task['ID']] = $task;
		}

		return $tasks;
	}

	/**
	 * @param int[] $taskIds
	 * @return array<int, list<int>> the waiting executors by the id of the task, in the order of assignment
	 */
	private function waitingUsersOf(array $taskIds): array
	{
		$rows = $this->waitingExecutorsQuery()
			->setSelect(['TASK_ID', 'USER_ID'])
			->whereIn('TASK_ID', $taskIds)
			->setOrder(['ID' => 'ASC'])
			->fetchAll()
		;

		$waiting = [];
		foreach ($rows as $row)
		{
			$waiting[(int)$row['TASK_ID']][] = (int)$row['USER_ID'];
		}

		return $waiting;
	}

	/**
	 * An executor whose user is deleted waits for nobody: such a row is left over in the table of executors.
	 */
	private function waitingExecutorsQuery(): Query
	{
		return TaskUserTable::query()
			->registerRuntimeField(new Reference('USER', UserTable::class, Join::on('this.USER_ID', 'ref.ID')))
			->where('STATUS', \CBPTaskUserStatus::Waiting)
			->whereNotNull('USER.ID')
		;
	}

	/**
	 * @param array<int, list<int>> $waitingUsers
	 * @return int[] the first waiting executors of the tasks of other test users
	 */
	private function usersToName(array $waitingUsers, int $ownerId): array
	{
		$userIds = [];
		foreach ($waitingUsers as $taskUserIds)
		{
			if (!in_array($ownerId, $taskUserIds, true))
			{
				array_push($userIds, ...array_slice($taskUserIds, 0, self::WAITING_NAMES_LIMIT));
			}
		}

		return array_values(array_unique($userIds));
	}

	/**
	 * @param int[] $userIds
	 * @return array<int, string> the formatted names by the id of the user
	 */
	private function namesOf(array $userIds): array
	{
		if ($userIds === [])
		{
			return [];
		}

		$names = [];
		foreach (UserTable::query()->setSelect(self::USER_SELECT)->whereIn('ID', $userIds)->fetchAll() as $user)
		{
			$names[(int)$user['ID']] = $this->formatName($user);
		}

		return $names;
	}

	/**
	 * Only an inline task is answered by buttons. A task with fields to fill is answered by its form, so it gets
	 * no buttons, and neither does a task whose controls fail: the status of the run is given all the same.
	 *
	 * @return array[]|null the buttons of the task, or null where it is not answered by them
	 */
	private function inlineButtonsOf(array $task, int $userId): ?array
	{
		if ($task['IS_INLINE'] !== 'Y')
		{
			return null;
		}

		if (!isset($task['PARAMETERS']['DOCUMENT_ID']))
		{
			$documentId = \CBPStateService::getStateDocumentId($task['WORKFLOW_ID']);
			if (is_array($documentId))
			{
				$task['PARAMETERS']['DOCUMENT_ID'] = $documentId;
			}
		}

		try
		{
			$controls = ($this->taskControlsOf)($task, $userId);
		}
		catch (Throwable $exception)
		{
			(new LoggerFactory())->createById(self::LOGGER_ID)?->error(
				'Reading the controls of a task of a test run failed: {message}',
				['message' => $exception->getMessage(), 'taskId' => (int)$task['ID'], 'exception' => $exception],
			);

			return null;
		}

		$buttons = $controls['BUTTONS'] ?? null;
		if (!is_array($buttons) || !\CBPHelper::isEmptyValue($controls['FIELDS'] ?? null))
		{
			return null;
		}

		return $buttons;
	}

	private function formatName(array $user): string
	{
		return (string)\CUser::FormatName(\CSite::GetNameFormat(false), $user, true, false);
	}
}
