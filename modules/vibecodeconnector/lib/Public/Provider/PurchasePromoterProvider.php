<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Public\Provider;

use Bitrix\Vibecodeconnector\Internal\Integration\Bitrix24\PurchasePromoter;

final class PurchasePromoterProvider
{
	public function getCode(string $vibeErrorCode): ?string
	{
		return (new PurchasePromoter())->getCode($vibeErrorCode);
	}
}
