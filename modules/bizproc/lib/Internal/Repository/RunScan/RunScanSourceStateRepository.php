<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Repository\RunScan;

use Bitrix\Bizproc\Internal\Model\RunScan\RunScanSourceStateTable;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanCandidate;
use Bitrix\Bizproc\Internal\Service\RunScan\RunScanBandPosition;
use Bitrix\Bizproc\Internal\Service\RunScan\RunScanLag;
use Bitrix\Bizproc\Internal\Service\RunScan\RunScanSourceState;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\SystemException;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Json;

/**
 * The states of the sources of the scanner, one per type of a scanner node. A source without a row walks its queue
 * from the head in a new circle.
 */
final class RunScanSourceStateRepository
{
	/** The key of the costs of the last windows in BAND_POSITIONS: not a threshold, so not read as a band. */
	private const WINDOW_COSTS_KEY = 'windowCosts';
	/** The keys of the lags, the catch-up and the cost of a delivery in BAND_POSITIONS: not thresholds either. */
	private const LAGS_KEY = 'lags';
	private const CATCH_UP_KEY = 'catchUp';
	private const DELIVERY_COST_KEY = 'deliveryCostMs';

	public function get(string $triggerType): RunScanSourceState
	{
		return $this->getMany([$triggerType])[$triggerType];
	}

	/**
	 * The states of the sources of a pass in one query.
	 *
	 * @param list<string> $triggerTypes
	 * @return array<string, RunScanSourceState> by type, a source without a row walks its queue from the head
	 */
	public function getMany(array $triggerTypes): array
	{
		$triggerTypes = array_values(array_unique(array_map('strval', $triggerTypes)));
		if ($triggerTypes === [])
		{
			return [];
		}

		$rows = RunScanSourceStateTable::query()
			->setSelect(['*'])
			->whereIn('TRIGGER_TYPE', $triggerTypes)
			->fetchAll()
		;
		$byType = [];
		foreach ($rows as $row)
		{
			$byType[(string)$row['TRIGGER_TYPE']] = $row;
		}

		$states = [];
		foreach ($triggerTypes as $triggerType)
		{
			$row = $byType[$triggerType] ?? null;
			$states[$triggerType] =
				$row === null
					? new RunScanSourceState($triggerType)
					: self::toState($triggerType, $row)
			;
		}

		return $states;
	}

	private static function toState(string $triggerType, array $row): RunScanSourceState
	{
		$reads = self::decodeReads($row['BAND_POSITIONS'] ?? null);
		$deliveryCostMs = $reads[self::DELIVERY_COST_KEY] ?? null;

		return new RunScanSourceState(
			$triggerType,
			self::getCursor($row),
			$row['CIRCLE_STARTED_AT'] instanceof DateTime ? $row['CIRCLE_STARTED_AT'] : null,
			$row['CIRCLE_DUE'] === true || $row['CIRCLE_DUE'] === 'Y',
			$row['LAST_PASS_AT'] instanceof DateTime ? $row['LAST_PASS_AT'] : null,
			max(0, (int)$row['WINDOW_COST_MS']),
			true,
			max(0, (int)($row['CIRCLE_SECONDS'] ?? 0)),
			self::getBandPositions($reads),
			self::getWindowCosts($reads),
			self::getLags($reads),
			($reads[self::CATCH_UP_KEY] ?? null) === true,
			is_int($deliveryCostMs) && $deliveryCostMs > 0 ? $deliveryCostMs : 0,
		);
	}

	/**
	 * A kept state only raises the new circle, never takes it down: the change of a subscription may have made it due
	 * since the state was read ({@see self::markCircleDue()}), and a circle started takes it down at once
	 * ({@see self::takeCircleDueDown()}).
	 */
	public function save(RunScanSourceState $state): void
	{
		$cursor = $state->cursor;
		$fields = [
			'CURSOR_REFERENCE_AT' => $cursor?->referenceAt,
			'CURSOR_WORKFLOW_ID' => $cursor?->workflowId,
			'CURSOR_EPISODE_KEY' => $cursor?->episodeKey,
			'CIRCLE_STARTED_AT' => $state->circleStartedAt,
			'LAST_PASS_AT' => $state->lastPassAt,
			'WINDOW_COST_MS' => max(0, $state->windowCostMs),
			'CIRCLE_SECONDS' => max(0, $state->circleSeconds),
			'BAND_POSITIONS' => self::encodeReads($state),
		];
		if ($state->isStored)
		{
			if ($state->isCircleDue)
			{
				$fields['CIRCLE_DUE'] = true;
			}
			$result = RunScanSourceStateTable::update($state->triggerType, $fields);
		}
		else
		{
			$result = RunScanSourceStateTable::addMerge([
				'TRIGGER_TYPE' => $state->triggerType,
				...$fields,
				'CIRCLE_DUE' => $state->isCircleDue,
			]);
		}

		if (!$result->isSuccess())
		{
			throw new SystemException(
				"Cannot save the state of the source {$state->triggerType} of the scanner: "
				. implode('; ', $result->getErrorMessages())
			);
		}
	}

