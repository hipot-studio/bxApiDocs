<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate\Selection;

/**
 * A page of CRM items under the initiator's permissions. Two implementations exist because CRM has
 * two read paths with a different point of applying permissions — `FactoryItemSelector` for types
 * that went through `Service\Factory`, `LegacyItemSelector` for the classic five (lead, deal,
 * contact, company, quote), which has no `GetListEx` of its own to lean on — see ItemSelectorFactory.
 */
interface ItemSelector
{
	/**
	 * Cursor is "ID greater than", not an offset: on a live directory an offset skips and
	 * duplicates rows as records are added or removed between pages.
	 */
	public function getPortion(SelectionSnapshot $snapshot, int $userId, int $cursorId, int $limit): SelectionPage;

	public function count(SelectionSnapshot $snapshot, int $userId): int;

	/** @param int[] $itemIds */
	public function getItemsByIds(int $userId, array $itemIds): array;
}

