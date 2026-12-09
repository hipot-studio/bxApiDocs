<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunScan\TaskUnanswered;

use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanVerdict;
use Bitrix\Bizproc\Internal\Service\User\PortalUserStateProvider;
use Bitrix\Bizproc\Internal\Service\User\UserStateProvider;
use Bitrix\Bizproc\Public\Activity\Trigger\ContextFields\ProcessTaskUnansweredTrigger;
use Bitrix\Bizproc\Workflow\Task\TaskTable;
use Bitrix\Bizproc\Workflow\Task\TaskUserTable;
use Bitrix\Main\Type\DateTime;

/**
 * Decides a task of the node «Задание без ответа»: a task in work of its run fires with its executors and those of
 * them who have not answered yet, acting users only; a closed, deleted or foreign task is no candidate. The verdict
 * depends on the task only: it takes no unpacking and is never deferred.
 *
 * The tasks of a portion, their participants and the activity of their users are read at once
 * ({@see self::prepare()}); a task out of the prepared portion is read by its check, its participants in portions
 * of the same cap of rows.
 */
final class TaskUnansweredCandidateChecker
{
	/** The tasks a read of a portion takes at most, and the users an activity check is asked for at most. */
	public const PREPARE_CHUNK = 500;
	/**
	 * The rows of the participants a portion reads at most: the tasks beyond them are read by their checks, which
	 * read the participants of a task in portions of as many rows.
	 */
	public const PREPARE_USER_ROWS = 50000;

	/**
	 * The status of a watcher of a task. The role is dropped (765753), the constant with it, but the rows written
	 * while it lived stay: a watcher is neither an executor nor waits for an answer.
	 */
	private const LEGACY_OBSERVER_STATUS = 5;

	private readonly UserStateProvider $users;

	/** @var array<int, array{row: array|null, participants: list<array{userId: int, status: int}>}> by task */
	private array $prepared = [];

	/** @var array<int, true> the acting users of the prepared tasks */
	private array $activeUsers = [];

	/**
	 * @param int $userRowsCeiling the rows of the participants a read of a portion or of a task takes at most
	 */
	public function __construct(
		?UserStateProvider $users = null,
		private readonly int $userRowsCeiling = self::PREPARE_USER_ROWS,
	)
	{
		$this->users = $users ?? new PortalUserStateProvider();
	}

	/**
	 * Reads the tasks of a portion, the participants of those in work and the activity of their users; replaces the
	 * former portion.
	 *
	 * @param list<array{taskId: int, workflowId: string}> $tasks
	 */
	public function prepare(array $tasks): void
	{
		$this->prepared = [];
		$this->activeUsers = [];

		$runs = [];
		foreach ($tasks as $task)
		{
			$taskId = (int)$task['taskId'];
			if ($taskId > 0)
			{
				$runs[$taskId] = (string)$task['workflowId'];
			}
		}
		if ($runs === [])
		{
			return;
		}

		$rows = [];
		foreach (array_chunk(array_keys($runs), self::PREPARE_CHUNK) as $chunk)
		{
			$rows += self::readTasks($chunk);
		}

		$open = [];
		foreach ($runs as $taskId => $workflowId)
		{
			$row = $rows[$taskId] ?? null;
			if (self::isCandidate($row, $workflowId))
			{
				$open[] = $taskId;
			}
			else
			{
				$this->prepared[$taskId] = ['row' => $row, 'participants' => []];
			}
		}

		$users = [];
		$rowsLeft = $this->userRowsCeiling;
		foreach (array_chunk($open, self::PREPARE_CHUNK) as $chunk)
		{
			if ($rowsLeft < 1)
			{
				break;
			}

			[$participants, $isComplete] = self::readParticipants($chunk, $rowsLeft);
			$readUpTo = $isComplete ? null : array_key_last($participants);
			foreach ($chunk as $taskId)
			{
				if ($readUpTo !== null && $taskId >= $readUpTo)
				{
					continue;
				}

				$this->prepared[$taskId] = ['row' => $rows[$taskId], 'participants' => $participants[$taskId] ?? []];
				foreach ($this->prepared[$taskId]['participants'] as $participant)
				{
					$users[$participant['userId']] = $participant['userId'];
				}
				$rowsLeft -= count($participants[$taskId] ?? []);
			}

			if (!$isComplete)
			{
				break;
			}
		}

		$this->activeUsers = $this->filterActive(array_values($users));
	}

