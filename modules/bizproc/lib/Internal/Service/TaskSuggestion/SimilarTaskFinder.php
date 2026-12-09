<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TaskSuggestion;

use Bitrix\Bizproc\Workflow\Task\TaskTable;
use Bitrix\Main\ORM\Query\Query;

/**
 * The tasks of the active queue of the user that expect the same decision as the one just finished.
 *
 * The queue is narrowed by the template of the process the finished task belonged to, and the template is
 * taken from a process the user has - or had - a task of their own in: a template read out of any process
 * at all would let a non-empty answer tell that someone else's process runs by the same template as the
 * tasks of the caller.
 *
 * Reads no flag and no history of refusals - that is the job of the action that calls it - and takes the
 * ceiling of the set from a constant of its own: the number has one owner on the server side.
 */
final class SimilarTaskFinder
{
	public const SUGGESTION_SET_CEILING = 100;

	/**
	 * How many candidates of the queue are read at most. A safety stop against a degenerate queue and not
	 * a limit of the product: the value stands well above the length of a real queue, and an ordinary call
	 * never reaches it. Every candidate read costs a row of PARAMETERS on the wire and a hash in PHP, so a
	 * queue of a hundred thousand would cost seconds and hundreds of megabytes of buffer without it.
	 *
	 * Reached, the count stops being exact - and the answer says so instead of passing an incomplete
	 * number off as a whole one.
	 */
	public const CANDIDATE_READ_LIMIT = 20000;

	/**
	 * @param int $completedTaskId the task just decided, kept out of its own offer by the identifier and
	 *        not by the status alone: the offer is asked for right after the decision and may outrun the
	 *        write that takes the row out of the waiting queue
	 * @return array{total: int, taskIds: int[], workflowIdByTaskId: array<int, string>,
	 *         isCountApproximate: bool} the whole count of the queue, the head of the set and the process
	 *         of every task of that head; the count is honest and is never cut down to the ceiling, but it
	 *         is a lower bound and not an exact number once the reading has hit CANDIDATE_READ_LIMIT
	 */
	public function find(int $userId, string $typeKey, string $sourceWorkflowId, int $completedTaskId): array
	{
		$templateId = $this->getTemplateIdOfOwnTaskWorkflow($userId, $sourceWorkflowId);
		if ($templateId === null)
		{
			return ['total' => 0, 'taskIds' => [], 'workflowIdByTaskId' => [], 'isCountApproximate' => false];
		}

		$candidateCount = 0;
		$workflowIdByMatchedId = [];

		$candidates = $this->buildCandidatesQuery($userId, $templateId, $completedTaskId)->exec();
		while ($task = $candidates->fetch())
		{
			++$candidateCount;

			if (TaskSimilarityHasher::hash($task, $templateId) === $typeKey)
			{
				$workflowIdByMatchedId[(int)$task['ID']] = (string)$task['WORKFLOW_ID'];
			}
		}

		// the query carries no order of its own (see buildCandidatesQuery), so the head of the set is
		// taken here; the selection does not depend on the order the rows are read in
		ksort($workflowIdByMatchedId);

		// both fields of the answer are cut once and read off the very same slice: the identifiers are the
		// keys of the map, so no later edit can leave the two describing different tasks
		$head = array_slice($workflowIdByMatchedId, 0, self::SUGGESTION_SET_CEILING, true);

		return [
			'total' => count($workflowIdByMatchedId),
			'taskIds' => array_keys($head),
			'workflowIdByTaskId' => $head,
			'isCountApproximate' => $candidateCount >= self::CANDIDATE_READ_LIMIT,
		];
	}

	private function getTemplateIdOfOwnTaskWorkflow(int $userId, string $workflowId): ?int
	{
		$row =
			TaskTable::query()
				->addSelect('WORKFLOW_STATE.WORKFLOW_TEMPLATE_ID', 'TEMPLATE_ID')
				->where('WORKFLOW_ID', $workflowId)
				->where('TASK_USERS.USER_ID', $userId)
				->setLimit(1)
				->exec()
				->fetch()
		;

		$templateId = (int)($row['TEMPLATE_ID'] ?? 0);

		return $templateId > 0 ? $templateId : null;
	}

	/**
	 * The candidates of the queue, read through the entity and not by a query of its own: PARAMETERS is
	 * declared an array field with a backward conversion, so the entity gives the formula the array it
	 * expects while a raw row would give it a string. The formula does not raise on a string - it counts
	 * without REQUEST, every task of the template gets one and the same key, and a task with a file field
	 * stops getting the unique one.
	 *
	 * where() and not a filter array: the legacy filter widens `= 0` of an integer column into
	 * `(STATUS IS NULL OR STATUS = 0)` and takes the leading table off ix_bp_task_user, the index it is
	 * read by while STATUS is applied as a condition on top.
	 *
	 * No order by: ID belongs to a table that does not lead the join, so ordering by it takes the whole
	 * set of candidates - PARAMETERS included - through an internal temporary table, and a set wider than
	 * tmp_table_size goes to disk. The order of the answer is made of the matched identifiers instead.
	 */
	private function buildCandidatesQuery(int $userId, int $templateId, int $completedTaskId): Query
	{
		return
			TaskTable::query()
				->setSelect(['ID', 'WORKFLOW_ID', 'ACTIVITY', 'ACTIVITY_NAME', 'PARAMETERS'])
				->where('TASK_USERS.USER_ID', $userId)
				->where('TASK_USERS.STATUS', \CBPTaskUserStatus::Waiting)
				->where('STATUS', \CBPTaskStatus::Running)
				->where('WORKFLOW_STATE.WORKFLOW_TEMPLATE_ID', $templateId)
				// the task just decided never suggests itself, and the identifier says so on its own: the
				// statuses above would still hold it while the write of the decision is on its way
				->where('ID', '!=', $completedTaskId)
				->setLimit(self::CANDIDATE_READ_LIMIT)
		;
	}
}
