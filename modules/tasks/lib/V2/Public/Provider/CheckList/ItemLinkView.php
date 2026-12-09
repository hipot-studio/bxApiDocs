<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Public\Provider\CheckList;

use Bitrix\Tasks\V2\Internal\Entity;

/**
 * The whole answer about the links of the items asked about: the links themselves and what may be done with them.
 *
 * The two are keyed alike but never cover the same set. A link is only there for an item that has one, so absence
 * says "no link". The actions are there for every item asked about, the ones whose link has just left included --
 * that is the half a client cannot work out on its own.
 */
class ItemLinkView
{
	/**
	 * @param array<int, Entity\CheckList\ItemLink> $links itemId => link; an item without a link is absent
	 * @param array<int, Entity\CheckList\ItemLinkActions> $actions itemId => actions
	 */
	public function __construct(
		public readonly array $links = [],
		public readonly array $actions = [],
	)
	{
	}
}
