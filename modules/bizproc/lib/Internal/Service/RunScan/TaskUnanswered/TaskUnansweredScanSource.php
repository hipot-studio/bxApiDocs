<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunScan\TaskUnanswered;

use Bitrix\Bizproc\Api\Enum\Template\WorkflowTemplateType;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanBatch;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanBudget;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanCandidate;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanGroupingSource;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanPreparingSource;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanQuery;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanReadMode;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanSubscription;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanVerdict;
use Bitrix\Bizproc\Workflow\Entity\WorkflowInstanceTable;
use Bitrix\Bizproc\Workflow\Task\TaskTable;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Main\DB\SqlHelper;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Type\DateTime;

/**
 * The source of the node «Задание без ответа»: the tasks in work of the runs of the new editor, created N ago.
 *
 * A candidate is a task: its run is the run of the candidate, its id is the key of the episode - one task fires once
 * per subscription - and its creation is the moment it is counted from. A task with no creation moment is never
 * read. Debugging runs are dropped in the query; the marker of the base, the test runs and the rest the scanner finds
 * itself, as the tasks come from outside of the run instances.
 *
 * The queue is the one of the index (CREATED_DATE) of the tasks in the order (CREATED_DATE, ID): a window and a band
 * read it, a catch-up reads the runs of one template by the index (WORKFLOW_TEMPLATE_ID, STARTED) in the order
 * (STARTED, ID) and their tasks in work. The head of a circle stands before the lower bound of the tasks that may be
 * candidates ({@see TaskUnansweredLowerBound}).
 *
 * The verdict depends on the task only: every subscription is decided once per threshold, and the tasks of a portion
 * are read at once.
 */
final class TaskUnansweredScanSource implements RunScanGroupingSource, RunScanPreparingSource
{
	/** The run of the position of the end of a window: the position is a row of the index, not a candidate. */
	public const WINDOW_END_RUN = '-';
	public const VERDICT_GROUP = 'task';

	private const INSTANCE_REFERENCE = 'RUN_SCAN_INSTANCE';
	private const TEMPLATE_FIELD = 'RUN_SCAN_TEMPLATE_ID';
	private const STARTED_FIELD = 'RUN_SCAN_STARTED';

	private readonly TaskUnansweredCandidateChecker $checker;
	private readonly TaskUnansweredLowerBound $bound;
	/** The search of the K-th row among the rows up to the moment of the end of a window: {@see findKthRow}. */
	private readonly \Closure $kthRowFinder;

	/** @var array<int, bool> whether a template is of the new editor, by its id */
	private array $nodeTemplates = [];

	/**
	 * @param \Closure|null $kthRowFinder the search of the K-th row of the end of a window, {@see findKthRow} by
	 * default
	 */
	public function __construct(
		?TaskUnansweredCandidateChecker $checker = null,
		?TaskUnansweredLowerBound $bound = null,
		?\Closure $kthRowFinder = null,
	)
	{
		$this->checker = $checker ?? new TaskUnansweredCandidateChecker();
		$this->bound = $bound ?? new TaskUnansweredLowerBound();
		$this->kthRowFinder = $kthRowFinder ?? self::findKthRow(...);
	}

	public function fetch(RunScanQuery $query): RunScanBatch
	{
		$idleBefore = $query->getIdleBefore();
		$templateIds = $this->filterNodeTemplates($this->getCountedTemplateIds($query));
		if ($query->mode === RunScanReadMode::CatchUp)
		{
			$templateIds = array_values(array_intersect($templateIds, [$query->catchUpTemplateId]));
		}
		if ($templateIds === [])
		{
			return new RunScanBatch([], null, true);
		}

		return match ($query->mode)
		{
			RunScanReadMode::CatchUp => $this->fetchCatchUp($query, $templateIds, $idleBefore),
			default => $this->fetchWindow($query, $templateIds, $idleBefore),
		};
	}

