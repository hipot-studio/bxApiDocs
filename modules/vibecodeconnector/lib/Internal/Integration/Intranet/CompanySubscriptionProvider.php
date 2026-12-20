<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Integration\Intranet;

use Bitrix\Main\Loader;

final class CompanySubscriptionProvider
{
	public function getForCurrentUser(): array
	{
		$data = ['delivery' => 'box', 'market' => ['isAvailable' => false]];
		try
		{
			if (Loader::includeModule('bitrix24'))
			{
				$data['delivery'] = 'cloud';
				$data = array_merge($data, (new \Bitrix\Bitrix24\Public\Provider\LicenseBillingProvider())
					->getForCurrentUser());
			}
			elseif (Loader::includeModule('intranet') && Loader::includeModule('rest'))
			{
				$data['market'] = (new \Bitrix\Intranet\License\Widget\Content\Market())->getConfiguration();
			}
		}
		catch (\Throwable)
		{
			// Subscription failure must not hide the independent balance.
		}

		return $data;
	}
}
