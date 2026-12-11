<?php

declare(strict_types=1);

namespace Bitrix\Market\Internal\Services;

use Bitrix\Market\Internal\Enum\InstalledApplicationGroup;
use Bitrix\Market\Internal\Integration\Bitrix24\InstalledApplicationPolicy;
use Bitrix\Market\Internal\Integration\Rest\InstalledApplicationSource;
use Bitrix\Market\PricePolicy;

final class ApplicationPricePolicyService
{
	private ?bool $active = null;

	private ?array $immuneCodes = null;

	public function __construct(
		private readonly InstalledApplicationPolicy $policy = new InstalledApplicationPolicy(),
		private readonly InstalledApplicationSource $source = new InstalledApplicationSource(),
	)
	{
	}

	public function projectApplication(array $app, ?string $trustedGroup = null): array
	{
		$app['PRICE_POLICY'] = PricePolicy::getByApp($app);
		unset($app['PRICE_POLICY_DISPLAY']);
		$displayPolicy = $trustedGroup === null
			? $this->getDisplayPolicy((string)($app['CODE'] ?? ''))
			: $this->getInstalledGroupDisplayPolicy($trustedGroup);
		if ($displayPolicy !== null)
		{
			$app['PRICE_POLICY_DISPLAY'] = $displayPolicy;
			$app['PRICE_POLICY'] = $displayPolicy;
		}
		$app['PRICE_POLICY_NAME'] = PricePolicy::getName($app['PRICE_POLICY']);
		$app['PRICE_POLICY_BLUE'] = $app['PRICE_POLICY'] === PricePolicy::SUBSCRIPTION;

		return $app;
	}

	public function getDisplayPolicy(string $canonicalCode): ?string
	{
		if (!$this->isActive())
		{
			return null;
		}

		$this->immuneCodes ??= array_fill_keys($this->source->getImmuneCodes(), true);

		return isset($this->immuneCodes[$canonicalCode]) ? PricePolicy::FREE : '';
	}

	public function getInstalledGroupDisplayPolicy(string $group): ?string
	{
		if (!in_array($group, InstalledApplicationGroup::values(), true))
		{
			throw new \InvalidArgumentException('Invalid installed application group.');
		}

		if (!$this->isActive())
		{
			return null;
		}

		return $group === InstalledApplicationGroup::Immune->value ? PricePolicy::FREE : '';
	}

	private function isActive(): bool
	{
		return $this->active ??= $this->policy->isActive();
	}
}
