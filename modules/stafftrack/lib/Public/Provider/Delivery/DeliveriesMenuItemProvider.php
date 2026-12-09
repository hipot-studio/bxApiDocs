<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider\Delivery;

use Bitrix\Main\Localization\Loc;

class DeliveriesMenuItemProvider
{
	public const PAGE_PATH = 'stafftrack/deliveries/';
	private const MENU_ITEM_ID = 'menu_stafftrack_deliveries';

	/**
	 * Returns the top-level left menu item of the deliveries section, or an empty array
	 * when the section is unavailable to the user.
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
			['menu_item_id' => self::MENU_ITEM_ID],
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
