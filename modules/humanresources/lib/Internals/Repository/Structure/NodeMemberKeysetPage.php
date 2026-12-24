<?php

declare(strict_types=1);

namespace Bitrix\HumanResources\Internals\Repository\Structure;

use Bitrix\HumanResources\Item\Collection\NodeMemberCollection;

/**
 * One keyset page of the members of a node. lastId/lastDepth are the cursor for the next page;
 * lastDepth is null in the flat mode and both are null on an empty page.
 */
final class NodeMemberKeysetPage
{
	public function __construct(
		public readonly NodeMemberCollection $members,
		public readonly int $rowCount,
		public readonly ?int $lastId,
		public readonly ?int $lastDepth,
	)
	{
	}
}
