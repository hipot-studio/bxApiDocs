<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Integration\Bitrix24;

use Bitrix\Bitrix24\Feature;
use Bitrix\Bitrix24\Public\Provider\License\VibePlusPolicyProvider;
use Bitrix\Main\Application;
use Bitrix\Main\DB\ConnectionException;
use Bitrix\Main\DB\SqlQueryException;
use Bitrix\Main\Loader;
use Bitrix\Rest\Marketplace\Client;

class TariffAccessService
{
	public function getRestAccessAvailability(): ?bool
	{
		if (!$this->hasBitrix24() || $this->isSubscriptionAccess())
		{
			return null;
		}

		return $this->isRestAccessAvailableByTariffFeatures();
	}

	public function isRestAccessAvailableByTariffFeatures(): bool
	{
		return $this->hasBitrix24() && $this->isRestFeatureEnabled();
	}

	public function isVibePlusTariffLineAvailable(): bool
	{
		try
		{
			return $this->hasBitrix24() && $this->readVibePlusTariffLineAvailability();
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	protected function readVibePlusTariffLineAvailability(): bool
	{
		return (new VibePlusPolicyProvider())->isActive();
	}

	public function getMarketApplicationLimit(): ?int
	{
		if (!$this->hasBitrix24())
		{
			return null;
		}

		try
		{
			$rawLimit = $this->getRawMarketApplicationLimit();
		}
		catch (ConnectionException|SqlQueryException)
		{
			return null;
		}

		if (is_int($rawLimit))
		{
			return $rawLimit >= -1 ? $rawLimit : null;
		}

		if (!is_string($rawLimit) || preg_match('/^-?\d+$/D', $rawLimit) !== 1)
		{
			return null;
		}

		$limit = filter_var($rawLimit, FILTER_VALIDATE_INT);

		return is_int($limit) && $limit >= -1 ? $limit : null;
	}

	public function isUserWebhookDenied(): bool
	{
		return $this->hasBitrix24() && $this->isSubscriptionAccess()
			? !Client::isSubscriptionAvailable()
			: $this->getRestAccessAvailability() === false
		;
	}

	protected function isSubscriptionAccess(): bool
	{
		return Client::isSubscriptionAccess() && Application::getInstance()->getLicense()->getRegion() === 'ru';
	}

	protected function hasBitrix24(): bool
	{
		return Loader::includeModule('bitrix24');
	}

	protected function isRestFeatureEnabled(): bool
	{
		return Feature::isFeatureEnabled('rest_access');
	}

	protected function getRawMarketApplicationLimit(): mixed
	{
		return Feature::getVariable('market_application_limit');
	}
}
