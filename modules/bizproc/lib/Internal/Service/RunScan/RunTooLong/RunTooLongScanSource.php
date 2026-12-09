<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunScan\RunTooLong;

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
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Type\DateTime;

/**
 * The source of the node «Процесс выполняется дольше N»: the live runs of the new editor that started N ago or
 * earlier. A run has one episode, so its key is a constant; debugging runs are dropped in the query, the status is
 * not filtered - the instances are the live runs.
 *
 * The queue is the one of the index (WORKFLOW_TEMPLATE_ID, STARTED) over the templates of the subscriptions in the
 * order (STARTED, ID). A read goes up to the end of a slice of STARTED the estimate of the density gives
 * ({@see RunTooLongSlice}), so a dense second does not sort the tail of the queue and a sparse history is not read
 * a step at a time. A read that is not full answers the end of its slice as a position past the whole second
 * ({@see self::SECOND_END_ID}). The templates are read by chunks of the same query merged by (STARTED, ID): a long
 * list in one IN makes MySQL read the rows by Multi-Range Read, eight times dearer.
 *
 * The verdict does not depend on the subscription: the subscriptions of a threshold are decided once, and the wait of
 * a run is told once a pass with the tasks in work of a portion read at once.
 */
final class RunTooLongScanSource implements RunScanGroupingSource, RunScanPreparingSource
{
	public const EPISODE_KEY = 'run';
	public const VERDICT_GROUP = 'run';
	/** The moment of the pass the candidate was read for, kept in its row for the check. */
	public const ROW_PASS_MOMENT = 'RUN_SCAN_NOW';
	/** The run of a position at the end of a slice: every run started up to its moment is read. */
	public const SECOND_END_ID = 'run-too-long-second-end';
	/** Templates of one query at most. */
	public const TEMPLATE_CHUNK = 500;

	private const SELECT = ['ID', 'WORKFLOW_TEMPLATE_ID', 'STARTED', 'MODIFIED', 'OWNER_ID', 'OWNED_UNTIL'];
	private const HEAD_FIELD = 'HEAD_STARTED';

	private readonly RunTooLongCandidateChecker $checker;
	private readonly RunTooLongSliceSettings $settings;
	private readonly int $templateChunk;
	private ?RunTooLongSlice $windowSlice = null;
	/** @var array<string, RunTooLongSlice> by the bounds of the band */
	private array $bandSlices = [];

	/** @var array<int, bool> whether a template is of the new editor, by its id */
	private array $nodeTemplates = [];

	/**
	 * @param int $templateChunk the templates of one query at most
	 */
	public function __construct(
		?RunTooLongCandidateChecker $checker = null,
		?RunTooLongSliceSettings $settings = null,
		int $templateChunk = self::TEMPLATE_CHUNK,
	)
	{
		$this->checker = $checker ?? new RunTooLongCandidateChecker();
		$this->settings = $settings ?? new RunTooLongSliceSettings();
		$this->templateChunk = max(1, $templateChunk);
	}

