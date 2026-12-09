<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Diagnostics\TemplateJournal;

use Bitrix\Bizproc\Service\Entity\TrackingTable;
use Bitrix\Bizproc\Workflow\Entity\WorkflowStateTable;
use Bitrix\Main\Application;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\Type\DateTime;

/**
 * Reads the journal of one template from the newest processes backwards, alternating a portion of processes
 * with their records, until the period or the query budget of either table is over.
 *
 * Every query reads by an index and returns at most SamplingLimits::$rowsPerQuery rows; the journal query has
 * no ORDER BY, so a full answer may be an arbitrary part of the records and is never taken as is.
 */
final class TemplateJournalReader
{
	private int $stateQueries = 0;
	private int $trackingQueries = 0;
	private bool $truncated = false;

	/** @var list<array{id:string, started:int}> processes whose records are not read yet, newest first */
	private array $pending = [];

	private int $cursor = 0;
	private bool $cursorInclusive = true;
	private bool $periodExhausted = false;

	public function __construct(
		private readonly SamplingLimits $limits = new SamplingLimits(),
	)
	{
	}

	/**
	 * @param string[]|null $actionNames null - all activities, [] - none
	 */
	public function read(JournalFilter $filter, ?array $actionNames): JournalSample
	{
		if ($actionNames === [])
		{
			return JournalSample::empty();
		}

		$this->reset($filter);

		$records = [];
		$processCount = 0;
		$oldestStarted = null;
		$batchSize = $this->limits->rowsPerQuery;

		while (true)
		{
			if (empty($this->pending) && !$this->readNextPortion($filter))
			{
				break;
			}

			if ($this->trackingQueries >= $this->limits->maxTrackingQueries)
			{
				$this->truncated = true;
				break;
			}

			$batch = array_slice($this->pending, 0, $batchSize);
			$rows = $this->readRecords(array_column($batch, 'id'), $filter->types, $actionNames);

			if (count($rows) >= $this->limits->rowsPerQuery && count($batch) > 1)
			{
				$batchSize = (int)ceil(count($batch) / 2);

				continue;
			}

			$this->pending = array_slice($this->pending, count($batch));
			array_push($records, ...$rows);

			if (count($rows) >= $this->limits->rowsPerQuery)
			{
				$this->truncated = true;

				continue;
			}

			$processCount += count($batch);
			$oldestStarted = min($oldestStarted ?? PHP_INT_MAX, ...array_column($batch, 'started'));
		}

		usort(
			$records,
			static fn(array $left, array $right): int =>
				[$right['modified'], $right['id']] <=> [$left['modified'], $left['id']]
		);

		return new JournalSample(
			$records,
			$processCount,
			$this->truncated,
			$oldestStarted,
			$this->stateQueries,
			$this->trackingQueries,
		);
	}

	private function reset(JournalFilter $filter): void
	{
		$this->stateQueries = 0;
		$this->trackingQueries = 0;
		$this->truncated = false;
		$this->pending = [];
		$this->cursor = $filter->to->getTimestamp();
		$this->cursorInclusive = true;
		$this->periodExhausted = false;
	}

	/**
	 * Fills the pending processes with the next portion by start time.
	 *
	 * A full portion may have cut the processes of its oldest second in the middle, so that second is dropped
	 * and read again by the next portion. A full portion of a single second cannot be split this way: it is
	 * taken whole, the rest of that second is skipped, and the sample is marked truncated.
	 *
	 * @return bool false when there is nothing left to read
	 */
	private function readNextPortion(JournalFilter $filter): bool
	{
		while (empty($this->pending))
		{
			if ($this->periodExhausted)
			{
				return false;
			}

			if ($this->stateQueries >= $this->limits->maxStateQueries)
			{
				$this->truncated = true;

				return false;
			}

			$portion = $this->readProcesses($filter);
			if (count($portion) < $this->limits->rowsPerQuery)
			{
				$this->periodExhausted = true;
				$this->pending = $portion;

				continue;
			}

			$oldestSecond = $portion[array_key_last($portion)]['started'];
			if ($portion[0]['started'] === $oldestSecond)
			{
				$this->pending = $portion;
				$this->cursorInclusive = false;
				$this->truncated = true;
			}
			else
			{
				$this->pending = array_values(array_filter(
					$portion,
					static fn(array $process): bool => $process['started'] !== $oldestSecond,
				));
				$this->cursorInclusive = true;
			}

			$this->cursor = $oldestSecond;
		}

		return true;
	}

	/**
	 * @return list<array{id:string, started:int}>
	 */
	private function readProcesses(JournalFilter $filter): array
	{
		$this->stateQueries++;

		$rows = WorkflowStateTable::query()
			->setSelect(['ID', 'STARTED'])
			->where('WORKFLOW_TEMPLATE_ID', $filter->templateId)
			->where('STARTED', '>=', $filter->from)
			->where('STARTED', $this->cursorInclusive ? '<=' : '<', DateTime::createFromTimestamp($this->cursor))
			->setOrder(['STARTED' => 'DESC'])
			->setLimit($this->limits->rowsPerQuery)
			->fetchAll()
		;

		return array_map(
			static fn(array $row): array => [
				'id' => (string)$row['ID'],
				'started' => $row['STARTED']->getTimestamp(),
			],
			$rows,
		);
	}

	/**
	 * @param string[] $workflowIds
	 * @param int[] $types
	 * @param string[]|null $actionNames
	 */
	private function readRecords(array $workflowIds, array $types, ?array $actionNames): array
	{
		$this->trackingQueries++;

		$helper = Application::getConnection()->getSqlHelper();
		$query = TrackingTable::query()
			->registerRuntimeField(new ExpressionField(
				'NOTE_START',
				$helper->getSubstrFunction('%s', 1, JournalSample::NOTE_LIMIT),
				['ACTION_NOTE'],
			))
			->registerRuntimeField(new ExpressionField('NOTE_HASH', $helper->getSha1Function('%s'), ['ACTION_NOTE']))
			->setSelect([
				'ID',
				'WORKFLOW_ID',
				'TYPE',
				'MODIFIED',
				'ACTION_NAME',
				'ACTION_TITLE',
				'NOTE_START',
				'NOTE_HASH',
			])
			->whereIn('WORKFLOW_ID', $workflowIds)
			->whereIn('TYPE', $types)
			->setLimit($this->limits->rowsPerQuery)
		;

		if ($actionNames !== null)
		{
			$query->whereIn('ACTION_NAME', array_values($actionNames));
		}

		return array_map(
			static function (array $row): array {
				$note = (string)($row['NOTE_START'] ?? '');
				$isCut = mb_strlen($note) >= JournalSample::NOTE_LIMIT;

				return [
					'id' => (int)$row['ID'],
					'workflowId' => (string)$row['WORKFLOW_ID'],
					'type' => (int)$row['TYPE'],
					'modified' => $row['MODIFIED'] instanceof DateTime ? $row['MODIFIED']->getTimestamp() : 0,
					'actionName' => (string)$row['ACTION_NAME'],
					'actionTitle' => (string)($row['ACTION_TITLE'] ?? ''),
					'note' => $note,
					'noteHash' => $isCut ? (string)($row['NOTE_HASH'] ?? '') : '',
				];
			},
			$query->fetchAll(),
		);
	}
}
