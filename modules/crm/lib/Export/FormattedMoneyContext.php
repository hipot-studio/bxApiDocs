<?php

namespace Bitrix\Crm\Export;

final class FormattedMoneyContext
{
	/**
	 * Carries the original amount and the currency format used by the export adapter.
	 *
	 * @param int|float $amount
	 * @param string $currencyId
	 * @param array<string, mixed> $formatSnapshot
	 */
	public function __construct(
		public readonly int|float $amount,
		public readonly string $currencyId,
		public readonly array $formatSnapshot,
	)
	{
	}
}
