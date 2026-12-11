<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate;

use Bitrix\Crm\Item;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\Successor;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\SuccessorReason;
use Bitrix\Crm\V2\Internal\Repository\Duplicate\EngagementRepository;
use Bitrix\Main\Type\DateTime;

/**
 * Picks, for a group of would-be duplicates, the record the others should be merged into and
 * states why. Four signals decide it, weighed in this fixed order and never re-ordered:
 *
 * 1. Fullness — how many visible fields the record actually carries a value in: the record that
 *    already holds the most information loses the least of it and creates the fewest value
 *    conflicts when the rest merge into it.
 * 2. History — how much is attached to it (activities, linked records, timeline entries): a card
 *    people have actually worked with outweighs an empty one even at equal fullness.
 * 3. Freshness — its last-modified time: the one still in use is the reasonable one to keep.
 * 4. Age — its creation time; the earliest-created wins any full tie, because it is the one most
 *    likely already known to other systems by this id. If even that ties, the lower entity id
 *    settles it — ids are assigned in creation order, so this extends the same signal rather
 *    than introducing a fifth one.
 *
 * The comparison is a strict total order over (fullness, history, freshness, age, entityId), so
 * the same set of records always produces the same winner, regardless of call order or how many
 * times it is asked.
 */
final class SuccessorPicker
{
	public function __construct(
		private readonly EngagementRepository $engagement = new EngagementRepository(),
	)
	{
	}

	/**
	 * @param array<int, array<int, Item>> $groups groupId => (entityId => Item) — every visible
	 *     member of each group, not merely the page of it a listing happens to show: the true
	 *     winner may sit past that page.
	 * @param string[] $fullnessFieldIds fields the *reading* user may see, already stripped of
	 *     anything hidden from them by rights (see class doc of the caller for why).
	 * @return array<int, Successor> groupId => that group's proposed successor
	 */
	public function pickForPage(
		int $entityTypeId,
		array $groups,
		array $fullnessFieldIds,
		array $fullnessScores = [],
	): array
	{
		$allEntityIds = [];
		foreach ($groups as $items)
		{
			foreach (array_keys($items) as $entityId)
			{
				$allEntityIds[$entityId] = true;
			}
		}

		// One grouped count for the whole page's candidates — never per group, never per record.
		$engagementCounts = $this->engagement->countByEntity($entityTypeId, array_keys($allEntityIds));

		$successors = [];
		foreach ($groups as $groupId => $items)
		{
			$successors[$groupId] = $this->pickOne($items, $fullnessFieldIds, $engagementCounts, $fullnessScores);
		}

		return $successors;
	}

	/**
	 * @param iterable<array<int, Item>> $batches all readable group members in bounded batches
	 * @param string[] $fullnessFieldIds
	 */
	public function pickForBatches(int $entityTypeId, iterable $batches, array $fullnessFieldIds): ?Successor
	{
		$state = null;
		foreach ($batches as $items)
		{
			$state = $this->advanceCandidates($entityTypeId, $items, $fullnessFieldIds, $state);
		}

		return $this->successorFromCandidates($state);
	}

	/**
	 * Adds one bounded batch to the two best candidates, allowing an agent pass to resume the same
	 * total-order selection without retaining every group member in memory.
	 *
	 * @param array{winner: array|null, runnerUp: array|null}|null $state
	 * @param array<int, Item> $items
	 * @return array{winner: array|null, runnerUp: array|null}|null
	 */
	public function advanceCandidates(
		int $entityTypeId,
		array $items,
		array $fullnessFieldIds,
		?array $state,
		array $fullnessScores = [],
	): ?array
	{
		if ($items === [])
		{
			return $state;
		}

		$engagementCounts = $this->engagement->countByEntity($entityTypeId, array_keys($items));

		return $this->advanceWithEngagementCounts(
			$items, $fullnessFieldIds, $state, $engagementCounts, $fullnessScores,
		);
	}

	/**
	 * Advances candidates for several groups using one bounded engagement query.
	 *
	 * @param array<int, array<int, Item>> $groups groupId => entityId => Item
	 * @param array<int, array{winner: array|null, runnerUp: array|null}|null> $states groupId => state
	 * @return array<int, array{winner: array|null, runnerUp: array|null}|null>
	 */
	public function advanceCandidatesForGroups(
		int $entityTypeId,
		array $groups,
		array $fullnessFieldIds,
		array $states,
		array $fullnessScores = [],
	): array
	{
		$entityIds = [];
		foreach ($groups as $items)
		{
			foreach (array_keys($items) as $entityId)
			{
				$entityIds[$entityId] = true;
			}
		}
		if ($entityIds === [])
		{
			return $states;
		}

		$engagementCounts = $this->engagement->countByEntity($entityTypeId, array_keys($entityIds));
		foreach ($groups as $groupId => $items)
		{
			$states[$groupId] = $this->advanceWithEngagementCounts(
				$items,
				$fullnessFieldIds,
				$states[$groupId] ?? null,
				$engagementCounts,
				$fullnessScores,
			);
		}

		return $states;
	}

