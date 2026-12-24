<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\AutomationStat;

use Bitrix\Bizproc\UI\Helpers\DurationFormatter;
use Bitrix\Bizproc\Workflow\Entity\WorkflowStateTable;
use Bitrix\Bizproc\Workflow\Task\TaskTable;
use Bitrix\Bizproc\Workflow\Task\TaskUserTable;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\UserTable;

/**
 * The rows of a page of a list of the processes of a template: who started a process and when, who executes
 * its current task and how long the process waits. The page is read with a fixed set of readings whatever its
 * size; a list that does not show the waiting reads it without the reading of the completed tasks.
 *
 * The current task of a process is its earliest running task; the executors are the users of that task who
 * have not answered yet. A process without a running task waits since its last completed task, and a process
 * without any task - since its start.
 */
final class ForgottenWorkflowRowsReader
{
	private const USER_SELECT = ['ID', 'NAME', 'LAST_NAME', 'SECOND_NAME', 'LOGIN', 'EMAIL', 'TITLE'];

	/**
	 * @param list<string> $workflowIds
	 * @param int|null $now The moment the waiting is measured against; null takes the current one.
	 * @param bool $withWaiting False leaves the waiting out of the rows, and the completed tasks are not read.
	 *
	 * @return array<string, array{
	 *     startedBy: array{id: int, name: string}|null,
	 *     startedTime: string,
	 *     executors: list<array{id: int, name: string}>,
	 *     waitingTime?: string,
	 *     documentId: array|null,
	 *     taskId: int|null,
	 * }> in the order of the input; a process without a state is left out. `startedTime` is empty when the
	 * moment of the start is unknown; `waitingTime` is there only with the waiting.
	 */
	public function read(array $workflowIds, ?int $now = null, bool $withWaiting = true): array
	{
		$workflowIds = array_values(array_unique(array_filter(
			array_map('strval', $workflowIds),
			static fn (string $id): bool => $id !== '',
		)));
		if (!$workflowIds)
		{
			return [];
		}

		$now ??= time();

		$states = $this->readStates($workflowIds);
		if (!$states)
		{
			return [];
		}

		$currentTasks = $this->readCurrentTasks(array_keys($states));
		$executorIds = $this->readExecutorIds(array_column($currentTasks, 'id'));
		$lastCompleted = $withWaiting
			? $this->readLastCompletedMoments(array_values(array_diff(
				array_keys($states),
				array_keys($currentTasks),
			)))
			: []
		;

		$userIds = array_filter(array_column($states, 'startedBy'));
		foreach ($executorIds as $taskExecutorIds)
		{
			array_push($userIds, ...$taskExecutorIds);
		}
		$users = $this->readUsers($userIds);

		$rows = [];
		foreach ($workflowIds as $workflowId)
		{
			$state = $states[$workflowId] ?? null;
			if ($state === null)
			{
				continue;
			}

			$task = $currentTasks[$workflowId] ?? null;

			$executors = [];
			foreach ($executorIds[$task['id'] ?? 0] ?? [] as $userId)
			{
				if (isset($users[$userId]))
				{
					$executors[] = $users[$userId];
				}
			}

			// taken before the formatting: it moves the date to the time of the user in place
			$startedAt = $this->timestamp($state['started']);

			$row = [
				'startedBy' => $users[$state['startedBy']] ?? null,
				'startedTime' => \CBPViewHelper::formatDateTime($state['started']),
				'executors' => $executors,
			];

			if ($withWaiting)
			{
				$waitingSince = $task['since'] ?? $lastCompleted[$workflowId] ?? $startedAt;
				$row['waitingTime'] = $this->formatWaiting($waitingSince === null ? 0 : $now - $waitingSince);
			}

			$row['documentId'] = $state['documentId'];
			$row['taskId'] = $task['id'] ?? null;

			$rows[$workflowId] = $row;
		}

		return $rows;
	}

