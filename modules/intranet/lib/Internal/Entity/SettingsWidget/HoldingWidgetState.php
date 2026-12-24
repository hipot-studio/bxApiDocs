<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Entity\SettingsWidget;

use Bitrix\Bitrix24\Public\Entity\Holding\AffiliateProfiledCollection;

class HoldingWidgetState
{
	public function __construct(
		public readonly bool $isHolding,
		public readonly AffiliateProfiledCollection $affiliates,
		public readonly bool $canBeHolding,
		public readonly bool $canBeAffiliate,
		public readonly bool $isBound,
	)
	{
	}
}
