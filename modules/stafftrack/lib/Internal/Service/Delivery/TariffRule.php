<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery;

use Bitrix\Main\DI\ServiceLocator;
use Bitrix\StaffTrack\Internal\Integration\Bitrix24\PortalEnvironment;

/**
 * Whether the tariff of the portal lets the section of deliveries in: the box always, the cloud on a tariff of the
 * Pro, Enterprise or demo family. Any other family of the cloud, a new one included, is refused.
 */
class TariffRule
{
	private const ALLOWED_CLOUD_FAMILIES = ['pro', 'ent', 'demo'];

	/**
	 * @param PortalEnvironment|null $environment without one, the environment of ServiceLocator is read on every call
	 */
	public function __construct(private readonly ?PortalEnvironment $environment = null)
	{
	}

	/**
	 * Returns true for the box and for the cloud on a tariff of the Pro, Enterprise or demo family.
	 *
	 * @return bool
	 */
	public function isAllowed(): bool
	{
		$environment = $this->environment ?? ServiceLocator::getInstance()->get(PortalEnvironment::class);
		if (!$environment->isCloud())
		{
			return true;
		}

		return in_array($environment->getLicenseFamily(), self::ALLOWED_CLOUD_FAMILIES, true);
	}
}
