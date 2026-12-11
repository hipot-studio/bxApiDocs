<?php

declare(strict_types=1);

namespace Bitrix\Market\Public\Provider;

use Bitrix\Market\Internal\Integration\Bitrix24\InstalledApplicationPolicy;
use Bitrix\Market\Internal\Integration\Rest\InstalledApplicationSource;
use Bitrix\Market\Internal\Services\ApplicationPricePolicyService;

final class ApplicationPricePolicyProvider
{
	private readonly ApplicationPricePolicyService $service;

	public function __construct(
		InstalledApplicationPolicy $policy = new InstalledApplicationPolicy(),
		InstalledApplicationSource $source = new InstalledApplicationSource(),
	)
	{
		$this->service = new ApplicationPricePolicyService($policy, $source);
	}

	public function projectApplication(array $app, ?string $trustedGroup = null): array
	{
		return $this->service->projectApplication($app, $trustedGroup);
	}

	public function getDisplayPolicy(string $canonicalCode): ?string
	{
		return $this->service->getDisplayPolicy($canonicalCode);
	}

	public function getInstalledGroupDisplayPolicy(string $group): ?string
	{
		return $this->service->getInstalledGroupDisplayPolicy($group);
	}
}
