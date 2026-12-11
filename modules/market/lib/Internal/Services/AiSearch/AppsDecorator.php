<?php

declare(strict_types=1);

namespace Bitrix\Market\Internal\Services\AiSearch;

use Bitrix\Main\Loader;
use Bitrix\Rest\Marketplace\Client;

final class AppsDecorator
{
	public function __construct(
		private readonly \Bitrix\Market\Internal\Services\ApplicationPricePolicyService $priceProvider
			= new \Bitrix\Market\Internal\Services\ApplicationPricePolicyService(),
	)
	{
	}

	public function decorate(array $apps): array
	{
		$priceProvider = $this->priceProvider;
		$subscriptionAvailable = Loader::includeModule('rest') && Client::isSubscriptionAvailable();

		foreach ($apps as $key => $app)
		{
			$app = $priceProvider->projectApplication($app);
			$app['IS_SUBSCRIPTION_AVAILABLE'] = $subscriptionAvailable ? 'Y' : 'N';
			$apps[$key] = $app;
		}

		return $apps;
	}
}
