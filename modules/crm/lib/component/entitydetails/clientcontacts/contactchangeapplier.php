<?php

namespace Bitrix\Crm\Component\EntityDetails\ClientContacts;

/**
 * Applies the explicit changes of the block "Client" to the contact bindings of a card read at the moment of the save.
 * The bindings the block did not change explicitly keep their SORT and the primary flag, so the contacts out of
 * the window and the changes made elsewhere after the page was loaded are kept.
 *
 * The order: the change of the company, the removed, the added.
 * - a removed contact is unbound only if it is bound; a contact both removed and added is not changed;
 * - an added contact not bound yet goes last: SORT = max of the remaining + 10, in the order of addition;
 *   an added contact bound already keeps its SORT;
 * - the change of the company unbinds all the current contacts ("all") or the window of the last loading ("window")
 *   except the contacts of the company; the new contacts of the company go first in the order of the answer with
 *   positive SORT below the minimum of the remaining, all are renumbered with step 10 only if there is no room;
 * - the primary: the first contact of the company, else the previous one if it stays, else the first remaining one
 *   in the order of the block (SORT, id) that is not a binding to a deleted contact, else the first remaining one.
 *
 * Without the primary contact (the company) IS_PRIMARY is not touched: it marks the primary company of a contact.
 */
final class ContactChangeApplier
{
	private const SORT_STEP = 10;

	/**
	 * @param array $current the current bindings in the EntityBinding format: CONTACT_ID, SORT, IS_PRIMARY
	 * @param callable(int[]): int[] $filterExisting returns the ids of the existing contacts; called at most once
	 * @return array<int, array{CONTACT_ID: int, SORT: int, IS_PRIMARY: string}> the resulting bindings by SORT, id
	 */
	public function apply(array $current, ContactChangeSet $changes, bool $hasPrimary, callable $filterExisting): array
	{
		$bindings = $this->normalizeCurrent($current);
		$previousPrimaryId = $hasPrimary ? $this->findPrimaryId($bindings) : null;

		$removedIds = $changes->getRemovedIds();
		$addedIds = $changes->getAddedIds();
		$pairIds = array_intersect($removedIds, $addedIds);
		$removedIds = array_diff($removedIds, $pairIds);
		$addedIds = array_diff($addedIds, $pairIds);

		$companyContactIds = [];
		$companyChange = $changes->getCompanyChange();
		if ($companyChange !== null)
		{
			$companyContactIds = $companyChange['contactIds'];
			$unboundIds = $companyChange['mode'] === ContactChangeSet::COMPANY_CHANGE_ALL
				? array_keys($bindings)
				: $companyChange['windowIds']
			;
			foreach (array_diff($unboundIds, $companyContactIds) as $contactId)
			{
				unset($bindings[$contactId]);
			}

			$newIds = array_values(array_filter(
				$companyContactIds,
				static fn(int $contactId): bool => !isset($bindings[$contactId]),
			));
			$bindings = $this->placeFirst($bindings, $newIds);
		}

		foreach ($removedIds as $contactId)
		{
			unset($bindings[$contactId]);
		}

		$newIds = array_values(array_filter(
			$addedIds,
			static fn(int $contactId): bool => !isset($bindings[$contactId]),
		));
		$bindings = $this->placeLast($bindings, $newIds);

		if ($hasPrimary)
		{
			$bindings = $this->markPrimary($bindings, $companyContactIds, $previousPrimaryId, $filterExisting);
		}

		return array_values($this->sortBySortAndId($bindings));
	}

	/**
	 * @return array<int, array> contact id => binding
	 */
	private function normalizeCurrent(array $current): array
	{
		$bindings = [];
		foreach ($current as $binding)
		{
			if (!is_array($binding))
			{
				continue;
			}

			$contactId = (int)($binding['CONTACT_ID'] ?? $binding['ENTITY_ID'] ?? 0);
			if ($contactId <= 0 || isset($bindings[$contactId]))
			{
				continue;
			}

			unset($binding['ENTITY_TYPE_ID'], $binding['ENTITY_ID']);
			$binding['CONTACT_ID'] = $contactId;
			$binding['SORT'] = (int)($binding['SORT'] ?? 0);
			$binding['IS_PRIMARY'] = $this->isPrimary($binding['IS_PRIMARY'] ?? null) ? 'Y' : 'N';
			$bindings[$contactId] = $binding;
		}

		return $bindings;
	}

