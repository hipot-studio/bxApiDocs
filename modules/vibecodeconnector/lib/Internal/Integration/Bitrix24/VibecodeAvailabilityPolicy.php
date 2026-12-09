<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Integration\Bitrix24;

use Bitrix\Bitrix24\Feature;
use Bitrix\Main\Application;
use Bitrix\Main\Loader;
use Bitrix\Rest\Marketplace\Client;

class VibecodeAvailabilityPolicy
{
	private const VIBECODE_FEATURE = 'vibecode';

	private readonly bool $isModuleIncluded;

	public function __construct(?bool $isModuleIncluded = null)
	{
		$this->isModuleIncluded = $isModuleIncluded ?? Loader::includeModule('bitrix24');
	}

	public function getAvailability(): ?bool
	{
		$region = Application::getInstance()->getLicense()->getRegion();
		if ($region === 'ru' && Loader::includeModule('rest') && Client::isSubscriptionAvailable())
		{
			return true;
		}

		if (!$this->isModuleIncluded)
		{
			return null;
		}

		if (
			in_array($region, ['by', 'kz', 'uz'], true)
			&& (\CBitrix24::isLicensePaid() || \CBitrix24::IsNfrLicense() || \CBitrix24::IsDemoLicense())
		)
		{
			return true;
		}

		return $this->isFeatureEnabled(self::VIBECODE_FEATURE);
	}

	protected function isFeatureEnabled(string $feature): bool
	{
		return Feature::isFeatureEnabled($feature);
	}
}
