<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunScan\Stall;

use Bitrix\Bizproc\Api\Enum\Template\WorkflowTemplateType;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanBatch;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanBudget;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanCandidate;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanDeferringSource;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanGroupingSource;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanPreparingSource;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanQuery;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanReadMode;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanSubscription;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanVerdict;
use Bitrix\Bizproc\Public\Activity\Trigger\ContextFields\ProcessStallTrigger;
use Bitrix\Bizproc\Workflow\Entity\WorkflowInstanceTable;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Main\Application;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Type\DateTime;

/**
 * The source of the node «Процесс не продвигается»: runs of the new editor that did not advance for the threshold.
 *
 * A candidate is a suspended run, or a running one whose lock expired (a step crashed halfway); a run with a live
 * lock is busy - a step of a suspended run locks it and changes neither its status nor MODIFIED until it is
 * saved - and a created one has not started. Debugging runs are dropped in the query. The episode of a run
 * lasts from one progress to the next, so its key is the snapshot of MODIFIED, made by the query itself: the key
 * of a candidate is exactly the key its marks are written with.
 *
 * The queue is the one of the index (MODIFIED, ID): a window and a band read it, a catch-up reads the runs of one
 * template by the index (WORKFLOW_TEMPLATE_ID, STARTED) in the order (STARTED, ID).
 *
 * A legal wait is a property of the run and its episode, the same for every subscription in the mode «Зависание»: the
 * deferral of a run closes it for all of them; «Любой простой» has no legal wait and takes no deferral. The verdict
 * depends on the mode only, so the subscriptions of a mode and a threshold are decided once, and the wait of a run is
 * told once a pass with the tasks in work of a portion read at once.
 */
final class StallScanSource implements RunScanDeferringSource, RunScanGroupingSource, RunScanPreparingSource
{
	public const EPISODE_KEY_FIELD = 'RUN_SCAN_EPISODE_KEY';
	/** The moment of the pass the candidate was read for, kept in its row for the check. */
	public const ROW_PASS_MOMENT = 'RUN_SCAN_NOW';

	private const EPISODE_KEY_FORMAT = 'YYYY-MM-DD HH:MI:SS';
	private const FIELD_PLACEHOLDER = '#FIELD#';
	private const SELECT = ['ID', 'WORKFLOW_TEMPLATE_ID', 'STATUS', 'MODIFIED', 'OWNER_ID', 'OWNED_UNTIL'];

	private readonly StallCandidateChecker $checker;

	/** @var array<int, bool> whether a template is of the new editor, by its id */
	private array $nodeTemplates = [];

	public function __construct(?StallCandidateChecker $checker = null)
	{
		$this->checker = $checker ?? new StallCandidateChecker();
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
	 * The window of the queue, or of a band of it: the candidates of the templates in the order (MODIFIED, ID) up to
	 * the K-th row of the index after the position, whatever the templates of the rows.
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

		$windowEnd = $this->findWindowEnd($query, $from, $upTo);

		$select = $this->selectCandidates($query, $templateIds)
			->where('MODIFIED', '<=', $upTo)
			->setOrder(['MODIFIED' => 'ASC', 'ID' => 'ASC'])
		;
		self::whereRange($select, $query->after, $from);
		if ($windowEnd !== null)
		{
			// the bound on the moment alone is redundant, but PostgreSQL makes a range of the index only of it
			$select->where('MODIFIED', '<=', $windowEnd->referenceAt);
			$select->where(
				Query::filter()
					->logic('or')
					->where('MODIFIED', '<', $windowEnd->referenceAt)
					->where(
						Query::filter()
							->where('MODIFIED', $windowEnd->referenceAt)
							->where('ID', '<=', $windowEnd->workflowId)
					)
			);
		}

		$candidates = $this->toCandidates($select->fetchAll(), $query);
		$last = $candidates === [] ? null : $candidates[count($candidates) - 1];
		if (count($candidates) >= $query->limit)
		{
			return new RunScanBatch($candidates, $last, false);
		}

		// the window is read through: the batch is read up to its end, the end of the queue if the window reached it
		return
			$windowEnd === null
				? new RunScanBatch($candidates, $last, true)
				: new RunScanBatch($candidates, $windowEnd, false)
		;
	}

