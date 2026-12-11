<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Binding;

use Bitrix\Crm\V2\Internal\Exception\Binding\RuleViolation;

final class ValueUsageSnapshot
{
	/**
	 * @param array<int, bool> $objectPresence
	 * @param array<int, array<int, array<int, int>>> $ownerCounts Counts are 0, 1 or 2 (two or more).
	 */
	public function __construct(
		public readonly bool $bindingHasValues,
		public readonly array $objectPresence,
		public readonly array $ownerCounts,
	)
	{
		if (array_diff_key($objectPresence, $ownerCounts) !== []
			|| array_diff_key($ownerCounts, $objectPresence) !== [])
		{
			throw new RuleViolation('VALUES_UNAVAILABLE');
		}
		foreach ($objectPresence as $objectId => $present)
		{
			if (!is_int($objectId) || $objectId <= 0 || !is_bool($present) || !is_array($ownerCounts[$objectId]))
			{
				throw new RuleViolation('VALUES_UNAVAILABLE');
			}
			$hasValues = false;
			foreach ($ownerCounts[$objectId] as $ownerType => $owners)
			{
				if (!is_int($ownerType) || $ownerType <= 0 || !is_array($owners))
				{
					throw new RuleViolation('VALUES_UNAVAILABLE');
				}
				foreach ($owners as $ownerId => $count)
				{
					if (!is_int($ownerId) || $ownerId <= 0 || !is_int($count) || $count < 0 || $count > 2)
					{
						throw new RuleViolation('VALUES_UNAVAILABLE');
					}
					$hasValues = $hasValues || $count > 0;
				}
			}
			if ($hasValues !== $present || ($present && !$bindingHasValues))
			{
				throw new RuleViolation('VALUES_UNAVAILABLE');
			}
		}
	}

	/** @param list<int> $objectIds */
	public function assertComplete(array $objectIds): void
	{
		foreach ($objectIds as $objectId)
		{
			if (!is_int($objectId))
			{
				throw new \TypeError('Expected a saved object identifier.');
			}
			if ($objectId <= 0
				|| !array_key_exists($objectId, $this->objectPresence)
				|| !array_key_exists($objectId, $this->ownerCounts))
			{
				throw new RuleViolation('VALUES_UNAVAILABLE');
			}
		}
	}
}
