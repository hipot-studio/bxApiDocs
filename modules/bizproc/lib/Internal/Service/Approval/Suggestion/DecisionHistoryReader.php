<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Approval\Suggestion;

use Bitrix\Bizproc\Internal\Entity\Document\DocumentComplexType;
use Bitrix\Bizproc\Internal\Model\Approval\RuleSetTable;
use Bitrix\Bizproc\Internal\Repository\Approval\AutoDecisionRepository;
use Bitrix\Bizproc\Internal\Service\Approval\Suggestion\Dto\Decision;
use Bitrix\Bizproc\Workflow\Task\TaskTable;
use Bitrix\Bizproc\Workflow\Task\TaskUserTable;
use Bitrix\Main\Type\DateTime;

/**
 * Reads the own manual answers "yes" and "no" of an employee on approval tasks of one document type:
 * the latest answer per document, newest first.
 *
 * The answers are read by the index (USER_ID, STATUS) of b_bp_task_user, one stream per status, in batches
 * by the key from the youngest rows, with a ceiling of the rows looked through by both streams together.
 * The period is checked on the rows read, not in the query: the table has no index by DATE_UPDATE, so a filter
 * by it would make the database scan the old rows of the user unbounded. A row older than the period still
 * counts toward the ceiling, and the stream is not stopped by the date: the key and DATE_UPDATE are not
 * ordered alike.
 * Left out are the answers marked as taken by the automation, every answer inside the window of the early
 * automation - from the first set of the rules on the portal to the moment the marks started to be written -
 * and the answers on tasks closed by their timeout, which the performers never gave.
 */
class DecisionHistoryReader
{
	public const PERIOD_DAYS = 180;
	public const READ_CEILING = 5000;
	public const BATCH = 500;
	/** the marks of the automation are written since this moment, server time */
	public const MARK_START = '2026-10-08 00:00:00';

	private const ACTIVITY = 'ApproveActivity';

	private const STATUSES = [
		\CBPTaskUserStatus::Yes,
		\CBPTaskUserStatus::No,
	];

	public function __construct(
		private readonly AutoDecisionRepository $marks = new AutoDecisionRepository(),
	)
	{
	}

	/**
	 * @return list<Decision>
	 */
	public function read(int $userId, DocumentComplexType $type, DateTime $now): array
	{
		if ($userId <= 0)
		{
			return [];
		}

		$since = (clone $now)->add('-' . self::PERIOD_DAYS . ' days');
		$window = $this->earlyAutomationWindow();
		$ceiling = $this->readCeiling();

		/** @var array<int, ?int> $cursors the smallest id read so far by status, null before the first batch */
		$cursors = array_fill_keys(self::STATUSES, null);
		$latest = [];
		$read = 0;

		while ($cursors && $read < $ceiling)
		{
			$status = $this->nextStream($cursors);
			$limit = min($this->batchSize(), $ceiling - $read);

			$rows = $this->readBatch($userId, $status, $cursors[$status], $limit);
			$read += count($rows);

			if (count($rows) < $limit)
			{
				unset($cursors[$status]);
			}
			else
			{
				$cursors[$status] = (int)end($rows)['ID'];
			}

			foreach ($this->decisionsOf($rows, $userId, $status, $type, $since, $window) as $key => $candidate)
			{
				if (!isset($latest[$key]) || $this->isLater($candidate, $latest[$key]))
				{
					$latest[$key] = $candidate;
				}
			}
		}

		usort($latest, fn(array $a, array $b) => $this->isLater($a, $b) ? -1 : 1);

		return array_map(static fn(array $item) => $item['decision'], $latest);
	}

	protected function readCeiling(): int
	{
		return self::READ_CEILING;
	}

	protected function batchSize(): int
	{
		return self::BATCH;
	}

	/**
	 * One batch of one stream: the rows of one status below the cursor, from the youngest by the key,
	 * whatever their date.
	 *
	 * @return list<array{ID: int|string, TASK_ID: int|string, DATE_UPDATE: DateTime}>
	 */
	protected function readBatch(int $userId, int $status, ?int $cursor, int $limit): array
	{
		$query
			= TaskUserTable::query()
				->setSelect(['ID', 'TASK_ID', 'DATE_UPDATE'])
				->where('USER_ID', $userId)
				->where('STATUS', $status)
		;
		if ($cursor !== null)
		{
			$query->where('ID', '<', $cursor);
		}

		return $query
			->setOrder(['ID' => 'DESC'])
			->setLimit($limit)
			->fetchAll()
		;
	}

	/**
	 * The creation date of the first set of the rules on the portal, null when there is no set at all.
	 */
	protected function earliestRuleSetDate(): ?DateTime
	{
		$row
			= RuleSetTable::query()
				->setSelect(['CREATED_DATE'])
				->whereNotNull('CREATED_DATE')
				->setOrder(['CREATED_DATE' => 'ASC'])
				->setLimit(1)
				->fetch()
		;

		$date = $row['CREATED_DATE'] ?? null;

		return $date instanceof DateTime ? $date : null;
	}