	private function findPrimaryId(array $bindings): ?int
	{
		foreach ($bindings as $contactId => $binding)
		{
			if ($binding['IS_PRIMARY'] === 'Y')
			{
				return $contactId;
			}
		}

		return null;
	}

	/**
	 * @param int[] $newIds
	 */
	private function placeFirst(array $bindings, array $newIds): array
	{
		$count = count($newIds);
		if ($count === 0)
		{
			return $bindings;
		}

		$minSort = empty($bindings) ? null : min(array_column($bindings, 'SORT'));
		$step = $minSort === null ? self::SORT_STEP : min(self::SORT_STEP, intdiv($minSort - 1, $count));
		if ($step >= 1)
		{
			$firstSort = $minSort === null ? $step : $minSort - $step * $count;
			foreach ($newIds as $index => $contactId)
			{
				$bindings[$contactId] = $this->createBinding($contactId, $firstSort + $step * $index);
			}

			return $bindings;
		}

		$renumbered = [];
		$sort = 0;
		foreach ($newIds as $contactId)
		{
			$sort += self::SORT_STEP;
			$renumbered[$contactId] = $this->createBinding($contactId, $sort);
		}
		foreach ($this->sortBySortAndId($bindings) as $contactId => $binding)
		{
			$sort += self::SORT_STEP;
			$binding['SORT'] = $sort;
			$renumbered[$contactId] = $binding;
		}

		return $renumbered;
	}

	/**
	 * @param int[] $newIds
	 */
	private function placeLast(array $bindings, array $newIds): array
	{
		$sort = empty($bindings) ? 0 : max(array_column($bindings, 'SORT'));
		foreach ($newIds as $contactId)
		{
			$sort += self::SORT_STEP;
			$bindings[$contactId] = $this->createBinding($contactId, $sort);
		}

		return $bindings;
	}

	/**
	 * @param int[] $companyContactIds
	 */
	private function markPrimary(
		array $bindings,
		array $companyContactIds,
		?int $previousPrimaryId,
		callable $filterExisting,
	): array
	{
		if (empty($bindings))
		{
			return $bindings;
		}

		$primaryId = null;
		foreach ($companyContactIds as $contactId)
		{
			if (isset($bindings[$contactId]))
			{
				$primaryId = $contactId;

				break;
			}
		}

		if ($primaryId === null && $previousPrimaryId !== null && isset($bindings[$previousPrimaryId]))
		{
			$primaryId = $previousPrimaryId;
		}

		if ($primaryId === null)
		{
			$candidateIds = array_keys($this->sortBySortAndId($bindings));
			$existingIds = array_flip(array_map('intval', $filterExisting($candidateIds)));
			foreach ($candidateIds as $contactId)
			{
				if (isset($existingIds[$contactId]))
				{
					$primaryId = $contactId;

					break;
				}
			}

			// all the candidates are deleted contacts
			$primaryId ??= $candidateIds[0];
		}

		foreach ($bindings as $contactId => $binding)
		{
			$bindings[$contactId]['IS_PRIMARY'] = $contactId === $primaryId ? 'Y' : 'N';
		}

		return $bindings;
	}

	private function sortBySortAndId(array $bindings): array
	{
		uasort(
			$bindings,
			static fn(array $a, array $b): int => [$a['SORT'], $a['CONTACT_ID']] <=> [$b['SORT'], $b['CONTACT_ID']],
		);

		return $bindings;
	}

	private function createBinding(int $contactId, int $sort): array
	{
		return [
			'CONTACT_ID' => $contactId,
			'SORT' => $sort,
			'IS_PRIMARY' => 'N',
		];
	}

	private function isPrimary(mixed $flag): bool
	{
		return in_array($flag, ['Y', true, 1, '1'], true);
	}
}
