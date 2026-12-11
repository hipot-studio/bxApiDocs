<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate;

use Bitrix\Crm\V2\Internal\Service\Duplicate\Selection\ItemSelectorFactory;
use Bitrix\Crm\V2\Internal\Service\Duplicate\Selection\SelectionSnapshot;

/**
 * TOTAL_ITEMS is counted once by the first agent pass. It needs neither a `select` list nor an
 * ItemSelector instance of its own, so it reuses the same two-path counting logic the selectors
 * already implement instead of a third copy of it.
 */
final class ItemCounter
{
	public function __construct(
		private readonly ItemSelectorFactory $selectors = new ItemSelectorFactory(),
	)
	{
	}

	public function count(SelectionSnapshot $snapshot, int $userId): int
	{
		return $this->selectors->create($snapshot->entityTypeId)->count($snapshot, $userId);
	}
}