	/**
	 * The window of the queue, or of a band of it: the candidates of the templates in the order (CREATED_DATE, ID)
	 * up to the K-th row of the index after the position, whatever the templates and the statuses of the rows.
	 *
	 * @param list<int> $templateIds
	 */
	private function fetchWindow(RunScanQuery $query, array $templateIds, DateTime $idleBefore): RunScanBatch
	{
		$upTo = $idleBefore;
		if ($query->mode === RunScanReadMode::Band && $query->bandTo->getTimestamp() < $upTo->getTimestamp())
		{
			$upTo = $query->bandTo;
		}
		$from = $query->mode === RunScanReadMode::Band ? $query->bandFrom : null;
		if ($from !== null && $from->getTimestamp() >= $upTo->getTimestamp())
		{
			return new RunScanBatch([], null, true);
		}

		$after = $query->after === null ? null : self::keyOf($query->after);
		if ($after === null && $query->mode === RunScanReadMode::Window)
		{
			$after = $this->findHead($templateIds);
			if ($after === null)
			{
				// no task of the templates can be a candidate: the window is the end of the queue
				return new RunScanBatch([], null, true);
			}
		}

		$windowEnd = $this->findWindowEnd($query->windowRows, $after, $from, $upTo);

		$select = $this->selectCandidates($query, $templateIds)
			->where('CREATED_DATE', '<=', $upTo)
			->setOrder(['CREATED_DATE' => 'ASC', 'ID' => 'ASC'])
		;
		self::whereRange($select, $after, $from);
		if ($windowEnd !== null)
		{
			// the bound on the moment alone is redundant, but PostgreSQL makes a range of the index only of it
			$select->where('CREATED_DATE', '<=', $windowEnd->referenceAt);
			$select->where(
				Query::filter()
					->logic('or')
					->where('CREATED_DATE', '<', $windowEnd->referenceAt)
					->where(
						Query::filter()
							->where('CREATED_DATE', $windowEnd->referenceAt)
							->where('ID', '<=', self::taskIdOf($windowEnd->episodeKey)),
					),
			);
		}

		$candidates = $this->toCandidates($select->fetchAll());
		$last = $candidates === [] ? null : $candidates[count($candidates) - 1];
		if (count($candidates) >= $query->limit)
		{
			return new RunScanBatch($candidates, $last, false);
		}

		// the window is read through: the batch is read up to its end, the end of the queue if the window reached it
		return
			$windowEnd === null
				? new RunScanBatch($candidates, $last, true)
				: new RunScanBatch($candidates, $windowEnd, false);
	}

	/**
	 * The head of a circle: the position before the lower bound of the templates, before the whole history when
	 * there is no bound; null - no task of the templates can be a candidate.
	 *
	 * @param list<int> $templateIds
	 * @return array{DateTime, int}|null
	 */
	private function findHead(array $templateIds): ?array
	{
		$bound = $this->bound->find($templateIds);

		return match ($bound['kind'])
		{
			TaskUnansweredLowerBound::KIND_NONE => null,
			TaskUnansweredLowerBound::KIND_AT => [$bound['at'], 0],
			default => [DateTime::createFromTimestamp(0), 0],
		};
	}

	/**
	 * The end of a window: the K-th row of the index (CREATED_DATE) of the tasks after the position in the order
	 * (CREATED_DATE, ID), whatever its task. One query in that order makes PostgreSQL 11 sort the whole rest of the
	 * queue - the index does not keep the id there - so the row is found by two: the moment of the K-th row in the
	 * order of the index alone, then the K-th row in the full order among the rows up to that moment. The K-th row
	 * in the full order has the moment of the K-th row of the index, so both give the same row.
	 *
	 * Rows of the window may go between the two reads; then both are made once more. If the K-th row is lost again,
	 * the window ends at the last row of the moment the first read found, after the whole moment when none of its
	 * rows is left: the window holds the rows up to that moment, may be shorter than K, and the order of the reads
	 * holds. The row is never searched up to the end of the queue.
	 *
	 * @param array{DateTime, int}|null $after
	 * @return RunScanCandidate|null the position of the last row of the window; null - the window reaches the end
	 */
	private function findWindowEnd(int $windowRows, ?array $after, ?DateTime $from, DateTime $upTo): ?RunScanCandidate
	{
		$row = null;
		$moment = null;
		for ($attempt = 0; $attempt < 2 && $row === null; $attempt++)
		{
			$moment = self::findKthMoment($windowRows, $after, $from, $upTo);
			if ($moment === null)
			{
				return null;
			}

			$row = ($this->kthRowFinder)($windowRows, $after, $from, $moment);
		}
		$row ??= self::findLastRowAt($moment, $after, $from);
		if ($row === null)
		{
			// the greatest id stands after every task of the moment: the next window goes on from the next moment
			return new RunScanCandidate(self::WINDOW_END_RUN, 0, (string)PHP_INT_MAX, $moment);
		}

		return new RunScanCandidate(self::WINDOW_END_RUN, 0, (string)$row['ID'], $row['CREATED_DATE']);
	}

