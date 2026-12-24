<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Integration\Bitrix24;

use Bitrix\Bitrix24\Public\Provider\License\VibePlusPolicyProvider;
use Bitrix\Main\Loader;

class PurchasePromoter
{
	public function getCode(string $vibeErrorCode): ?string
	{
		return match ($vibeErrorCode)
		{
			'MARKETPLACE_REQUIRED' => 'limit_subscription_market_access_buy_marketplus',
			'KZ_PAID_ONLY',
			'UZ_PAID_ONLY',
			'BY_PAID_ONLY',
			'INT_TARIFF_REQUIRED',
			'INT_VIBE_PLUS_REQUIRED' => $this->isVibePlusTariffLine()
				? 'limit_why_pay_tariff_vibe'
				: 'limit_why_pay_tariff',
			default => null,
		};
	}

	protected function isVibePlusTariffLine(): bool
	{
		return Loader::includeModule('bitrix24') && (new VibePlusPolicyProvider())->isActive();
	}
}