	public function check(int $taskId, string $workflowId): RunScanVerdict
	{
		$prepared = $this->prepared[$taskId] ?? null;
		$row = $prepared === null ? (self::readTasks([$taskId])[$taskId] ?? null) : $prepared['row'];
		if (!self::isCandidate($row, $workflowId))
		{
			return RunScanVerdict::skip();
		}

		if ($prepared === null)
		{
			[$executors, $waiting] = $this->readExecutorsOf($taskId);
			$active = $this->filterActive($executors);
		}
		else
		{
			[$executors, $waiting] = self::splitParticipants($prepared['participants']);
			$active = $this->activeUsers;
		}

		$isActive = static fn(int $userId): bool => isset($active[$userId]);

		return RunScanVerdict::fire(ProcessTaskUnansweredTrigger::toPayload(
			$taskId,
			(string)$row['NAME'],
			$row['CREATED_DATE'],
			array_values(array_filter($executors, $isActive)),
			array_values(array_filter($waiting, $isActive)),
		));
	}

	private static function isCandidate(?array $row, string $workflowId): bool
	{
		return
			$row !== null
			&& (string)$row['WORKFLOW_ID'] === $workflowId
			&& (int)$row['STATUS'] === \CBPTaskStatus::Running
			&& $row['CREATED_DATE'] instanceof DateTime
		;
	}

	/**
	 * @param list<int> $taskIds
	 * @return array<int, array> by task
	 */
	private static function readTasks(array $taskIds): array
	{
		$result = TaskTable::query()
			->setSelect(['ID', 'WORKFLOW_ID', 'STATUS', 'NAME', 'CREATED_DATE'])
			->whereIn('ID', $taskIds)
			->exec()
		;

		$rows = [];
		while ($row = $result->fetch())
		{
			$rows[(int)$row['ID']] = $row;
		}

		return $rows;
	}

	/**
	 * The participants of the tasks in the order of the tasks and then of their rows, so a read cut by the limit
	 * leaves every task before the last one read complete.
	 *
	 * @param list<int> $taskIds
	 * @return array{0: array<int, list<array{userId: int, status: int}>>, 1: bool} the participants by task and
	 *   whether the read is complete; the last task of a cut read may miss rows
	 */
	private static function readParticipants(array $taskIds, int $limit): array
	{
		$query = TaskUserTable::query()
			->setSelect(['TASK_ID', 'USER_ID', 'STATUS'])
			->whereIn('TASK_ID', $taskIds)
			->setOrder(['TASK_ID' => 'ASC', 'ID' => 'ASC'])
			->setLimit($limit + 1)
		;

		$participants = [];
		$count = 0;
		$result = $query->exec();
		while ($row = $result->fetch())
		{
			$participants[(int)$row['TASK_ID']][] = ['userId' => (int)$row['USER_ID'], 'status' => (int)$row['STATUS']];
			$count++;
		}

		return [$participants, $count <= $limit];
	}

	/**
	 * The executors of a task out of the prepared portion: its participants are read by the key of their rows in
	 * portions, so a task of any size takes no unbounded read and keeps no rows but the users.
	 *
	 * @return array{0: list<int>, 1: list<int>} the executors, the answered ones included, and those who wait
	 */
	private function readExecutorsOf(int $taskId): array
	{
		$executors = [];
		$waiting = [];
		$lastId = 0;
		do
		{
			$rows = TaskUserTable::query()
				->setSelect(['ID', 'USER_ID', 'STATUS'])
				->where('TASK_ID', $taskId)
				->where('ID', '>', $lastId)
				->setOrder(['ID' => 'ASC'])
				->setLimit($this->userRowsCeiling)
				->fetchAll()
			;
			$participants = [];
			foreach ($rows as $row)
			{
				$lastId = (int)$row['ID'];
				$participants[] = ['userId' => (int)$row['USER_ID'], 'status' => (int)$row['STATUS']];
			}
			[$portionExecutors, $portionWaiting] = self::splitParticipants($participants);
			$executors += array_fill_keys($portionExecutors, true);
			$waiting += array_fill_keys($portionWaiting, true);
		}
		while (count($rows) >= $this->userRowsCeiling);

		return [array_keys($executors), array_keys($waiting)];
	}

	/**
	 * @param list<int> $userIds
	 * @return array<int, true> the acting ones of the users, asked for by portions
	 */
	private function filterActive(array $userIds): array
	{
		$active = [];
		foreach (array_chunk($userIds, self::PREPARE_CHUNK) as $chunk)
		{
			foreach ($this->users->filterActive($chunk) as $userId)
			{
				$active[(int)$userId] = true;
			}
		}

		return $active;
	}

	/**
	 * @param list<array{userId: int, status: int}> $participants
	 * @return array{0: list<int>, 1: list<int>} the executors, the answered ones included, and those who wait
	 */
	private static function splitParticipants(array $participants): array
	{
		$executors = [];
		$waiting = [];
		foreach ($participants as $participant)
		{
			if ($participant['status'] === self::LEGACY_OBSERVER_STATUS)
			{
				continue;
			}

			$userId = $participant['userId'];
			$executors[$userId] = $userId;
			if ($participant['status'] === \CBPTaskUserStatus::Waiting)
			{
				$waiting[$userId] = $userId;
			}
		}

		return [array_values($executors), array_values($waiting)];
	}
}