	/**
	 * The moment of the K-th row of the index after the position, in the order of the index alone.
	 *
	 * @param array{DateTime, int}|null $after
	 */
	private static function findKthMoment(int $rows, ?array $after, ?DateTime $from, DateTime $upTo): ?DateTime
	{
		$select = TaskTable::query()
			->setSelect(['CREATED_DATE'])
			->where('CREATED_DATE', '<=', $upTo)
		;
		self::whereRange($select, $after, $from);
		$row = self::fetchInIndexOrder($select, 'CREATED_DATE', $rows - 1);

		return $row && $row['CREATED_DATE'] instanceof DateTime ? $row['CREATED_DATE'] : null;
	}

	/**
	 * The row at the offset in the ascending order of a column the filter of the query bounds.
	 *
	 * THE ORDER IS WRITTEN HERE, NOT BY THE ORM: on PostgreSQL the ORM orders `ASC NULLS FIRST`, the index of the
	 * column keeps `ASC NULLS LAST`, and PostgreSQL sorts the whole rest of the queue instead of walking the index.
	 * A column bounded by the filter holds no NULL in the result, so the order is the same; on MySQL `ASC` is the
	 * order of the ORM as well.
	 *
	 * @return array<string, mixed>|false
	 */
	private static function fetchInIndexOrder(Query $select, string $field, int $offset): array|false
	{
		$connection = $select->getEntity()->getConnection();
		$sql = self::buildInIndexOrderSql($select, $connection->getSqlHelper(), $field, $offset);

		return $connection->query($sql)->fetch();
	}

	private static function buildInIndexOrderSql(Query $select, SqlHelper $helper, string $field, int $offset): string
	{
		$column
			= $helper->quote($select->getInitAlias())
			. '.'
			. $helper->quote($select->getEntity()->getField($field)->getColumnName())
		;

		return $helper->getTopSql($select->getQuery() . "\nORDER BY " . $column . ' ASC', 1, $offset);
	}

	/**
	 * @param array{DateTime, int}|null $after
	 */
	private static function findKthRow(int $rows, ?array $after, ?DateTime $from, DateTime $upTo): ?array
	{
		$select = TaskTable::query()
			->setSelect(['ID', 'CREATED_DATE'])
			->where('CREATED_DATE', '<=', $upTo)
			->setOrder(['CREATED_DATE' => 'ASC', 'ID' => 'ASC'])
			->setOffset($rows - 1)
			->setLimit(1)
		;
		self::whereRange($select, $after, $from);
		$row = $select->fetch();

		return $row && $row['CREATED_DATE'] instanceof DateTime ? $row : null;
	}

	/**
	 * The last row of the index of the moment after the position: one moment is read by the id alone.
	 *
	 * @param array{DateTime, int}|null $after
	 */
	private static function findLastRowAt(DateTime $moment, ?array $after, ?DateTime $from): ?array
	{
		$select = TaskTable::query()
			->setSelect(['ID', 'CREATED_DATE'])
			->where('CREATED_DATE', $moment)
			->setOrder(['ID' => 'DESC'])
			->setLimit(1)
		;
		self::whereRange($select, $after, $from);
		$row = $select->fetch();

		return $row && $row['CREATED_DATE'] instanceof DateTime ? $row : null;
	}