	/**
	 * The runs of the template of a pair by the index (WORKFLOW_TEMPLATE_ID, STARTED) in the order (STARTED, ID): the
	 * position of the batch is the start and the id of its last run. A batch reads the runs started up to the start
	 * of the K-th run of the template after the position, as a window does: the index does not keep the order by
	 * the id in PostgreSQL, and a batch unbounded would sort all the rest of the template.
	 *
	 * @param list<int> $templateIds the template of the pair
	 */
	private function fetchCatchUp(RunScanQuery $query, array $templateIds, DateTime $idleBefore): RunScanBatch
	{
		$end = $this->findCatchUpEnd($query, $templateIds);
		$select = $this->selectCandidates($query, $templateIds)
			->addSelect('STARTED')
			->where('MODIFIED', '<=', $idleBefore)
			->whereNotNull('STARTED')
			->setOrder(['STARTED' => 'ASC', 'ID' => 'ASC'])
		;
		$after = $query->after;
		if ($after !== null)
		{
			// the bound on the start alone is redundant, but PostgreSQL makes a range of the index only of it
			$select->where('STARTED', '>=', $after->referenceAt);
			$select->where(
				Query::filter()
					->logic('or')
					->where('STARTED', '>', $after->referenceAt)
					->where(
						Query::filter()
							->where('STARTED', $after->referenceAt)
							->where('ID', '>', $after->workflowId)
					)
			);
		}

		if ($end !== null)
		{
			$select->where('STARTED', '<=', $end);
		}

		$rows = $select->fetchAll();
		$candidates = $this->toCandidates($rows, $query);
		if (count($candidates) >= $query->limit)
		{
			$lastRow = $rows[count($rows) - 1];

			return new RunScanBatch($candidates, self::catchUpPosition($lastRow['ID'], $lastRow['STARTED']), false);
		}
		if ($end === null)
		{
			// the template is read through
			return new RunScanBatch($candidates, null, true);
		}

		// read up to the bound: the position is the last run started at it, the runs of the same start included
		$lastId = $this->findLastStartedAt($templateIds, $end);
		if ($lastId === null)
		{
			// the runs of the bound are gone since: the batch is read again from the same position
			return new RunScanBatch($candidates, $after, false);
		}

		return new RunScanBatch($candidates, self::catchUpPosition($lastId, $end), false);
	}