	/**
	 * @return array{0: int, 1: int}|null the timestamps [from, to) of the early automation, null for no window
	 */
	private function earlyAutomationWindow(): ?array
	{
		$from = $this->earliestRuleSetDate();
		if ($from === null)
		{
			return null;
		}

		$to = (new DateTime(self::MARK_START, 'Y-m-d H:i:s'))->getTimestamp();
		if ($from->getTimestamp() >= $to)
		{
			return null;
		}

		return [$from->getTimestamp(), $to];
	}

	/**
	 * The stream whose next rows are the youngest: the one with the greater boundary id. A stream that has
	 * not been read yet has no boundary and goes first.
	 *
	 * @param array<int, ?int> $cursors
	 */
	private function nextStream(array $cursors): int
	{
		$next = null;
		foreach ($cursors as $status => $cursor)
		{
			if ($cursor === null)
			{
				return $status;
			}

			if ($next === null || $cursor > $cursors[$next])
			{
				$next = $status;
			}
		}

		return $next;
	}

	/**
	 * @param list<array{ID: int|string, TASK_ID: int|string, DATE_UPDATE: DateTime}> $rows
	 * @param array{0: int, 1: int}|null $window
	 * @return array<string, array{decision: Decision, rowId: int}> by the key of the document
	 */
	private function decisionsOf(
		array $rows,
		int $userId,
		int $status,
		DocumentComplexType $type,
		DateTime $since,
		?array $window,
	): array
	{
		$answers = [];
		$sinceTimestamp = $since->getTimestamp();
		foreach ($rows as $row)
		{
			$date = $row['DATE_UPDATE'] ?? null;
			if (!$date instanceof DateTime)
			{
				continue;
			}

			$timestamp = $date->getTimestamp();
			if ($timestamp < $sinceTimestamp)
			{
				continue;
			}

			if ($window !== null && $timestamp >= $window[0] && $timestamp < $window[1])
			{
				continue;
			}

			$answers[(int)$row['TASK_ID']] = [
				'rowId' => (int)$row['ID'],
				'date' => $date,
			];
		}

		if (!$answers)
		{
			return [];
		}

		$documents = $this->documentsOf(array_keys($answers), $type);
		$marks = $this->marks->getByTaskIds(array_keys($documents));

		$decisions = [];
		foreach ($documents as $taskId => $documentId)
		{
			if (isset($marks[$taskId][$userId]))
			{
				continue;
			}

			$decision = [
				'decision' => new Decision(
					taskId: $taskId,
					documentId: $documentId,
					approve: $status === \CBPTaskUserStatus::Yes,
					decidedAt: $answers[$taskId]['date'],
				),
				'rowId' => $answers[$taskId]['rowId'],
			];

			$key = implode('@', $documentId);
			if (!isset($decisions[$key]) || $this->isLater($decision, $decisions[$key]))
			{
				$decisions[$key] = $decision;
			}
		}

		return $decisions;
	}

	/**
	 * The documents of the approval tasks whose process is of a template of the document type.
	 *
	 * A task closed by its timeout is left out: the performers still waiting on it get "no" without having
	 * answered ({@see \CBPTaskService::update()}).
	 *
	 * @param int[] $taskIds
	 * @return array<int, array{0: string, 1: string, 2: string}> by task
	 */
	private function documentsOf(array $taskIds, DocumentComplexType $type): array
	{
		$rows
			= TaskTable::query()
				->setSelect([
					'ID',
					'DOCUMENT_MODULE_ID' => 'WORKFLOW_STATE.MODULE_ID',
					'DOCUMENT_ENTITY' => 'WORKFLOW_STATE.ENTITY',
					'DOCUMENT_ID' => 'WORKFLOW_STATE.DOCUMENT_ID',
					'TYPE_MODULE_ID' => 'WORKFLOW_STATE.TEMPLATE.MODULE_ID',
					'TYPE_ENTITY' => 'WORKFLOW_STATE.TEMPLATE.ENTITY',
					'TYPE_DOCUMENT_TYPE' => 'WORKFLOW_STATE.TEMPLATE.DOCUMENT_TYPE',
				])
				->whereIn('ID', $taskIds)
				->where('ACTIVITY', self::ACTIVITY)
				->whereNot('STATUS', \CBPTaskStatus::Timeout)
				->exec()
		;

		$documents = [];
		while ($row = $rows->fetch())
		{
			$rowType = [
				(string)$row['TYPE_MODULE_ID'],
				(string)$row['TYPE_ENTITY'],
				(string)$row['TYPE_DOCUMENT_TYPE'],
			];
			if ($rowType !== $type->toArray())
			{
				continue;
			}

			$documentId = [
				(string)$row['DOCUMENT_MODULE_ID'],
				(string)$row['DOCUMENT_ENTITY'],
				(string)$row['DOCUMENT_ID'],
			];
			if (in_array('', $documentId, true))
			{
				continue;
			}

			$documents[(int)$row['ID']] = $documentId;
		}

		return $documents;
	}

	/**
	 * @param array{decision: Decision, rowId: int} $a
	 * @param array{decision: Decision, rowId: int} $b
	 */
	private function isLater(array $a, array $b): bool
	{
		$aTime = $a['decision']->decidedAt->getTimestamp();
		$bTime = $b['decision']->decidedAt->getTimestamp();

		return $aTime === $bTime ? $a['rowId'] > $b['rowId'] : $aTime > $bTime;
	}
}