	/**
	 * The lower end of a read: strictly after the moment and the task of the position, and after the moment a band
	 * starts from. The bound on the moment alone is redundant, but PostgreSQL makes a range of the index only of it,
	 * not of the disjunction.
	 *
	 * @param array{DateTime, int}|null $after
	 */
	private static function whereRange(Query $select, ?array $after, ?DateTime $from): void
	{
		$isAfterFrom
			= $after !== null
			&& ($from === null || $after[0]->getTimestamp() >= $from->getTimestamp());
		if ($from !== null && !$isAfterFrom)
		{
			$select->where('CREATED_DATE', '>', $from);

			return;
		}
		if ($after === null)
		{
			return;
		}

		[$moment, $taskId] = $after;
		$select->where('CREATED_DATE', '>=', $moment);
		$select->where(
			Query::filter()
				->logic('or')
				->where('CREATED_DATE', '>', $moment)
				->where(
					Query::filter()
						->where('CREATED_DATE', $moment)
						->where('ID', '>', $taskId),
				),
		);
	}

	/**
	 * The tasks in work of the runs of the template of a pair, in the order (STARTED, run, task): a batch reads the
	 * runs started up to the start of the K-th run of the template after the position, as a window does. The
	 * position is the start and the run of the last task read, its key is the id of the task, so within a pass a run
	 * with more tasks than a batch takes goes on from the middle. A position whose key is no task id - the scanner
	 * keeps the position between passes with the run alone - goes on after the whole run: the rest of the run is left
	 * to the circle, so a run of a batch of tasks and more does not hold the catch-up on its first batch.
	 *
	 * @param list<int> $templateIds the template of the pair
	 */
	private function fetchCatchUp(RunScanQuery $query, array $templateIds, DateTime $idleBefore): RunScanBatch
	{
		$end = self::findCatchUpEnd($query, $templateIds);
		$started = self::INSTANCE_REFERENCE . '.STARTED';
		$select = $this->selectCandidates($query, $templateIds)
			->addSelect($started, self::STARTED_FIELD)
			->where('CREATED_DATE', '<=', $idleBefore)
			->whereNotNull($started)
			->setOrder([$started => 'ASC', 'WORKFLOW_ID' => 'ASC', 'ID' => 'ASC'])
		;
		$after = $query->after;
		if ($after !== null)
		{
			$afterRun = Query::filter()->where('WORKFLOW_ID', '>', $after->workflowId);
			if (self::isTaskId($after->episodeKey))
			{
				$afterRun = Query::filter()
					->logic('or')
					->where($afterRun)
					->where(
						Query::filter()
							->where('WORKFLOW_ID', $after->workflowId)
							->where('ID', '>', (int)$after->episodeKey),
					)
				;
			}

			// the bound on the start alone is redundant, but PostgreSQL makes a range of the index only of it
			$select->where($started, '>=', $after->referenceAt);
			$select->where(
				Query::filter()
					->logic('or')
					->where($started, '>', $after->referenceAt)
					->where(
						Query::filter()
							->where($started, $after->referenceAt)
							->where($afterRun),
					),
			);
		}
		if ($end !== null)
		{
			$select->where($started, '<=', $end);
		}

		$rows = $select->fetchAll();
		$candidates = $this->toCandidates($rows);
		if (count($candidates) >= $query->limit)
		{
			$lastRow = $rows[count($rows) - 1];
			$position = new RunScanCandidate(
				(string)$lastRow['WORKFLOW_ID'],
				0,
				(string)$lastRow['ID'],
				$lastRow[self::STARTED_FIELD],
			);

			return new RunScanBatch($candidates, $position, false);
		}
		if ($end === null)
		{
			// the template is read through
			return new RunScanBatch($candidates, null, true);
		}

		// read up to the bound: the position is the last run started at it, the runs of the same start included
		$lastRunId = $this->findLastStartedAt($templateIds, $end);
		if ($lastRunId === null)
		{
			// the runs of the bound are gone since: the batch is read again from the same position
			return new RunScanBatch($candidates, $after, false);
		}

		// past the last task read of the run; with none read the run stands for its key and the next batch goes on
		// after it: every task in work of the runs up to the bound idle for N is of this batch
		$lastRow = $rows === [] ? null : $rows[count($rows) - 1];
		$key
			= $lastRow !== null && (string)$lastRow['WORKFLOW_ID'] === $lastRunId
				? (string)$lastRow['ID']
				: mb_substr($lastRunId, 0, RunScanCandidate::EPISODE_KEY_LENGTH);

		return new RunScanBatch($candidates, new RunScanCandidate($lastRunId, 0, $key, $end), false);
	}

