<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\Licensing;

use Bitrix\Vibecodeconnector\Internal\Exception\ProvisioningFailedException;
use Bitrix\Vibecodeconnector\Internal\Integration\Bitrix24\VibecodeAvailabilityPolicy;
use Bitrix\Vibecodeconnector\Internal\Integration\Rest\ProvisioningAccessPolicy;
use Bitrix\Vibecodeconnector\Internal\Service\Provisioning\EntryPoint;

final class ProvisioningAccessGate
{
	public const ERROR_CODE = 'FEATURE_NOT_AVAILABLE_ON_CURRENT_PLAN';
	public const ERROR_MESSAGE = 'Feature is not available on the current plan.';

	public function __construct(
		private readonly VibecodeAvailabilityPolicy $vibecodeAvailabilityPolicy = new VibecodeAvailabilityPolicy(),
		private readonly ?ProvisioningAccessPolicy $restProvisioningPolicy = null,
	)
	{
	}

	public function ensureVibeCodeAvailable(int $userId = 0): void
	{
		if ($this->vibecodeAvailabilityPolicy->getAvailability() === false)
		{
			throw new ProvisioningFailedException(
				self::ERROR_MESSAGE,
				self::ERROR_CODE,
			);
		}
	}

	public function ensureApiKeyProvisioningAvailable(EntryPoint $entryPoint, int $userId = 0): void
	{
		if ($entryPoint->isCowork())
		{
			$this->getRestProvisioningPolicy()->ensureRestModuleAvailable();

			return;
		}

		$this->ensureRestProvisioningAvailable($entryPoint, $userId);
	}

	public function ensureRestProvisioningAvailable(EntryPoint $entryPoint, int $userId = 0): void
	{
		$availability = $this->vibecodeAvailabilityPolicy->getAvailability();
		if ($availability === false)
		{
			throw new ProvisioningFailedException(self::ERROR_MESSAGE, self::ERROR_CODE);
		}

		$restPolicy = $this->getRestProvisioningPolicy();
		if ($entryPoint->isCowork())
		{
			$restPolicy->ensureRestModuleAvailable();

			return;
		}

		$restPolicy->ensureAvailable($availability !== true);
	}

	private function getRestProvisioningPolicy(): ProvisioningAccessPolicy
	{
		return $this->restProvisioningPolicy ?? new ProvisioningAccessPolicy();
	}
}
