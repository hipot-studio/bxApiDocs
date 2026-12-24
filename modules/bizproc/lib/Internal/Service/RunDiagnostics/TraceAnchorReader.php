<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunDiagnostics;

use Bitrix\Bizproc\Internal\Entity\Debugger\TraceType;
use Bitrix\Bizproc\Internal\Model\Debugger\DebugTraceTable;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\Web\Json;

/**
 * The rows of the trace of a debug session a node of the scheme leads to: the last start, outcome, skip and error
 * of every node. The trace is read from its end page by page, the whole of it.
 */
final class TraceAnchorReader
{
	private const PAGE_SIZE = 1000;

	public const KIND_START = 'start';
	public const KIND_OUTCOME = 'outcome';
	public const KIND_SKIP = 'skip';
	public const KIND_ERROR = 'error';

	private const KEYS = [
		'CBPWorkflow::executeActivity' => self::KIND_START,
		'CBPWorkflow::closeActivity' => self::KIND_OUTCOME,
		'CBPWorkflow::skipActivity' => self::KIND_SKIP,
	];

	/**
	 * @return array<string, array{start: ?int, outcome: ?int, skip: ?int, error: ?int}> node name => trace row ids
	 */
	public function read(int $debugSessionId, ActivityOwnerMap $map): array
	{
		return $this->readAll($debugSessionId, $map)->anchors;
	}

	public function readAll(int $debugSessionId, ActivityOwnerMap $map): TraceReading
	{
		if ($debugSessionId <= 0)
		{
			return new TraceReading([], [], []);
		}

		return self::pickAll($this->readTrace($debugSessionId), $map);
	}

	/**
	 * Rows of the trace that can be anchors, newest first.
	 */
	private function readTrace(int $debugSessionId): \Generator
	{
		$lastId = null;
		do
		{
			$query = DebugTraceTable::query()
				->setSelect(['ID', 'KEY', 'TYPE', 'CONTEXT', 'TIMESTAMP'])
				->where('DEBUG_SESSION_ID', $debugSessionId)
				->where(
					(new ConditionTree())
						->logic(ConditionTree::LOGIC_OR)
						->whereIn('KEY', array_keys(self::KEYS))
						->where('TYPE', TraceType::Error->value)
				)
				->setOrder(['ID' => 'DESC'])
				->setLimit(self::PAGE_SIZE)
			;
			if ($lastId !== null)
			{
				$query->where('ID', '<', $lastId);
			}
			$rows = $query->fetchAll();

			foreach ($rows as $row)
			{
				$lastId = (int)$row['ID'];

				yield $row;
			}
		}
		while (count($rows) === self::PAGE_SIZE);
	}

	/**
	 * @param iterable<array{ID: int|string, KEY: string, TYPE: string, CONTEXT: string|array|null}> $rows newest first
	 * @return array<string, array{start: ?int, outcome: ?int, skip: ?int, error: ?int}>
	 */
	public static function pick(iterable $rows, ActivityOwnerMap $map): array
	{
		return self::pickAll($rows, $map)->anchors;
	}

	/**
	 * One pass over the trace, newest rows first. An activity is closed or open by the newest of its start, outcome
	 * and skip rows; an error row closes nothing. A node is open by the newest start among its activities.
	 *
	 * @param iterable<array{ID: int|string, KEY: string, TYPE: string, CONTEXT: string|array|null, TIMESTAMP?: mixed}>
	 *     $rows newest first
	 */
	public static function pickAll(iterable $rows, ActivityOwnerMap $map): TraceReading
	{
		$anchors = [];
		// activity name => kind of its newest start, outcome or skip row
		$lastPassKinds = [];
		$closedActivities = [];
		$openStarts = [];
		$openStartTimes = [];
		// nodes whose newest start is already seen
		$isStartSeen = [];
		foreach ($rows as $row)
		{
			$kind = (string)($row['TYPE'] ?? '') === TraceType::Error->value
				? self::KIND_ERROR
				: (self::KEYS[(string)($row['KEY'] ?? '')] ?? null);
			$name = self::nameOf($row['CONTEXT'] ?? null);
			$owner = $kind === null || $name === null ? null : $map->ownerOf($name);
			if ($owner === null)
			{
				continue;
			}

			$id = (int)$row['ID'];
			$anchors[$owner] ??= [
				self::KIND_START => null,
				self::KIND_OUTCOME => null,
				self::KIND_SKIP => null,
				self::KIND_ERROR => null,
			];
			$anchors[$owner][$kind] ??= $id;

			if ($kind === self::KIND_ERROR)
			{
				continue;
			}

			$isActivityPassed = isset($lastPassKinds[$name]) && $lastPassKinds[$name] !== self::KIND_START;
			if (!isset($lastPassKinds[$name]))
			{
				$lastPassKinds[$name] = $kind;
				if ($kind !== self::KIND_START)
				{
					$closedActivities[$name] = true;
				}
			}

			if ($kind === self::KIND_START && !isset($isStartSeen[$owner]))
			{
				$isStartSeen[$owner] = true;
				if (!$isActivityPassed)
				{
					$openStarts[$owner] = $id;
					if (is_numeric($row['TIMESTAMP'] ?? null))
					{
						$openStartTimes[$owner] = (float)$row['TIMESTAMP'];
					}
				}
			}
		}

		return new TraceReading($anchors, $closedActivities, $openStarts, $openStartTimes);
	}

	/**
	 * The row a node in the state shown leads to.
	 *
	 * @param array{start?: ?int, outcome?: ?int, skip?: ?int, error?: ?int} $anchors of the node; empty - none
	 */
	public static function anchorFor(array $anchors, string $state): ?int
	{
		return match ($state)
		{
			NodeOutcome::STATE_ERROR => $anchors[self::KIND_ERROR] ?? $anchors[self::KIND_OUTCOME] ?? null,
			NodeOutcome::STATE_SKIPPED => $anchors[self::KIND_SKIP] ?? null,
			NodeOutcome::STATE_COMPLETED => $anchors[self::KIND_OUTCOME] ?? null,
			LiveStateReader::STATE_RUNNING, LiveStateReader::STATE_WAITING => $anchors[self::KIND_START] ?? null,
			default => null,
		};
	}

	private static function nameOf(mixed $context): ?string
	{
		if (is_string($context))
		{
			try
			{
				$context = Json::decode($context);
			}
			catch (\Throwable)
			{
				return null;
			}
		}

		$name = is_array($context) ? ($context['name'] ?? null) : null;

		return is_string($name) && $name !== '' ? $name : null;
	}
}
