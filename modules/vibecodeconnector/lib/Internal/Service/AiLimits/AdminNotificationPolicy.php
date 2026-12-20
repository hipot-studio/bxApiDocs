<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\AiLimits;

final class AdminNotificationPolicy
{
	public function isAvailable(array $view): bool
	{
		if (($view['scope'] ?? null) !== 'company' || ($view['availability'] ?? null) !== 'fresh'
			|| ($view['ui']['eligible'] ?? false) !== true || ($view['ui']['isAdmin'] ?? true) !== false
			|| !in_array($view['state'] ?? null, ['warning', 'exhausted'], true))
		{
			return false;
		}
		if (($view['ui']['canPay'] ?? false) !== true)
		{
			return true;
		}

		$billing = $view['companyBilling'] ?? null;
		if (is_array($billing))
		{
			$market = $billing['market'] ?? [];
			return ($billing['vibePlus']['tariffState'] ?? null) === 'vibe_plus'
				|| (($market['isAvailable'] ?? false) === true && ($market['isExpired'] ?? true) === false
					&& (($market['isPaid'] ?? false) === true || ($market['isDemo'] ?? false) === true));
		}

		return ($view['subscription']['active'] ?? false) === true;
	}
}
