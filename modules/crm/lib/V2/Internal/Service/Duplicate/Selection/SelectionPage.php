<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate\Selection;

use Bitrix\Crm\Item;

/**
 * One page of a selector's walk. `ids` is the whole page of identifiers the selection query
 * actually answered, ascending; `itemsById` is only the subset of those ids that still resolved
 * to a loaded item at read time. The two can differ on the legacy path: a batch delete between
 * fetching the id page and loading the items by id leaves a gap in `itemsById` without shrinking
 * `ids`. Exhaustion is a property of `ids` alone — deciding it from how many ids still resolved to
 * an item would make that same batch delete look like the end of the selection
 * ({@see \Bitrix\Crm\V2\Internal\Service\Duplicate\SearchRunner::collectKeys()}).
 */
final class SelectionPage
{
	/**
	 * @param int[] $ids ascending
	 * @param array<int, Item> $itemsById keyed by entity id, only the ids that resolved to an item
	 */
	public function __construct(
		public readonly array $ids,
		public readonly array $itemsById,
	)
	{
	}

	public function isExhausted(): bool
	{
		return $this->ids === [];
	}
}

