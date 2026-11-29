<?php

namespace Bitrix\Sign\Item\B2e\GoskeyReplacement;

use Bitrix\Main\Type\DateTime;

/**
 * Normalized live connection of one tax id, after representative codes are mapped.
 */
final readonly class Connection
{
	/**
	 * @param \Bitrix\Sign\Type\ProviderCode::* $code
	 */
	public function __construct(
		public string $uid,
		public string $code,
		public ?DateTime $dateCreate,
		public ?DateTime $expires,
	)
	{
	}
}
