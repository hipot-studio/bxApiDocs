<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Integrations\Rest\Marketplace;

class MarketDefaultAppService
{
	/**
	 * Get list of applications to install
	 *
	 * @return array Array of apps with 'code' and 'version' keys
	 */
	public function getAppsToInstall(): array
	{
		return [];

		// if region === 'ru'

//		return [
//			[
//				'code' => 'bitrix.app1459',
//				'version' => 1,
//				'checkHash' => '15d79d248f0aa23a0aa3597777af9a9a',
//				'installHash' => 'f04f45729225696522ae3cff4bacf1de',
//			],
//		];
	}
}