	public function fetch(RunScanQuery $query): RunScanBatch
	{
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
			RunScanReadMode::Window => $this->fetchWindow($query, $templateIds),
			RunScanReadMode::Band => $this->fetchBand($query, $templateIds),
			RunScanReadMode::CatchUp => $this->fetchCatchUp($query, $templateIds),
		};
	}

	/**
	 * The queue after the cursor up to the runs started N ago for the lowest N. From the head the read starts at the
	 * earliest start of the templates and the estimate starts anew.
	 *
	 * @param list<int> $templateIds
	 */
	private function fetchWindow(RunScanQuery $query, array $templateIds): RunScanBatch
	{
		$upper = $query->getIdleBefore()->getTimestamp();
		$after = $query->after;
		$this->windowSlice ??= new RunTooLongSlice($this->settings);
		if ($after === null)
		{
			$head = $this->findHead($templateIds);
			if ($head === null || $head > $upper)
			{
				return new RunScanBatch([], null, true);
			}

			$this->windowSlice->reset();
			$from = $head;
		}
		else
		{
			$from = $after->referenceAt->getTimestamp();
		}

		return $this->readSlice($query, $templateIds, $this->windowSlice, $from, $upper, $after, $after === null);
	}

	/**
	 * The runs started in (bandFrom; bandTo], after the position if it is given, up to the runs started N ago.
	 *
	 * @param list<int> $templateIds
	 */
	private function fetchBand(RunScanQuery $query, array $templateIds): RunScanBatch
	{
		$bandFrom = $query->bandFrom->getTimestamp();
		$upper = min($query->bandTo->getTimestamp(), $query->getIdleBefore()->getTimestamp());
		$after = $query->after;
		if ($after !== null && $after->referenceAt->getTimestamp() < $bandFrom)
		{
			$after = null;
		}
		$from = $after?->referenceAt->getTimestamp() ?? $bandFrom;
		// a position of a run at the upper second leaves the runs of that second with greater ids to read
		$isPastWholeSecond = $after === null || $after->workflowId === self::SECOND_END_ID;
		if ($from > $upper || ($from === $upper && $isPastWholeSecond))
		{
			return new RunScanBatch([], null, true);
		}

		$key = $bandFrom . ':' . $query->bandTo->getTimestamp();
		$this->bandSlices[$key] ??= new RunTooLongSlice($this->settings);
		if ($after === null)
		{
			// the band starts strictly after its lower moment, as a position past that whole second does
			$after = self::secondEndPosition($bandFrom);
		}

		return $this->readSlice($query, $templateIds, $this->bandSlices[$key], $from, $upper, $after, false);
	}

	/**
	 * One read of the queue from the moment up to the end of the slice the estimate gives.
	 *
	 * @param list<int> $templateIds
	 * @param bool $isFromHead the lower bound is the head: the runs started at its moment are read too
	 */
	private function readSlice(
		RunScanQuery $query,
		array $templateIds,
		RunTooLongSlice $slice,
		int $from,
		int $upper,
		?RunScanCandidate $after,
		bool $isFromHead,
	): RunScanBatch
	{
		$limit = min($query->limit, $query->windowRows);
		$end = $slice->getEnd($from, $upper);
		$endMoment = DateTime::createFromTimestamp($end);
		$headMoment = DateTime::createFromTimestamp($from);

		$rows = $this->readByChunks(
			$templateIds,
			$limit,
			static function (Query $select) use ($after, $endMoment, $headMoment, $isFromHead): void {
				if ($isFromHead)
				{
					$select->where('STARTED', '>=', $headMoment);
				}
				elseif ($after !== null)
				{
					self::whereAfter($select, $after);
				}
				$select->where('STARTED', '<=', $endMoment);
			},
		);

		$lastRow = $rows === [] ? null : $rows[count($rows) - 1];
		$slice->record($from, $end, count($rows), $limit, $lastRow ? self::startOf($lastRow) : null);

		$candidates = $this->toCandidates($rows, $query);
		$last = $candidates === [] ? null : $candidates[count($candidates) - 1];
		if (count($candidates) >= $limit)
		{
			return new RunScanBatch($candidates, $last, false);
		}
		if ($end < $upper)
		{
			return new RunScanBatch($candidates, self::secondEndPosition($end), false);
		}

		return new RunScanBatch($candidates, $last, true);
	}

	/**
	 * The runs of the template of a pair by the index (WORKFLOW_TEMPLATE_ID, STARTED) in the order (STARTED, ID) up to
	 * the runs started N ago: the position of the batch is the start and the id of its last run. A batch reads the runs
	 * started up to the start of the K-th run of the template after the position, as a window does: the index does not
	 * keep the order by the id in PostgreSQL, and a batch unbounded would sort all the rest of the template.
	 *
	 * @param list<int> $templateIds the template of the pair
	 */
	private function fetchCatchUp(RunScanQuery $query, array $templateIds): RunScanBatch
	{
		$upper = $query->getIdleBefore();
		$end = $this->findCatchUpEnd($query, $templateIds);
		$isBoundedByEnd = $end !== null && $end->getTimestamp() < $upper->getTimestamp();
		$after = $query->after;

		$select = $this->selectCandidates($templateIds, min($query->limit, $query->windowRows))
			->where('STARTED', '<=', $isBoundedByEnd ? $end : $upper)
		;
		if ($after !== null)
		{
			self::whereAfter($select, $after);
		}

		$rows = $select->fetchAll();
		$candidates = $this->toCandidates($rows, $query);
		if (count($candidates) >= min($query->limit, $query->windowRows))
		{
			$lastRow = $rows[count($rows) - 1];

			return new RunScanBatch($candidates, self::catchUpPosition($lastRow['ID'], $lastRow['STARTED']), false);
		}
		if (!$isBoundedByEnd)
		{
			// the template is read through up to the runs started N ago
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

	/**
	 * The earliest start of the runs of the templates, by the index alone. It is only the lower bound of the queue, so
	 * debugging runs are not dropped: the filter would read every row of the templates.
	 *
	 * @param list<int> $templateIds
	 * @return int|null null - the templates have no started run
	 */
	private function findHead(array $templateIds): ?int
	{
		$head = null;
		foreach (array_chunk($templateIds, $this->templateChunk) as $chunk)
		{
			$rows = WorkflowInstanceTable::query()
				->registerRuntimeField(new ExpressionField(
					self::HEAD_FIELD,
					'MIN(%s)',
					['STARTED'],
					['data_type' => 'datetime'],
				))
				->setSelect(['WORKFLOW_TEMPLATE_ID', self::HEAD_FIELD])
				->whereIn('WORKFLOW_TEMPLATE_ID', $chunk)
				->setGroup(['WORKFLOW_TEMPLATE_ID'])
				->fetchAll()
			;
			foreach ($rows as $row)
			{
				$started = $row[self::HEAD_FIELD] ?? null;
				if ($started instanceof DateTime)
				{
					$head = min($head ?? PHP_INT_MAX, $started->getTimestamp());
				}
			}
		}

		return $head;
	}

	/**
	 * The same read over each chunk of the templates, merged by (STARTED, ID): the first rows of the merge are the
	 * first rows of the read over all the templates.
	 *
	 * @param list<int> $templateIds
	 * @param \Closure(Query): void $bound the bounds of the read on STARTED and the position
	 * @return list<array>
	 */
	private function readByChunks(array $templateIds, int $limit, \Closure $bound): array
	{
		$rows = [];
		foreach (array_chunk($templateIds, $this->templateChunk) as $index => $chunk)
		{
			$select = $this->selectCandidates($chunk, $limit);
			$bound($select);
			$chunkRows = $select->fetchAll();
			// the first rows of each step of the merge are kept only: twice the limit at most is held at once
			$rows = $index === 0 ? $chunkRows : self::mergeFirst($rows, $chunkRows, $limit);
		}

		return $rows;
	}

	/**
	 * The first rows of two reads in the order (STARTED, ID), each read in that order already. The ids of the runs are
	 * of one length and alphabet, so their bytes are in the order of the database.
	 *
	 * @return list<array>
	 */
	private static function mergeFirst(array $left, array $right, int $limit): array
	{
		$merged = [];
		$i = 0;
		$j = 0;
		while (count($merged) < $limit && ($i < count($left) || $j < count($right)))
		{
			$takeLeft =
				$j >= count($right)
				|| (
					$i < count($left)
					&& (
						(self::startOf($left[$i]) <=> self::startOf($right[$j]))
						?: strcmp((string)$left[$i]['ID'], (string)$right[$j]['ID'])
					) <= 0
				)
			;
			$merged[] = $takeLeft ? $left[$i++] : $right[$j++];
		}

		return $merged;
	}

	/**
	 * The started runs of the templates in the order (STARTED, ID); debugging runs are not read.
	 *
	 * @param list<int> $templateIds
	 */
	private function selectCandidates(array $templateIds, int $limit): Query
	{
		return WorkflowInstanceTable::query()
			->setSelect(self::SELECT)
			->whereIn('WORKFLOW_TEMPLATE_ID', $templateIds)
			->whereNotNull('STARTED')
			->where('STARTED_EVENT_TYPE', '!=', \CBPDocumentEventType::Debug)
			->setOrder(['STARTED' => 'ASC', 'ID' => 'ASC'])
			->setLimit($limit)
		;
	}

	/**
	 * Strictly after the position: past the whole second of a position at the end of a slice, else after its start and
	 * run. The bound on the start alone is redundant, but PostgreSQL makes a range of the index only of it, not of the
	 * disjunction.
	 */
	private static function whereAfter(Query $select, RunScanCandidate $after): void
	{
		if ($after->workflowId === self::SECOND_END_ID)
		{
			$select->where('STARTED', '>', $after->referenceAt);

			return;
		}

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

	private static function secondEndPosition(int $moment): RunScanCandidate
	{
		return new RunScanCandidate(self::SECOND_END_ID, 0, self::EPISODE_KEY, DateTime::createFromTimestamp($moment));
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

	private static function startOf(array $row): int
	{
		return $row['STARTED'] instanceof DateTime ? $row['STARTED']->getTimestamp() : 0;
	}

	/**
	 * @return list<RunScanCandidate>
	 */
	private function toCandidates(array $rows, RunScanQuery $query): array
	{
		$candidates = [];
		foreach ($rows as $row)
		{
			$candidates[] = new RunScanCandidate(
				(string)$row['ID'],
				(int)$row['WORKFLOW_TEMPLATE_ID'],
				self::EPISODE_KEY,
				$row['STARTED'],
				[...$row, self::ROW_PASS_MOMENT => $query->now],
			);
		}

		return $candidates;
	}

	/**
	 * The templates of the subscriptions that count already: a subscription counted from later than now - N has no
	 * run older than N since it counts.
	 *
	 * @return list<int>
	 */
	private function getCountedTemplateIds(RunScanQuery $query): array
	{
		$templateIds = [];
		foreach ($query->subscriptions as $subscription)
		{
			$countedSince = $query->now->getTimestamp() - $subscription->conditions->thresholdSeconds;
			if ($subscription->countedFrom->getTimestamp() > $countedSince)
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

		foreach (array_chunk($unknown, $this->templateChunk) as $chunk)
		{
			foreach ($chunk as $templateId)
			{
				$this->nodeTemplates[$templateId] = false;
			}

			$rows = WorkflowTemplateTable::query()
				->setSelect(['ID'])
				->whereIn('ID', $chunk)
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
		$now = $candidate->row[self::ROW_PASS_MOMENT] ?? null;

		return $this->checker->check($candidate, $budget, $now instanceof DateTime ? $now : new DateTime());
	}

	public function getVerdictGroup(RunScanSubscription $subscription): string
	{
		return self::VERDICT_GROUP;
	}

	public function prepare(array $candidates, RunScanBudget $budget): void
	{
		$this->checker->prepare($candidates, $budget);
	}

	public function readsOutsideInstance(): bool
	{
		return false;
	}

	/**
	 * A run has one episode: its mark is never obsolete while the run lives.
	 */
	public function filterObsoleteMarks(array $marks): array
	{
		return [];
	}
}
