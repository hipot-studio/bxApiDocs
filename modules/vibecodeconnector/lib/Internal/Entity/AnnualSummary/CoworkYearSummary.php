<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Entity\AnnualSummary;

final class CoworkYearSummary
{
	public function __construct(
		public readonly int $year,
		public readonly bool $loaded,
		public readonly array $users,
	)
	{
	}
}
