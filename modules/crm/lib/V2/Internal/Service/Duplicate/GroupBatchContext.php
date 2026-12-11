<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate;

use Bitrix\Crm\V2\Internal\Entity\Duplicate\ValuePair;

/** Keeps the bounded batch snapshot current as preceding buckets persist groups. */
final class GroupBatchContext
{
	/**
	 * @param array<int, array<string, ValuePair[]>> $values
	 * @param array<int, int> $groupIds
	 * @param array<int, true> $excluded
	 */
	public function __construct(
		private readonly array $values,
		private array $groupIds,
		private readonly array $excluded,
		private readonly bool $databaseMatching = false,
	)
	{
	}

	public function usesDatabaseMatching(): bool
	{
		return $this->databaseMatching;
	}

	/** @return array<int, array<string, ValuePair[]>> */
	public function values(): array
	{
		return $this->values;
	}

	/** @return array<int, int> */
	public function groupIds(): array
	{
		return $this->groupIds;
	}

	/** @return array<int, true> */
	public function excluded(): array
	{
		return $this->excluded;
	}

	public function mergeGroups(int $targetGroupId, int $sourceGroupId): void
	{
		foreach ($this->groupIds as $entityId => $groupId)
		{
			if ($groupId === $sourceGroupId)
			{
				$this->groupIds[$entityId] = $targetGroupId;
			}
		}
	}

	/** @param array<int, array{ENTITY_ID: int, GROUP_ID: int, MATCH_VALUES: string}> $rows */
	public function attach(array $rows): void
	{
		foreach ($rows as $row)
		{
			$this->groupIds[$row['ENTITY_ID']] = $row['GROUP_ID'];
		}
	}
}
