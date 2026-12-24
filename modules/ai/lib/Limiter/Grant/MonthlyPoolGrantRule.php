<?php

declare(strict_types=1);

namespace Bitrix\AI\Limiter\Grant;

/**
 * Grants the full monthly limit once per rank of the edition: an upgrade within a month starts the pool
 * from the total spent so far. Pure, without the database: the caller persists the result under its own lock.
 */
final class MonthlyPoolGrantRule
{
	/**
	 * Returns the grant of the period after a write to the pool on the given rank.
	 *
	 * No row of the period or a rank above the reached one takes the current total as the base. The same
	 * or a lower rank keeps the row as it is, so a repeated rank grants nothing.
	 *
	 * @param MonthlyPoolGrant|null $row Stored grant of the period.
	 * @param int $rank Rank of the current edition.
	 * @param int $total Current pool total of the period.
	 * @return MonthlyPoolGrant
	 */
	public function apply(?MonthlyPoolGrant $row, int $rank, int $total): MonthlyPoolGrant
	{
		if ($row === null || $rank > $row->maxRank)
		{
			return new MonthlyPoolGrant($total, $rank);
		}

		return $row;
	}

	/**
	 * Returns the usage of the period to compare with the quota of the current edition.
	 *
	 * Below the reached rank the base is not applied: the rest is counted from the full total of the month.
	 *
	 * @param MonthlyPoolGrant $grant Grant of the period.
	 * @param int $rank Rank of the current edition.
	 * @param int $total Current pool total of the period.
	 * @return int
	 */
	public function effectiveUsage(MonthlyPoolGrant $grant, int $rank, int $total): int
	{
		if ($rank < $grant->maxRank)
		{
			return $total;
		}

		return max(0, $total - $grant->base);
	}
}
