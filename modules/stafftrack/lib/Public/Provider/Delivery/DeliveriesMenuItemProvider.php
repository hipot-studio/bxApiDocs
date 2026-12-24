<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider\Delivery;

use Bitrix\Main\Localization\Loc;
use Bitrix\StaffTrack\Public\Services\Delivery\DeliveriesMenuCounter;

class DeliveriesMenuItemProvider
{
	public const PAGE_PATH = 'stafftrack/deliveries/';
	private const MENU_ITEM_ID = 'menu_stafftrack_deliveries';

	/**
	 * Returns the top-level left menu item of the deliveries section, or an empty array
	 * when the section is unavailable to the user. The item holds the code of its counter and no number: the menu is
	 * cached, and it reads the number of the user by the code, see {@see DeliveriesMenuCounter}.
	 *
	 * @param int $userId
	 * @return array
	 */
	public function getMenuItem(int $userId): array
	{
		if (!$this->isFeatureAvailable($userId))
		{
			return [];
		}

		return [
			Loc::getMessage('STAFFTRACK_DELIVERIES_MENU_ITEM_TITLE'),
			$this->getSiteDir() . self::PAGE_PATH,
			[],
			['menu_item_id' => self::MENU_ITEM_ID, 'counter_id' => DeliveriesMenuCounter::CODE],
			'',
		];
	}

	protected function isFeatureAvailable(int $userId): bool
	{
		return $this->availabilityProvider()->isAvailable($userId);
	}

	protected function availabilityProvider(): DeliveriesAvailabilityProvider
	{
		return new DeliveriesAvailabilityProvider();
	}

	protected function getSiteDir(): string
	{
		return defined('SITE_DIR') ? SITE_DIR : '/';
	}
}
