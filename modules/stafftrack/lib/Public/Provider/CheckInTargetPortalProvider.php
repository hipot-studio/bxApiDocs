<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider;

use Bitrix\Main\DI\ServiceLocator;
use Bitrix\StaffTrack\Internal\Integration\Bitrix24\PortalEnvironment;

/**
 * Whether the portal is a target of the defaults of the check-in: there the options of the check-in nobody has set
 * read as on.
 */
class CheckInTargetPortalProvider
{
	private const TARGET_CLOUD_LICENSE_FAMILIES = ['pro', 'ent', 'demo'];

	/**
	 * @param PortalEnvironment|null $environment without one, the environment of ServiceLocator is read on every call
	 */
	public function __construct(private readonly ?PortalEnvironment $environment = null)
	{
	}

	/**
	 * Returns true for the box of a time-bound (subscription) edition and for the cloud on a tariff of the Pro,
	 * Enterprise or Demo family; the edition of the cloud is not read.
	 *
	 * @return bool
	 */
	public function isTargetPortal(): bool
	{
		$environment = $this->environment ?? ServiceLocator::getInstance()->get(PortalEnvironment::class);
		if (!$environment->isCloud())
		{
			return $environment->isTimeBoundEdition();
		}

		return in_array($environment->getLicenseFamily(), self::TARGET_CLOUD_LICENSE_FAMILIES, true);
	}
}
