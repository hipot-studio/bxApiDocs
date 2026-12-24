<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Limiter;

use Bitrix\AI\Integration\Baas\BaasTokenService;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;

class BaasQueryService
{
	public function isBaasHasActivePackage(): bool
	{
		$service = $this->getBaasTokenService();

		return $service !== null
			&& $service->isAvailable()
			&& $service->hasPackage()
			&& $service->isActualExpirationDate();
	}

	public function isAvailable(): bool
	{
		$service = $this->getBaasTokenService();

		return $service !== null
			&& $service->isAvailable();
	}

	public function isMarketAvailable(): bool
	{
		$service = $this->getBaasTokenService();

		return $service !== null
			&& $service->isAvailable()
			&& $service->isMarketAvailable();
	}

	public function canConsume(int $units = 1): bool
	{
		return $this->getBaasTokenService()?->canConsume($units) === true;
	}

	public function consume(int $units = 1): bool
	{
		return $this->getBaasTokenService()?->consume($units)->isSuccess() === true;
	}

	private function getBaasTokenService(): ?BaasTokenService
	{
		if (!Loader::includeModule('ai'))
		{
			return null;
		}

		return ServiceLocator::getInstance()->get(BaasTokenService::class);
	}
}
