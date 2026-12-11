<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Public\Service\SystemField;

use Bitrix\Crm\Feature;
use Bitrix\Crm\Feature\SystemFieldAvailability;
use Bitrix\Crm\Feature\SystemFieldDescription;

/**
 * Tells whether the system field settings work on this portal. Build a fresh one on every read and do
 * not take it from the service locator: an instance from there lives until the end of the process and
 * answers with the value it memoized first, so a walk over the states of the switches would never see
 * the next one. The memo below belongs to the instance and spares the repeated reads of one caller.
 *
 * `true` means the setting works, `false` means the portal behaves as it did before the release. The
 * answer belongs to the portal and stays the same for the whole request: it follows the switch alone
 * and never the state of a neighbour module.
 *
 * This is the only place the state is read from: reading the option of the module or asking the switch
 * class from a surface bypasses the memoization.
 */
final class SystemFieldFeature
{
	/** @var array<string, bool> */
	private array $memo = [];

	/**
	 * Is the availability setting of a system field switched on.
	 *
	 * @return bool
	 */
	public function isAvailabilityEnabled(): bool
	{
		return $this->isEnabled(SystemFieldAvailability::class);
	}

	/**
	 * Is the description setting of a system field switched on.
	 *
	 * @return bool
	 */
	public function isDescriptionEnabled(): bool
	{
		return $this->isEnabled(SystemFieldDescription::class);
	}

	private function isEnabled(string $featureId): bool
	{
		if (!array_key_exists($featureId, $this->memo))
		{
			$this->memo[$featureId] = Feature::enabled($featureId);
		}

		return $this->memo[$featureId];
	}
}
