<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice;

use Bitrix\Disk\Document\Vibeoffice\Cloud\CloudAutoConnectJournal;
use Bitrix\Disk\Document\Vibeoffice\Cloud\CloudEligibility;
use Bitrix\Disk\Internal\Service\Environment;
use Bitrix\Main\DI\ServiceLocator;

final class PortalReadiness
{
	public static function isConnecting(): bool
	{
		$locator = ServiceLocator::getInstance();
		$environment = $locator->get(Environment::class);
		if (!$environment->isCloudPortal() || !Feature::isEnabledOnPortal())
		{
			return false;
		}
		$configuration = $locator->get('disk.vibeofficeConfiguration');

		return !$configuration->hasReadableCredentials()
			&& (new CloudEligibility($environment, $configuration))
				->isLocallyEligible(CloudAutoConnectJournal::read())
		;
	}
}