	/**
	 * @param list<string> $workflowIds
	 *
	 * @return array<string, array{started: DateTime|null, startedBy: int, documentId: array|null}>
	 */
	private function readStates(array $workflowIds): array
	{
		$rows = WorkflowStateTable::query()
			->setSelect(['ID', 'STARTED', 'STARTED_BY', 'MODULE_ID', 'ENTITY', 'DOCUMENT_ID'])
			->whereIn('ID', $workflowIds)
			->fetchAll()
		;

		$states = [];
		foreach ($rows as $row)
		{
			$hasDocument = (string)$row['ENTITY'] !== '' && (string)$row['DOCUMENT_ID'] !== '';

			$states[(string)$row['ID']] = [
				'started' => $row['STARTED'] instanceof DateTime ? $row['STARTED'] : null,
				'startedBy' => (int)$row['STARTED_BY'],
				'documentId' => $hasDocument ? [$row['MODULE_ID'], $row['ENTITY'], $row['DOCUMENT_ID']] : null,
			];
		}

		return $states;
	}

	/**
	 * @param list<string> $workflowIds
	 *
	 * @return array<string, array{id: int, since: int|null}> the earliest running task of every process
	 */
	private function readCurrentTasks(array $workflowIds): array
	{
		$rows = TaskTable::query()
			->setSelect(['ID', 'WORKFLOW_ID', 'CREATED_DATE', 'MODIFIED'])
			->where('STATUS', \CBPTaskStatus::Running)
			->whereIn('WORKFLOW_ID', $workflowIds)
			->setOrder(['ID' => 'ASC'])
			->fetchAll()
		;

		$tasks = [];
		foreach ($rows as $row)
		{
			$tasks[(string)$row['WORKFLOW_ID']] ??= [
				'id' => (int)$row['ID'],
				'since' => $this->timestamp($row['CREATED_DATE']) ?? $this->timestamp($row['MODIFIED']),
			];
		}

		return $tasks;
	}

	/**
	 * @param list<int> $taskIds
	 *
	 * @return array<int, list<int>> task id => the users who have not answered yet
	 */
	private function readExecutorIds(array $taskIds): array
	{
		if (!$taskIds)
		{
			return [];
		}

		$rows = TaskUserTable::query()
			->setSelect(['TASK_ID', 'USER_ID'])
			->whereIn('TASK_ID', $taskIds)
			->where('STATUS', \CBPTaskUserStatus::Waiting)
			->setOrder(['ID' => 'ASC'])
			->fetchAll()
		;

		$executorIds = [];
		foreach ($rows as $row)
		{
			$executorIds[(int)$row['TASK_ID']][] = (int)$row['USER_ID'];
		}

		return $executorIds;
	}

	/**
	 * @param list<string> $workflowIds
	 *
	 * @return array<string, int> workflow id => the moment its last completed task changed
	 */
	private function readLastCompletedMoments(array $workflowIds): array
	{
		if (!$workflowIds)
		{
			return [];
		}

		$rows = TaskTable::query()
			->setSelect(['WORKFLOW_ID', 'LAST_MODIFIED'])
			->registerRuntimeField(new ExpressionField(
				'LAST_MODIFIED',
				'MAX(%s)',
				['MODIFIED'],
				['data_type' => 'datetime'],
			))
			->whereNot('STATUS', \CBPTaskStatus::Running)
			->whereIn('WORKFLOW_ID', $workflowIds)
			->setGroup(['WORKFLOW_ID'])
			->fetchAll()
		;

		$moments = [];
		foreach ($rows as $row)
		{
			$moment = $this->timestamp($row['LAST_MODIFIED']);
			if ($moment !== null)
			{
				$moments[(string)$row['WORKFLOW_ID']] = $moment;
			}
		}

		return $moments;
	}

	/**
	 * @param list<int> $userIds
	 *
	 * @return array<int, array{id: int, name: string}>
	 */
	private function readUsers(array $userIds): array
	{
		$userIds = array_values(array_unique(array_filter($userIds, static fn (int $id): bool => $id > 0)));
		if (!$userIds)
		{
			return [];
		}

		$rows = UserTable::query()
			->setSelect(self::USER_SELECT)
			->whereIn('ID', $userIds)
			->fetchAll()
		;

		$nameFormat = \CSite::GetNameFormat(false);
		$users = [];
		foreach ($rows as $row)
		{
			$userId = (int)$row['ID'];
			$users[$userId] = [
				'id' => $userId,
				'name' => (string)\CUser::FormatName($nameFormat, $row, true, false),
			];
		}

		return $users;
	}

	private function formatWaiting(int $seconds): string
	{
		return (string)DurationFormatter::format(DurationFormatter::roundTimeInSeconds(max(0, $seconds)));
	}

	private function timestamp(mixed $value): ?int
	{
		return $value instanceof DateTime ? $value->getTimestamp() : null;
	}
}