	/** @param array<int, int> $engagementCounts */
	private function advanceWithEngagementCounts(
		array $items,
		array $fullnessFieldIds,
		?array $state,
		array $engagementCounts,
		array $fullnessScores,
	): array
	{
		$state ??= ['winner' => null, 'runnerUp' => null];
		foreach ($items as $entityId => $item)
		{
			$candidate = $this->scoreCandidate($entityId, $item, $fullnessFieldIds, $engagementCounts, $fullnessScores);
			if ($state['winner'] === null || $this->rank($candidate) > $this->rank($state['winner']))
			{
				$state['runnerUp'] = $state['winner'];
				$state['winner'] = $candidate;
			}
			elseif (
				$state['runnerUp'] === null
				|| $this->rank($candidate) > $this->rank($state['runnerUp'])
			)
			{
				$state['runnerUp'] = $candidate;
			}
		}

		return $state;
	}

	/** @param array{winner: array|null, runnerUp: array|null}|null $state */
	public function successorFromCandidates(?array $state): ?Successor
	{
		$winner = $state['winner'] ?? null;
		if ($winner === null)
		{
			return null;
		}

		$runnerUp = $state['runnerUp'] ?? null;
		$reason = $runnerUp === null
			? SuccessorReason::FULLNESS
			: $this->decisiveReason($winner, $runnerUp);

		return new Successor((int)$winner['entityId'], $reason);
	}

	/**
	 * @param array<int, Item> $items entityId => Item, at least one
	 * @param string[] $fullnessFieldIds
	 * @param array<int, int> $engagementCounts entityId => attached history; a missing key means
	 *     zero, not "unknown" — an id never bound to a timeline entry was never queried for.
	 */
	private function pickOne(
		array $items,
		array $fullnessFieldIds,
		array $engagementCounts,
		array $fullnessScores,
	): Successor
	{
		if ($items === [])
		{
			throw new \InvalidArgumentException('Cannot pick a successor from an empty set of records.');
		}

		$candidates = [];
		foreach ($items as $entityId => $item)
		{
			$candidates[] = $this->scoreCandidate(
				$entityId, $item, $fullnessFieldIds, $engagementCounts, $fullnessScores,
			);
		}

		// Ranked best-first by the full (fullness, history, freshness, age, entityId) order —
		// sorting once and reading off the top two, rather than folding left to right, so the
		// winner's reported reason reflects what actually separates it from its closest
		// competitor and not merely whichever comparison happened to run last.
		usort($candidates, fn(array $a, array $b): int => $this->rank($b) <=> $this->rank($a));

		$winner = $candidates[0];
		// A single-member set has nothing to out-score it: it vacuously carries the most complete
		// data of the set it is the only member of.
		$reason = count($candidates) > 1 ? $this->decisiveReason($winner, $candidates[1]) : SuccessorReason::FULLNESS;

		return new Successor($winner['entityId'], $reason);
	}

	private function scoreCandidate(
		int $entityId,
		Item $item,
		array $fullnessFieldIds,
		array $engagementCounts,
		array $fullnessScores,
	): array
	{
		return [
			'entityId' => $entityId,
			'fullness' => $fullnessScores[$entityId] ?? $this->fullness($item, $fullnessFieldIds),
			'history' => $engagementCounts[$entityId] ?? 0,
			'freshness' => $this->timestamp($item, Item::FIELD_NAME_UPDATED_TIME),
			'age' => $this->timestamp($item, Item::FIELD_NAME_CREATED_TIME),
		];
	}

	/**
	 * A single comparable value standing in for the whole (fullness, history, freshness, age,
	 * entityId) order: age and entityId are inverted (earlier / lower must rank higher) so a
	 * plain ascending comparison of the tuple is already "better first".
	 *
	 * @return array{int, int, int, int, int}
	 */
	private function rank(array $candidate): array
	{
		return [
			$candidate['fullness'],
			$candidate['history'],
			$candidate['freshness'],
			-$candidate['age'],
			-$candidate['entityId'],
		];
	}

	/** The first signal, in weight order, on which the winner and the runner-up actually differ. */
	private function decisiveReason(array $winner, array $runnerUp): SuccessorReason
	{
		if ($winner['fullness'] !== $runnerUp['fullness'])
		{
			return SuccessorReason::FULLNESS;
		}

		if ($winner['history'] !== $runnerUp['history'])
		{
			return SuccessorReason::HISTORY;
		}

		if ($winner['freshness'] !== $runnerUp['freshness'])
		{
			return SuccessorReason::FRESHNESS;
		}

		// Covers both a genuine CREATED_TIME difference and, on a complete tie, the entity id
		// fallback — the latter is a continuation of "age" (ids are assigned in creation order),
		// not a fifth signal.
		return SuccessorReason::AGE;
	}

	/** @param string[] $fieldIds */
	private function fullness(Item $item, array $fieldIds): int
	{
		$count = 0;
		foreach ($fieldIds as $fieldId)
		{
			if (!$this->isEmptyValue($item->get($fieldId)))
			{
				$count++;
			}
		}

		return $count;
	}

	private function isEmptyValue(mixed $value): bool
	{
		if ($value === null)
		{
			return true;
		}

		if (is_string($value))
		{
			return trim($value) === '';
		}

		if (is_countable($value))
		{
			return count($value) === 0;
		}

		// A number (including zero) or a boolean is a value the record was explicitly given, not
		// an absence of one — 0 opportunity or an unchecked flag both count as "filled in".
		return false;
	}

	private function timestamp(Item $item, string $fieldName): int
	{
		$value = $item->get($fieldName);

		return $value instanceof DateTime ? $value->getTimestamp() : 0;
	}
}