	/**
	 * A new circle of the queue of the source is due at its end: the runs behind the cursor may be candidates of a
	 * subscription again. A source without a state walks its queue from the head anyway.
	 */
	public function markCircleDue(string $triggerType): void
	{
		RunScanSourceStateTable::updateMulti([$triggerType], ['CIRCLE_DUE' => true], true);
	}

	/**
	 * A circle of the source starts from the head: what made it due before is covered. Taken down at the start and not
	 * at the end of the pass, so that a circle made due during the pass stays due.
	 */
	public function takeCircleDueDown(string $triggerType): void
	{
		RunScanSourceStateTable::updateMulti([$triggerType], ['CIRCLE_DUE' => false], true);
	}

	/**
	 * Drops the states of the sources no subscription is left of.
	 *
	 * @param list<string> $liveTriggerTypes the types that have subscriptions
	 * @return int the states dropped
	 */
	public function deleteExcept(array $liveTriggerTypes): int
	{
		$query = RunScanSourceStateTable::query()->setSelect(['TRIGGER_TYPE']);
		if ($liveTriggerTypes !== [])
		{
			$query->whereNotIn('TRIGGER_TYPE', array_values(array_unique($liveTriggerTypes)));
		}

		$gone = array_map('strval', array_column($query->fetchAll(), 'TRIGGER_TYPE'));
		if ($gone !== [])
		{
			RunScanSourceStateTable::deleteByFilter(['@TRIGGER_TYPE' => $gone]);
		}

		return count($gone);
	}

	/**
	 * @return array<int, RunScanBandPosition> a position that does not read is dropped: its band starts anew
	 */
	private static function getBandPositions(array $reads): array
	{
		$positions = [];
		foreach ($reads as $threshold => $position)
		{
			$threshold = (string)$threshold;
			$band = RunScanBandPosition::fromArray($position);
			if ($band !== null && preg_match('/^[0-9]+$/D', $threshold) === 1 && (int)$threshold > 0)
			{
				$positions[(int)$threshold] = $band;
			}
		}

		return $positions;
	}

	/**
	 * @return list<int> the costs of the last windows, ms; costs that do not read are dropped
	 */
	private static function getWindowCosts(array $reads): array
	{
		$costs = $reads[self::WINDOW_COSTS_KEY] ?? null;

		return array_values(array_filter(
			is_array($costs) ? $costs : [],
			static fn(mixed $cost): bool => is_int($cost) && $cost >= 0,
		));
	}

	/**
	 * @return array<int, RunScanLag> by id of the subscription; a lag that does not read is dropped: its subscription
	 * goes back to the common cursor
	 */
	private static function getLags(array $reads): array
	{
		$data = $reads[self::LAGS_KEY] ?? null;
		$lags = [];
		foreach (is_array($data) ? $data : [] as $item)
		{
			$lag = RunScanLag::fromArray($item);
			if ($lag !== null)
			{
				$lags[$lag->subscriptionId] = $lag;
			}
		}

		return $lags;
	}

	private static function decodeReads(mixed $value): array
	{
		if (!is_string($value) || $value === '')
		{
			return [];
		}

		try
		{
			$data = Json::decode($value);
		}
		catch (ArgumentException)
		{
			return [];
		}

		return is_array($data) ? $data : [];
	}

	/**
	 * The positions of the bands by threshold and, by keys no threshold has, the costs of the last windows, the lags
	 * of the subscriptions, the catch-up if it is on and the cost of a delivery if there is one.
	 */
	private static function encodeReads(RunScanSourceState $state): ?string
	{
		$positions = $state->bandPositions;
		ksort($positions);
		$data = [];
		foreach ($positions as $threshold => $position)
		{
			$data[(string)$threshold] = $position->toArray();
		}
		if ($state->windowCosts !== [])
		{
			$data[self::WINDOW_COSTS_KEY] = array_values($state->windowCosts);
		}
		if ($state->lags !== [])
		{
			$lags = $state->lags;
			ksort($lags);
			$data[self::LAGS_KEY] = array_values(array_map(
				static fn(RunScanLag $lag): array => $lag->toArray(),
				$lags,
			));
		}
		if ($state->isCatchingUp)
		{
			$data[self::CATCH_UP_KEY] = true;
		}
		if ($state->deliveryCostMs > 0)
		{
			$data[self::DELIVERY_COST_KEY] = $state->deliveryCostMs;
		}

		return $data === [] ? null : Json::encode($data);
	}

	private static function getCursor(array $row): ?RunScanCandidate
	{
		$referenceAt = $row['CURSOR_REFERENCE_AT'] ?? null;
		$workflowId = (string)($row['CURSOR_WORKFLOW_ID'] ?? '');
		$episodeKey = (string)($row['CURSOR_EPISODE_KEY'] ?? '');
		if (!($referenceAt instanceof DateTime) || $workflowId === '' || $episodeKey === '')
		{
			return null;
		}

		try
		{
			return new RunScanCandidate($workflowId, 0, $episodeKey, $referenceAt);
		}
		catch (ArgumentException)
		{
			// a cursor no candidate could have: the queue is walked from the head
			return null;
		}
	}
}
