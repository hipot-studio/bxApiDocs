<?php

namespace Bitrix\Sign\Item\B2e\GoskeyReplacement;

/**
 * One company-provider row from the safe state list (API-01).
 */
final readonly class ConnectionState
{
	public function __construct(
		public string $uid,
		public bool $exists,
		public bool $deleted,
		public ?int $expires,
		public ?string $taxId,
	)
	{
	}
}
