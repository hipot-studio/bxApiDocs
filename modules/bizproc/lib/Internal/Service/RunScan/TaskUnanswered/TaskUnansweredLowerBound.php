<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunScan\TaskUnanswered;

use Bitrix\Bizproc\Workflow\Entity\WorkflowInstanceTable;
use Bitrix\Bizproc\Workflow\Task\TaskTable;
use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\Type\DateTime;

/**
 * The lower bound L of a circle of the node «Задание без ответа»: the rows of the index of the tasks created before
 * the earliest task in work of a live run of the templates are no candidates, so the head of a circle stands before
 * L and not before the whole history.
 *
 * - by the tasks: the earliest creation of a task in work of a live run of the templates - exact, but it reads every
 *   task of their live runs;
 * - by the runs: the earliest start of a live run of the templates minus a margin - one search in the index of the
 *   starts by template. A task is created before its run is saved for the first time, so its creation may precede
 *   the start of the run; a live run with no start known gives no bound at all. Debugging runs are counted: they
 *   only move L earlier;
 * - the history: no bound, the head is the beginning of the history.
 */
final class TaskUnansweredLowerBound
{
	public const MODE_BY_TASKS = 'tasks';
	public const MODE_BY_RUNS = 'runs';
	public const MODE_HISTORY = 'history';
	/** The mode measured by the gate of the performance check (PERF-26-10-20). */
	public const MODE = self::MODE_BY_RUNS;

	/** How much earlier than the start of its run a task may be created: the first hit of the run and the clocks. */
	public const STARTED_MARGIN_SECONDS = 3600;

	/** Nothing to read: no task in work (by the tasks) or no live run (by the runs) of the templates. */
	public const KIND_NONE = 'none';
	/** The head is the beginning of the history. */
	public const KIND_HISTORY = 'history';
	/** The head is the moment L. */
	public const KIND_AT = 'at';

	private const MODES = [self::MODE_BY_TASKS, self::MODE_BY_RUNS, self::MODE_HISTORY];
	private const INSTANCE_REFERENCE = 'RUN_SCAN_INSTANCE';
	private const EARLIEST_FIELD = 'RUN_SCAN_EARLIEST';
	/** How many templates one query of the first starts reads on PostgreSQL: a union of as many subqueries. */
	private const TEMPLATES_PER_START_QUERY = 100;

	public function __construct(private readonly string $mode = self::MODE)
	{
		if (!in_array($mode, self::MODES, true))
		{
			throw new ArgumentException('Unknown mode of the lower bound: ' . $mode, 'mode');
		}
	}

	/**
	 * @param list<int> $templateIds the source templates of a read
	 * @return array{kind: 'none'|'history'|'at', at: ?DateTime}
	 */
	public function find(array $templateIds): array
	{
		if ($this->mode === self::MODE_HISTORY)
		{
			return self::history();
		}

		$templateIds = array_values(array_unique(array_filter(
			array_map('intval', $templateIds),
			static fn(int $templateId): bool => $templateId > 0,
		)));
		if ($templateIds === [])
		{
			return self::none();
		}

		return
			$this->mode === self::MODE_BY_TASKS
				? self::findByTasks($templateIds)
				: self::findByRuns($templateIds);
	}

	/**
	 * @param list<int> $templateIds
	 */
	private static function findByTasks(array $templateIds): array
	{
		$row = TaskTable::query()
			->registerRuntimeField(
				(new Reference(
					self::INSTANCE_REFERENCE,
					WorkflowInstanceTable::class,
					Join::on('this.WORKFLOW_ID', 'ref.ID'),
				))->configureJoinType(Join::TYPE_INNER),
			)
			->registerRuntimeField(
				new ExpressionField(self::EARLIEST_FIELD, 'MIN(%s)', ['CREATED_DATE'], ['data_type' => 'datetime']),
			)
			->setSelect([self::EARLIEST_FIELD])
			->whereIn(self::INSTANCE_REFERENCE . '.WORKFLOW_TEMPLATE_ID', $templateIds)
			->where('STATUS', \CBPTaskStatus::Running)
			->whereNotNull('CREATED_DATE')
			->fetch()
		;
		$earliest = $row ? ($row[self::EARLIEST_FIELD] ?? null) : null;

		return $earliest instanceof DateTime ? self::at($earliest) : self::none();
	}

