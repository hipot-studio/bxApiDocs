<?php

declare(strict_types=1);

namespace Bitrix\AI\Limiter\Grant;

/**
 * The grant of a monthly pool period: the pool total at the last upgrade and the highest rank of the month.
 */
final readonly class MonthlyPoolGrant
{
	public function __construct(
		public int $base,
		public int $maxRank,
	)
	{
	}

	public function equals(?self $other): bool
	{
		return $other !== null
			&& $this->base === $other->base
			&& $this->maxRank === $other->maxRank
		;
	}
}
