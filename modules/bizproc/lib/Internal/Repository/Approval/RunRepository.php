<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Repository\Approval;

use Bitrix\Bizproc\Internal\Model\Approval\RunTable;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Type\DateTime;

/**
 * Storage of the state of the review of an approval task by the automation, per task and performer. QUEUED is
 * written when the task is handed to the automation, an outcome when the review gave no decision. An automatic
 * decision forgets the pair: its mark lives in b_bp_approval_auto_decision.
 */
class RunRepository
{
	public const QUEUED = 'QUEUED';
	public const NO_MATCH = 'NO_MATCH';
	public const MANUAL = 'MANUAL';
	public const LEFT = 'LEFT';

	private const OUTCOMES = [self::NO_MATCH, self::MANUAL, self::LEFT];
	private const CHUNK_SIZE = 500;

	/**
	 * The pairs that already carry a row keep it: an outcome is never turned back into the queue.
	 *
	 * @param int[] $userIds
	 */
	public function markQueued(int $taskId, string $workflowId, array $userIds): void
	{
		$userIds = self::normalizeIds($userIds);
		if ($taskId <= 0 || $workflowId === '' || !$userIds)
		{
			return;
		}

		foreach (array_chunk($userIds, self::CHUNK_SIZE) as $chunk)
		{
			$now = new DateTime();
			$rows = array_map(
				static fn(int $userId) => [
					'TASK_ID' => $taskId,
					'USER_ID' => $userId,
					'WORKFLOW_ID' => $workflowId,
					'STATUS' => self::QUEUED,
					'MODIFIED' => $now,
				],
				$chunk,
			);

			RunTable::addInsertIgnoreMulti($rows, true);
		}
	}

	/**
	 * Writes the outcome of the review over whatever the pair carried.
	 *
	 * @throws ArgumentException for QUEUED or an unknown status
	 */
	public function settle(int $taskId, string $workflowId, int $userId, string $status): void
	{
		if (!in_array($status, self::OUTCOMES, true))
		{
			throw new ArgumentException("Unknown outcome of the review: '{$status}'", 'status');
		}

		if ($taskId <= 0 || $userId <= 0 || $workflowId === '')
		{
			return;
		}

		RunTable::addMerge([
			'TASK_ID' => $taskId,
			'USER_ID' => $userId,
			'WORKFLOW_ID' => $workflowId,
			'STATUS' => $status,
			'MODIFIED' => new DateTime(),
		]);
	}

	/**
	 * Writes one outcome of the review for many performers of a task over whatever they carried, by one
	 * query per portion of them.
	 *
	 * @param int[] $userIds
	 * @throws ArgumentException for QUEUED or an unknown status
	 */
	public function settleAll(int $taskId, string $workflowId, array $userIds, string $status): void
	{
		if (!in_array($status, self::OUTCOMES, true))
		{
			throw new ArgumentException("Unknown outcome of the review: '{$status}'", 'status');
		}

		// a pair repeated in one statement is refused by PostgreSQL: ON CONFLICT cannot touch a row twice
		$userIds = self::normalizeIds($userIds);
		if ($taskId <= 0 || $workflowId === '' || !$userIds)
		{
			return;
		}

		foreach (array_chunk($userIds, self::CHUNK_SIZE) as $chunk)
		{
			$now = new DateTime();
			$rows = array_map(
				static fn(int $userId) => [
					'TASK_ID' => $taskId,
					'USER_ID' => $userId,
					'WORKFLOW_ID' => $workflowId,
					'STATUS' => $status,
					'MODIFIED' => $now,
				],
				$chunk,
			);

			RunTable::addMergeMulti($rows, true);
		}
	}

	public function forget(int $taskId, int $userId): void
	{
		if ($taskId <= 0 || $userId <= 0)
		{
			return;
		}

		RunTable::deleteByFilter(['=TASK_ID' => $taskId, '=USER_ID' => $userId]);
	}

	/**
	 * @param int[] $taskIds
	 * @return array<int, string> statuses by task
	 */
	public function getForUser(int $userId, array $taskIds): array
	{
		$taskIds = self::normalizeIds($taskIds);
		if ($userId <= 0 || !$taskIds)
		{
			return [];
		}

		$statuses = [];
		foreach (array_chunk($taskIds, self::CHUNK_SIZE) as $chunk)
		{
			$rows =
				RunTable::query()
					->setSelect(['TASK_ID', 'STATUS'])
					->where('USER_ID', $userId)
					->whereIn('TASK_ID', $chunk)
					->exec()
			;

			while ($row = $rows->fetch())
			{
				$statuses[(int)$row['TASK_ID']] = (string)$row['STATUS'];
			}
		}

		return $statuses;
	}

	public function deleteByTaskId(int $taskId): void
	{
		if ($taskId <= 0)
		{
			return;
		}

		RunTable::deleteByFilter(['=TASK_ID' => $taskId]);
	}

	public function deleteByWorkflowId(string $workflowId): void
	{
		if ($workflowId === '')
		{
			return;
		}

		RunTable::deleteByFilter(['=WORKFLOW_ID' => $workflowId]);
	}

	/**
	 * @param array<mixed> $ids
	 * @return list<int> positive ids without repeats
	 */
	private static function normalizeIds(array $ids): array
	{
		return array_values(array_unique(array_filter(
			array_map('intval', $ids),
			static fn(int $id) => $id > 0,
		)));
	}
}
