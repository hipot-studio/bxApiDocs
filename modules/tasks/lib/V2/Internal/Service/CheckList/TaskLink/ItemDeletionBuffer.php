<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\CheckList\TaskLink;

/**
 * Gathers the items whose rows a removal has already taken away, and releases their links in one pass.
 *
 * The facade removes a subtree node by node, so a release of its own on every node would make the price of the
 * removal follow the number of the items removed. Here the whole operation costs the same as a single item.
 *
 * What is marked is a removal that has happened, not one that is intended: a refusal never reaches the mark, so
 * a flush that comes late is still telling the truth about every item it carries.
 */
class ItemDeletionBuffer
{
	/** @var array<int, true> ids of the items whose rows are gone */
	private array $itemIds = [];

	public function __construct(
		private readonly TaskLinkService $taskLinkService,
	)
	{
	}

	public function markDeleted(int ...$itemIds): void
	{
		foreach ($itemIds as $itemId)
		{
			$this->itemIds[$itemId] = true;
		}
	}

	public function flush(): void
	{
		$itemIds = array_keys($this->itemIds);
		$this->itemIds = [];

		// a portal that has never created a link has no reason to read the link table at all
		if ($itemIds === [] || !TaskLinkFeature::wasEverUsed())
		{
			return;
		}

		$this->taskLinkService->releaseByItemIds($itemIds);
	}
}
