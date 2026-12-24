<?php

namespace Bitrix\BIConnector\Internal\Services\TableLink;

use Bitrix\BIConnector\Internal\Repository\TableLinkRepository;
use Bitrix\Main\Error;

/**
 * Whether a link fits the graph of the saved links: it closes no cycle and keeps the chain of links within the
 * depth. A node met twice ends the walk, so broken data cannot loop it: above the parent it is a cycle, below the
 * child the walk only stops.
 */
final class TableLinkGraph
{
	public const MAX_DEPTH = 2;

	private readonly TableLinkRepository $repository;

	public function __construct(
		?TableLinkRepository $repository = null,
		private readonly int $maxDepth = self::MAX_DEPTH,
	)
	{
		$this->repository = $repository ?? new TableLinkRepository();
	}

	/**
	 * @param string $tableCode The child table; its own saved link is the one being replaced.
	 * @param string $parentTableCode
	 * @param int|null $depthBelow getDepthBelow() of the table, when the caller checks several parents of it;
	 *     null - read here.
	 *
	 * @return Error|null CYCLE or TOO_DEEP, null when the link fits.
	 */
	public function check(string $tableCode, string $parentTableCode, ?int $depthBelow = null): ?Error
	{
		$depthAbove = 0;
		$visited = [$parentTableCode => true];
		$current = $parentTableCode;
		while (true)
		{
			if ($current === $tableCode)
			{
				return TableLinkError::create(TableLinkError::CYCLE, ['tableCode' => $tableCode]);
			}

			$link = $this->repository->findByTableCode($current);
			if ($link === null)
			{
				break;
			}

			// a parent already in a saved cycle gives the new child an invalid chain too
			if (isset($visited[$link->getParentTableCode()]))
			{
				return TableLinkError::create(TableLinkError::CYCLE, ['tableCode' => $tableCode]);
			}

			$current = $link->getParentTableCode();
			$visited[$current] = true;
			$depthAbove++;
		}

		$depth = $depthAbove + 1 + ($depthBelow ?? $this->getDepthBelow($tableCode));
		if ($depth > $this->maxDepth)
		{
			return TableLinkError::create(
				TableLinkError::TOO_DEEP,
				['depth' => $depth, 'limit' => $this->maxDepth],
			);
		}

		return null;
	}

	/**
	 * The number of links in the longest chain of the children below the table.
	 */
	public function getDepthBelow(string $tableCode): int
	{
		$depth = 0;
		$visited = [$tableCode => true];
		$level = [$tableCode];
		while ($level !== [])
		{
			$next = [];
			foreach ($this->repository->findByParentTableCodes($level) as $link)
			{
				$childCode = $link->getTableCode();
				if (!isset($visited[$childCode]))
				{
					$visited[$childCode] = true;
					$next[] = $childCode;
				}
			}

			if ($next === [])
			{
				break;
			}

			$depth++;
			$level = $next;
		}

		return $depth;
	}
}
