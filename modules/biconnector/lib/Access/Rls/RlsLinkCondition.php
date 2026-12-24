<?php

namespace Bitrix\BIConnector\Access\Rls;

use Bitrix\BIConnector\Internal\Services\TableLink\TableLinkGraph;
use Bitrix\Main\ArgumentException;

/**
 * A row of the child table passes when the parent row its field points to passes the condition of the parent.
 *
 * The condition of the parent is the one of the same role of the viewer. A parent with a link of its own holds
 * the link condition of that link in its condition, so a chain of links nests no deeper than the graph allows.
 */
final readonly class RlsLinkCondition
{
	/**
	 * @param string $fieldCode Field of the child table that points to the parent row.
	 * @param string $parentTableCode
	 * @param string $parentFieldCode Key field of the parent table.
	 * @param RlsConditionCollection $parent Condition on the rows of the parent; it may hold link conditions
	 *     of the link of the parent.
	 *
	 * @throws ArgumentException
	 */
	public function __construct(
		public string $fieldCode,
		public string $parentTableCode,
		public string $parentFieldCode,
		public RlsConditionCollection $parent,
	)
	{
		if ($parent->isFlat())
		{
			throw new ArgumentException('The condition of a parent is not flat', 'parent');
		}

		if ($this->getChainDepth() > TableLinkGraph::MAX_DEPTH)
		{
			throw new ArgumentException('The chain of links is deeper than the graph allows', 'parent');
		}
	}

	/**
	 * The number of links in the longest chain from this link up to a parent without a link of its own.
	 */
	public function getChainDepth(): int
	{
		$parentDepth = 0;
		foreach ($this->parent->getConjunctions() as $conjunction)
		{
			foreach ($conjunction as $condition)
			{
				if ($condition instanceof self)
				{
					$parentDepth = max($parentDepth, $condition->getChainDepth());
				}
			}
		}

		return 1 + $parentDepth;
	}

	/**
	 * One link whose parent passes the rows any of the parents passes; null when the links differ in anything
	 * but the condition of the parent.
	 *
	 * @param non-empty-list<self> $links
	 */
	public static function merge(array $links): ?self
	{
		$first = $links[0];
		$conjunctions = [];
		foreach ($links as $link)
		{
			if (
				$link->fieldCode !== $first->fieldCode
				|| $link->parentTableCode !== $first->parentTableCode
				|| $link->parentFieldCode !== $first->parentFieldCode
			)
			{
				return null;
			}

			array_push($conjunctions, ...$link->parent->getConjunctions());
		}

		return new self(
			$first->fieldCode,
			$first->parentTableCode,
			$first->parentFieldCode,
			new RlsConditionCollection($conjunctions),
		);
	}
}