	/**
	 * The start of the K-th run of the template after the start of the position, by the index alone; null - the rest
	 * of the template is shorter. The runs of the start of the position are not counted: so many of them read before
	 * would hold the bound on the position.
	 *
	 * @param list<int> $templateIds
	 */
	private function findCatchUpEnd(RunScanQuery $query, array $templateIds): ?DateTime
	{
		$select = WorkflowInstanceTable::query()
			->setSelect(['STARTED'])
			->whereIn('WORKFLOW_TEMPLATE_ID', $templateIds)
			->whereNotNull('STARTED')
			->setOrder(['STARTED' => 'ASC'])
			->setOffset($query->windowRows - 1)
			->setLimit(1)
		;
		if ($query->after !== null)
		{
			$select->where('STARTED', '>', $query->after->referenceAt);
		}

		$row = $select->fetch();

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

	private static function catchUpPosition(mixed $workflowId, DateTime $started): RunScanCandidate
	{
		$workflowId = (string)$workflowId;

		// the position is no episode: the run stands for its key
		return new RunScanCandidate(
			$workflowId,
			0,
			mb_substr($workflowId, 0, RunScanCandidate::EPISODE_KEY_LENGTH),
			$started,
		);
	}

	/**
	 * The candidates of the templates: a suspended run without a live lock, or a running one whose lock expired;
	 * debugging runs are not read.
	 *
	 * @param list<int> $templateIds
	 */
	private function selectCandidates(RunScanQuery $query, array $templateIds): Query
	{
		$lockExpiredBefore = DateTime::createFromTimestamp(
			$query->now->getTimestamp() - WorkflowInstanceTable::LOCKED_TIME_INTERVAL,
		);

		return WorkflowInstanceTable::query()
			->registerRuntimeField(self::createEpisodeKeyField())
			->setSelect([...self::SELECT, self::EPISODE_KEY_FIELD])
			->whereIn('WORKFLOW_TEMPLATE_ID', $templateIds)
			->where(
				Query::filter()
					->logic('or')
					->where(
						Query::filter()
							->where('STATUS', \CBPWorkflowStatus::Suspended)
							->where(
								Query::filter()
									->logic('or')
									->whereNull('OWNED_UNTIL')
									->where('OWNED_UNTIL', '<', $query->now)
							)
					)
					->where(
						Query::filter()
							->where('STATUS', \CBPWorkflowStatus::Running)
							->where('OWNED_UNTIL', '<', $lockExpiredBefore)
					)
			)
			->where('STARTED_EVENT_TYPE', '!=', \CBPDocumentEventType::Debug)
			->setLimit($query->limit)
		;
	}

	/**
	 * @return list<RunScanCandidate>
	 */
	private function toCandidates(array $rows, RunScanQuery $query): array
	{
		$candidates = [];
		foreach ($rows as $row)
		{
			unset($row['STARTED']);
			$candidates[] = new RunScanCandidate(
				(string)$row['ID'],
				(int)$row['WORKFLOW_TEMPLATE_ID'],
				(string)$row[self::EPISODE_KEY_FIELD],
				$row['MODIFIED'],
				[...$row, self::ROW_PASS_MOMENT => $query->now],
			);
		}

		return $candidates;
	}

	/**
	 * The templates of the subscriptions that count already: a subscription counted from later than now - N has no
	 * idle run yet.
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
	 * The window of a read: the run K rows of the index (MODIFIED, ID) after the position among the runs idle for the
	 * threshold, whatever their templates. The query reads the covering index of the instances only, so a read takes
	 * at most K rows of it however few candidates the queue holds.
	 *
	 * @return RunScanCandidate|null the last run of the window, without a row; null - the window reaches the end
	 */
	private function findWindowEnd(RunScanQuery $query, ?DateTime $from, DateTime $upTo): ?RunScanCandidate
	{
		$select = WorkflowInstanceTable::query()
			->registerRuntimeField(self::createEpisodeKeyField())
			->setSelect(['ID', 'MODIFIED', self::EPISODE_KEY_FIELD])
			->where('MODIFIED', '<=', $upTo)
			->setOrder(['MODIFIED' => 'ASC', 'ID' => 'ASC'])
			->setOffset($query->windowRows - 1)
			->setLimit(1)
		;
		self::whereRange($select, $query->after, $from);
		if ($query->after === null && $from === null)
		{
			self::whereAfterHead($select);
		}

		$row = $select->fetch();
		if (!$row)
		{
			return null;
		}

		return new RunScanCandidate((string)$row['ID'], 0, (string)$row[self::EPISODE_KEY_FIELD], $row['MODIFIED']);
	}

	/**
	 * The window from the head of the queue is bounded below by a position before every run, in the shape of the
	 * range after a cursor: with the upper bound alone MySQL reads the whole table by another index and sorts it
	 * (1-1.6 s on a million runs instead of milliseconds).
	 */
	private static function whereAfterHead(Query $select): void
	{
		$head = DateTime::createFromTimestamp(0);
		$select->where('MODIFIED', '>=', $head);
		$select->where(
			Query::filter()
				->logic('or')
				->where('MODIFIED', '>', $head)
				->where(
					Query::filter()
						->where('MODIFIED', $head)
						->where('ID', '>', '')
				)
		);
	}

	/**
	 * The lower end of a read: strictly after the moment and the run of the position, and after the moment a band
	 * starts from. The bound on the moment alone is redundant, but PostgreSQL makes a range of the index only of it,
	 * not of the disjunction.
	 */
	private static function whereRange(Query $select, ?RunScanCandidate $after, ?DateTime $from): void
	{
		$isAfterFrom =
			$after !== null
			&& ($from === null || $after->referenceAt->getTimestamp() >= $from->getTimestamp())
		;
		if ($from !== null && !$isAfterFrom)
		{
			$select->where('MODIFIED', '>', $from);

			return;
		}
		if ($after === null)
		{
			return;
		}

		$select->where('MODIFIED', '>=', $after->referenceAt);
		$select->where(
			Query::filter()
				->logic('or')
				->where('MODIFIED', '>', $after->referenceAt)
				->where(
					Query::filter()
						->where('MODIFIED', $after->referenceAt)
						->where('ID', '>', $after->workflowId)
				)
		);
	}

	public function check(
		RunScanCandidate $candidate,
		RunScanSubscription $subscription,
		RunScanBudget $budget,
	): RunScanVerdict
	{
		$now = $candidate->row[self::ROW_PASS_MOMENT] ?? null;

		return $this->checker->check(
			$candidate,
			$subscription,
			$budget,
			$now instanceof DateTime ? $now : new DateTime(),
		);
	}

	public function takesDeferral(RunScanSubscription $subscription): bool
	{
		return self::getMode($subscription) === ProcessStallTrigger::MODE_STALL;
	}

	public function getVerdictGroup(RunScanSubscription $subscription): string
	{
		return self::getMode($subscription);
	}

	public function prepare(array $candidates, RunScanBudget $budget): void
	{
		$this->checker->prepare($candidates, $budget);
	}

	private static function getMode(RunScanSubscription $subscription): string
	{
		return ProcessStallTrigger::normalizeMode(
			$subscription->conditions->getParam(ProcessStallTrigger::PROPERTY_MODE),
		);
	}

	public function readsOutsideInstance(): bool
	{
		return false;
	}

	/**
	 * A mark is obsolete once its run advanced to another episode or is gone.
	 */
	public function filterObsoleteMarks(array $marks): array
	{
		$workflowIds = array_values(array_unique(array_map(
			static fn(array $mark): string => (string)$mark['workflowId'],
			$marks,
		)));
		if ($workflowIds === [])
		{
			return [];
		}

		$currentKeys = [];
		$rows = WorkflowInstanceTable::query()
			->registerRuntimeField(self::createEpisodeKeyField())
			->setSelect(['ID', self::EPISODE_KEY_FIELD])
			->whereIn('ID', $workflowIds)
			->fetchAll()
		;
		foreach ($rows as $row)
		{
			$currentKeys[(string)$row['ID']] = (string)$row[self::EPISODE_KEY_FIELD];
		}

		$obsolete = [];
		foreach ($marks as $markId => $mark)
		{
			$currentKey = $currentKeys[(string)$mark['workflowId']] ?? null;
			if ($currentKey !== (string)$mark['episodeKey'])
			{
				$obsolete[] = (int)$markId;
			}
		}

		return $obsolete;
	}

	/**
	 * MODIFIED as a text of the database: the same expression makes the key of a candidate and is compared with
	 * the keys of the marks.
	 */
	private static function createEpisodeKeyField(): ExpressionField
	{
		$helper = Application::getConnection()->getSqlHelper();
		$expression = str_replace(
			['%', self::FIELD_PLACEHOLDER],
			['%%', '%s'],
			$helper->formatDate(self::EPISODE_KEY_FORMAT, self::FIELD_PLACEHOLDER),
		);

		return new ExpressionField(self::EPISODE_KEY_FIELD, $expression, ['MODIFIED']);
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
}
