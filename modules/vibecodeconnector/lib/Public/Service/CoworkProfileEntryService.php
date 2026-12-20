<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Public\Service;

use Bitrix\Main\Config\Feature;
use Bitrix\Main\Engine\UrlManager;
use Bitrix\Vibecodeconnector\Internal\Config\Feature\CoworkProfileEntry;
use Bitrix\Vibecodeconnector\Internal\Service\Endpoint\EndpointUrlGuard;
use Bitrix\Vibecodeconnector\Internal\Service\Endpoint\VibecodeUrlProvider;

class CoworkProfileEntryService
{
	public function __construct(
		private readonly VibecodeUrlProvider $urlProvider = new VibecodeUrlProvider(),
	) {
	}

	public function isEnabled(): bool
	{
		return Feature::isEnabled(CoworkProfileEntry::class);
	}

	/**
	 * @return array{loginUrl: string, downloadUrl: string}
	 */
	public function getLinks(): array
	{
		$endpointUrl = $this->urlProvider->getEndpointUrl();
		(new EndpointUrlGuard())->assertValid($endpointUrl);

		return [
			'loginUrl' => UrlManager::getInstance()->create('vibecodeconnector.Cabinet.coworkDesktop')->getUri(),
			'downloadUrl' => rtrim($endpointUrl, '/') . '/cowork-download',
		];
	}
}