	/**
	 * The start of the K-th run of the template after the start of the position, by the index alone; null - the rest
	 * of the template is shorter. The runs of the start of the position are not counted: so many of them read before
	 * would hold the bound on the position.
	 *
	 * @param list<int> $templateIds
	 */
	private static function findCatchUpEnd(RunScanQuery $query, array $templateIds): ?DateTime
	{
		$select = WorkflowInstanceTable::query()
			->setSelect(['STARTED'])
			->whereIn('WORKFLOW_TEMPLATE_ID', $templateIds)
			->whereNotNull('STARTED')
		;
		if ($query->after !== null)
		{
			$select->where('STARTED', '>', $query->after->referenceAt);
		}

		$row = self::fetchInIndexOrder($select, 'STARTED', $query->windowRows - 1);

		return $row && $row['STARTED'] instanceof DateTime ? $row['STARTED'] : null;
	}

	/**
	 * @param list<int> $templateIds
	 */
	private function findLastStartedAt(array $templateIds, DateTime $started): ?string
	{
		$row = WorkflowInstanceTable::query()
			->setSelect(['ID'])
			->whereIn('WORKFLOW_TEMPLATE_ID', $templateIds)
			->where('STARTED', $started)
			->setOrder(['ID' => 'DESC'])
			->setLimit(1)
			->fetch()
		;

		return $row ? (string)$row['ID'] : null;
	}

	/**
	 * The tasks in work of the runs of the templates; the tasks of debugging runs are not read.
	 *
	 * @param list<int> $templateIds
	 */
	private function selectCandidates(RunScanQuery $query, array $templateIds): Query
	{
		return TaskTable::query()
			->registerRuntimeField(
				(new Reference(
					self::INSTANCE_REFERENCE,
					WorkflowInstanceTable::class,
					Join::on('this.WORKFLOW_ID', 'ref.ID'),
				))->configureJoinType(Join::TYPE_INNER),
			)
			->setSelect(['ID', 'WORKFLOW_ID', 'CREATED_DATE'])
			->addSelect(self::INSTANCE_REFERENCE . '.WORKFLOW_TEMPLATE_ID', self::TEMPLATE_FIELD)
			->whereIn(self::INSTANCE_REFERENCE . '.WORKFLOW_TEMPLATE_ID', $templateIds)
			->where(self::INSTANCE_REFERENCE . '.STARTED_EVENT_TYPE', '!=', \CBPDocumentEventType::Debug)
			->where('STATUS', \CBPTaskStatus::Running)
			->setLimit($query->limit)
		;
	}

	/**
	 * @return list<RunScanCandidate>
	 */
	private function toCandidates(array $rows): array
	{
		$candidates = [];
		foreach ($rows as $row)
		{
			$candidates[] = new RunScanCandidate(
				(string)$row['WORKFLOW_ID'],
				(int)$row[self::TEMPLATE_FIELD],
				(string)$row['ID'],
				$row['CREATED_DATE'],
				[
					'ID' => (int)$row['ID'],
					'WORKFLOW_ID' => (string)$row['WORKFLOW_ID'],
					'CREATED_DATE' => $row['CREATED_DATE'],
				],
			);
		}

		return $candidates;
	}

	/**
	 * @return array{DateTime, int} the moment and the task of a position
	 */
	private static function keyOf(RunScanCandidate $position): array
	{
		return [$position->referenceAt, self::taskIdOf($position->episodeKey)];
	}

