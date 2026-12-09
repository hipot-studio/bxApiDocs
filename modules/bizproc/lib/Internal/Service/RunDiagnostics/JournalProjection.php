<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunDiagnostics;

/**
 * Projects journal records of one run into outcomes of schema nodes (ADR §3).
 *
 * Records are grouped by the owner node. An attempt ends with a terminal record: Close or Skip
 * of the node itself. Fault and Error records of the node and of its inner activities belong
 * to the attempt that the next terminal record closes.
 *
 * The error counter of a node holds failed attempts before the current one (ADR §3: errors of previous
 * passes): the last terminated attempt is current unless an error was written after it. Once the run is back
 * on the node, that attempt is a previous one too: {@see NodeOutcome::$failedEndedAttempts}.
 *
 * An attempt with an error and without a terminal record is a pass too: the same failure counts the same with
 * and without its Close record. A live node takes the ended ones only: {@see NodeOutcome::$endedAttempts}.
 */
final class JournalProjection
{
	/**
	 * @param iterable<array{ID: mixed, TYPE: mixed, ACTION_NAME: mixed, ACTION_NOTE: mixed,
	 *     EXECUTION_RESULT: mixed}> $rows journal records in ID ASC order
	 */
	public function project(iterable $rows, ActivityOwnerMap $map): JournalProjectionResult
	{
		/** @var array<string, array> $acc */
		$acc = [];
		$unmatched = 0;

		foreach ($rows as $row)
		{
			$type = (int)($row['TYPE'] ?? 0);
			if (!$this->isRelevantType($type))
			{
				continue;
			}

			$name = (string)($row['ACTION_NAME'] ?? '');
			if ($map->isRoot($name))
			{
				continue;
			}

			$owner = $map->ownerOf($name);
			if ($owner === null)
			{
				$unmatched++;

				continue;
			}

			$acc[$owner] ??= $this->newAccumulator();
			$this->apply($acc[$owner], $type, $name === $owner, $row);
		}

		$nodes = [];
		$lastErrorNode = null;
		$lastErrorId = 0;
		$lastProgressId = 0;
		foreach ($acc as $nodeName => $state)
		{
			[$outcome, $errorEventId] = $this->finish($state);
			$nodes[$nodeName] = $outcome;
			$lastProgressId = max($lastProgressId, $state['lastProgressId']);
			if ($outcome->state === NodeOutcome::STATE_ERROR && $errorEventId > $lastErrorId)
			{
				$lastErrorId = $errorEventId;
				$lastErrorNode = $nodeName;
			}
		}

		if ($lastErrorNode !== null)
		{
			$nodes[$lastErrorNode] = $nodes[$lastErrorNode]->withStopPoint();
		}

		return new JournalProjectionResult(
			$nodes,
			$unmatched,
			$lastErrorNode,
			$lastErrorNode !== null && $lastErrorId >= $lastProgressId,
		);
	}

	private function isRelevantType(int $type): bool
	{
		return in_array(
			$type,
			[
				\CBPTrackingType::CloseActivity,
				\CBPTrackingType::SkipActivity,
				\CBPTrackingType::FaultActivity,
				\CBPTrackingType::Error,
			],
			true,
		);
	}

	private function newAccumulator(): array
	{
		return [
			'attempts' => 0,
			// terminated attempts with an error, the last terminated one included
			'errorAttempts' => 0,
			// current (not yet terminated) attempt
			'pendingErrorId' => null,
			'pendingErrorNote' => null,
			'pendingLastErrorId' => 0,
			// outcome of the last terminated attempt
			'state' => NodeOutcome::STATE_UNKNOWN,
			'reason' => null,
			'entryId' => null,
			'errorEventId' => 0,
			'lastHasError' => false,
			// the last own terminal record that moved the run on: Skip or Close not canceled
			'lastProgressId' => 0,
		];
	}

	private function apply(array &$acc, int $type, bool $isOwnRecord, array $row): void
	{
		$id = (int)($row['ID'] ?? 0);

		if ($type === \CBPTrackingType::FaultActivity || $type === \CBPTrackingType::Error)
		{
			if ($acc['pendingErrorId'] === null)
			{
				$acc['pendingErrorId'] = $id;
				$acc['pendingErrorNote'] = $this->noteOf($row);
			}
			$acc['pendingLastErrorId'] = $id;

			return;
		}

		// Close and Skip of inner activities do not end an attempt
		if (!$isOwnRecord)
		{
			return;
		}

		$hasError = $acc['pendingErrorId'] !== null;
		$acc['attempts']++;
		$executionResult = (int)($row['EXECUTION_RESULT'] ?? 0);
		if ($type === \CBPTrackingType::SkipActivity || $executionResult !== \CBPActivityExecutionResult::Canceled)
		{
			$acc['lastProgressId'] = $id;
		}

		if ($type === \CBPTrackingType::SkipActivity)
		{
			$this->terminate($acc, NodeOutcome::STATE_SKIPPED, $this->noteOf($row), $id, $hasError, 0);

			return;
		}

		if ($hasError || $executionResult === \CBPActivityExecutionResult::Faulted)
		{
			// A close that did not fail moved the run on: the error is the last error record, not the close
			$isFaultedClose = $executionResult === \CBPActivityExecutionResult::Faulted;
			$this->terminate(
				$acc,
				NodeOutcome::STATE_ERROR,
				$acc['pendingErrorNote'],
				$acc['pendingErrorId'] ?? $id,
				true,
				$isFaultedClose ? $id : $acc['pendingLastErrorId'],
			);
		}
		elseif ($executionResult === \CBPActivityExecutionResult::Canceled)
		{
			$this->terminate($acc, NodeOutcome::STATE_UNKNOWN, null, null, false, 0);
		}
		else
		{
			$this->terminate($acc, NodeOutcome::STATE_COMPLETED, null, $id, false, 0);
		}
	}

	private function terminate(
		array &$acc,
		string $state,
		?string $reason,
		?int $entryId,
		bool $hasError,
		int $errorEventId,
	): void
	{
		if ($hasError)
		{
			$acc['errorAttempts']++;
		}

		$acc['state'] = $state;
		$acc['reason'] = $reason;
		$acc['entryId'] = $entryId;
		$acc['errorEventId'] = $errorEventId;
		$acc['lastHasError'] = $hasError;
		$acc['pendingErrorId'] = null;
		$acc['pendingErrorNote'] = null;
		$acc['pendingLastErrorId'] = 0;
	}

	/**
	 * @return array{0: NodeOutcome, 1: int} outcome and id of its last error record
	 */
	private function finish(array $acc): array
	{
		// The node did not close after an error: the run stopped on it, every terminated attempt is a previous one
		if ($acc['pendingErrorId'] !== null)
		{
			return [
				new NodeOutcome(
					NodeOutcome::STATE_ERROR,
					$acc['attempts'] + 1,
					$acc['errorAttempts'],
					$acc['pendingErrorNote'],
					$acc['pendingErrorId'],
					endedAttempts: $acc['attempts'],
				),
				$acc['pendingLastErrorId'],
			];
		}

		return [
			new NodeOutcome(
				$acc['state'],
				$acc['attempts'],
				$acc['errorAttempts'] - ($acc['lastHasError'] ? 1 : 0),
				$acc['reason'],
				$acc['entryId'],
				failedEndedAttempts: $acc['errorAttempts'],
			),
			$acc['errorEventId'],
		];
	}

	private function noteOf(array $row): ?string
	{
		$note = (string)($row['ACTION_NOTE'] ?? '');

		return $note === '' ? null : $note;
	}
}