	/**
	 * @param list<int> $templateIds
	 */
	private static function findByRuns(array $templateIds): array
	{
		$unstarted = WorkflowInstanceTable::query()
			->setSelect(['ID'])
			->whereIn('WORKFLOW_TEMPLATE_ID', $templateIds)
			->whereNull('STARTED')
			->setLimit(1)
			->fetch()
		;
		if ($unstarted)
		{
			return self::history();
		}

		$earliest
			= Application::getConnection()->getType() === 'pgsql'
				? self::findEarliestStartByTemplate($templateIds)
				: self::findEarliestStart($templateIds);
		if ($earliest === null)
		{
			return self::none();
		}

		return self::at(DateTime::createFromTimestamp($earliest->getTimestamp() - self::STARTED_MARGIN_SECONDS));
	}

	/**
	 * One query grouped by the template: MySQL reads the first entry of each template in the index of the starts
	 * (a loose index scan).
	 *
	 * @param list<int> $templateIds
	 */
	private static function findEarliestStart(array $templateIds): ?DateTime
	{
		$rows = WorkflowInstanceTable::query()
			->registerRuntimeField(
				new ExpressionField(self::EARLIEST_FIELD, 'MIN(%s)', ['STARTED'], ['data_type' => 'datetime']),
			)
			->setSelect(['WORKFLOW_TEMPLATE_ID', self::EARLIEST_FIELD])
			->whereIn('WORKFLOW_TEMPLATE_ID', $templateIds)
			->setGroup(['WORKFLOW_TEMPLATE_ID'])
			->fetchAll()
		;

		return self::earliestOf(array_column($rows, self::EARLIEST_FIELD));
	}

	/**
	 * The first entry of the index of the starts per template: PostgreSQL 11 has no loose index scan, and a query
	 * grouped by the template reads every live run of the templates. A query is a union of the subqueries «the
	 * earliest known start of a template» - each one reads the first entry of its template in the index, as a LATERAL
	 * join with LIMIT 1 would - so the templates of a subscription to any template cost a query per portion, not per
	 * template.
	 *
	 * A subquery is the minimum of the template, not an order with LIMIT 1: PostgreSQL reads a minimum as the first
	 * non-NULL entry of the index, while the order of the ORM there is `ASC NULLS FIRST`, which the index (ASC NULLS
	 * LAST) does not keep, so every entry of the template would be read and sorted.
	 *
	 * @param list<int> $templateIds
	 * @param int $templatesPerQuery how many templates one query reads
	 */
	private static function findEarliestStartByTemplate(
		array $templateIds,
		int $templatesPerQuery = self::TEMPLATES_PER_START_QUERY,
	): ?DateTime
	{
		$starts = [];
		foreach (array_chunk($templateIds, max(1, $templatesPerQuery)) as $portion)
		{
			$select = null;
			foreach ($portion as $templateId)
			{
				$first = WorkflowInstanceTable::query()
					->registerRuntimeField(
						new ExpressionField(self::EARLIEST_FIELD, 'MIN(%s)', ['STARTED'], ['data_type' => 'datetime']),
					)
					->setSelect([self::EARLIEST_FIELD])
					->where('WORKFLOW_TEMPLATE_ID', $templateId)
				;
				$select = $select === null ? $first : $select->unionAll($first);
			}

			$starts = [...$starts, ...array_column($select->fetchAll(), self::EARLIEST_FIELD)];
		}

		return self::earliestOf($starts);
	}

	private static function earliestOf(array $moments): ?DateTime
	{
		$earliest = null;
		foreach ($moments as $moment)
		{
			if (
				$moment instanceof DateTime
				&& ($earliest === null || $moment->getTimestamp() < $earliest->getTimestamp())
			)
			{
				$earliest = $moment;
			}
		}

		return $earliest;
	}

	private static function none(): array
	{
		return ['kind' => self::KIND_NONE, 'at' => null];
	}

	private static function history(): array
	{
		return ['kind' => self::KIND_HISTORY, 'at' => null];
	}

	private static function at(DateTime $moment): array
	{
		return ['kind' => self::KIND_AT, 'at' => $moment];
	}
}