	/** The task of the key of an episode or a position; a key that is no task id stands before every task. */
	private static function taskIdOf(string $key): int
	{
		return self::isTaskId($key) ? (int)$key : 0;
	}

	private static function isTaskId(string $key): bool
	{
		return preg_match('/^[0-9]+$/D', $key) === 1;
	}

	/**
	 * The templates of the subscriptions that count already: a subscription counted from later than now - N has no
	 * task unanswered for N yet.
	 *
	 * @return list<int>
	 */
	private function getCountedTemplateIds(RunScanQuery $query): array
	{
		$templateIds = [];
		foreach ($query->subscriptions as $subscription)
		{
			$idleSince = $query->now->getTimestamp() - $subscription->conditions->thresholdSeconds;
			if ($subscription->countedFrom->getTimestamp() > $idleSince)
			{
				continue;
			}

			foreach ($subscription->sourceTemplateIds as $templateId)
			{
				$templateIds[$templateId] = $templateId;
			}
		}

		return array_values($templateIds);
	}

	/**
	 * Only the runs of the new editor are watched: an old template or a robot named among the sources is skipped.
	 *
	 * @param list<int> $templateIds
	 * @return list<int>
	 */
	private function filterNodeTemplates(array $templateIds): array
	{
		$unknown = array_values(array_filter(
			$templateIds,
			fn(int $templateId): bool => $templateId > 0 && !isset($this->nodeTemplates[$templateId]),
		));

		if ($unknown !== [])
		{
			foreach ($unknown as $templateId)
			{
				$this->nodeTemplates[$templateId] = false;
			}

			$rows = WorkflowTemplateTable::query()
				->setSelect(['ID'])
				->whereIn('ID', $unknown)
				->where('TYPE', WorkflowTemplateType::Nodes->value)
				->fetchAll()
			;
			foreach ($rows as $row)
			{
				$this->nodeTemplates[(int)$row['ID']] = true;
			}
		}

		return array_values(array_filter(
			$templateIds,
			fn(int $templateId): bool => $this->nodeTemplates[$templateId] ?? false,
		));
	}

	public function check(
		RunScanCandidate $candidate,
		RunScanSubscription $subscription,
		RunScanBudget $budget,
	): RunScanVerdict
	{
		$taskId = (int)($candidate->row['ID'] ?? self::taskIdOf($candidate->episodeKey));

		return $this->checker->check($taskId, $candidate->workflowId);
	}

	public function getVerdictGroup(RunScanSubscription $subscription): string
	{
		return self::VERDICT_GROUP;
	}

	public function prepare(array $candidates, RunScanBudget $budget): void
	{
		$tasks = [];
		foreach ($candidates as $candidate)
		{
			$tasks[] = [
				'taskId' => (int)($candidate->row['ID'] ?? self::taskIdOf($candidate->episodeKey)),
				'workflowId' => $candidate->workflowId,
			];
		}

		$this->checker->prepare($tasks);
	}

	public function readsOutsideInstance(): bool
	{
		return true;
	}

	/**
	 * A mark is obsolete once its task is closed or gone: a task fires once, while it is in work.
	 */
	public function filterObsoleteMarks(array $marks): array
	{
		$taskIds = [];
		foreach ($marks as $mark)
		{
			$taskId = self::taskIdOf((string)$mark['episodeKey']);
			if ($taskId > 0)
			{
				$taskIds[$taskId] = $taskId;
			}
		}

		$running = [];
		if ($taskIds !== [])
		{
			$rows = TaskTable::query()
				->setSelect(['ID'])
				->whereIn('ID', array_values($taskIds))
				->where('STATUS', \CBPTaskStatus::Running)
				->fetchAll()
			;
			foreach ($rows as $row)
			{
				$running[(int)$row['ID']] = true;
			}
		}

		$obsolete = [];
		foreach ($marks as $markId => $mark)
		{
			if (!isset($running[self::taskIdOf((string)$mark['episodeKey'])]))
			{
				$obsolete[] = (int)$markId;
			}
		}

		return $obsolete;
	}
}
