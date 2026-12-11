<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Repository\Tracking;

use Bitrix\Crm\Tracking\Internals\SiteB24Table;
use Bitrix\Main\SystemException;

/**
 * The exclusions of the sites of Bitrix24 from the call tracker, in the table the screen and the tracker of legacy
 * read: a row per site and kind, the kind being IS_SHOP.
 *
 * The exclusions are changed site by site. The screen replaces the whole set of a kind on save
 * (SiteB24Table::deleteByShopField()); that would erase the exclusions of the sites the user does not see, so it
 * is never done here.
 *
 * @internal
 */
final class SiteB24Repository
{
	/**
	 * @return list<int> the IDs of the excluded sites of landing; a site is excluded by any of its rows, whatever
	 * its kind, as the tracker reads them
	 */
	public function listExcludedIds(): array
	{
		$rows = SiteB24Table::getList([
			'select' => ['LANDING_SITE_ID'],
		]);

		$siteIds = [];
		while ($row = $rows->fetch())
		{
			$siteIds[(int)$row['LANDING_SITE_ID']] = true;
		}

		return array_keys($siteIds);
	}

	/**
	 * Adds the row of the site and kind unless it is there already.
	 *
	 * @throws SystemException
	 */
	public function exclude(int $landingSiteId, bool $isShop): void
	{
		$primary = ['LANDING_SITE_ID' => $landingSiteId, 'IS_SHOP' => $isShop ? 'Y' : 'N'];
		if ($this->rowsOf($primary) !== [])
		{
			return;
		}

		$result = SiteB24Table::add($primary);
		if (!$result->isSuccess())
		{
			throw new SystemException(
				'Failed to exclude the site of Bitrix24: ' . implode('; ', $result->getErrorMessages()),
			);
		}
	}

	/**
	 * Deletes the rows of the site, of both kinds.
	 *
	 * @throws SystemException
	 */
	public function include(int $landingSiteId): void
	{
		foreach ($this->rowsOf(['LANDING_SITE_ID' => $landingSiteId]) as $primary)
		{
			$result = SiteB24Table::delete($primary);
			if (!$result->isSuccess())
			{
				throw new SystemException(
					'Failed to take the exclusion of the site of Bitrix24 off: '
					. implode('; ', $result->getErrorMessages()),
				);
			}
		}
	}

	/**
	 * @param array{LANDING_SITE_ID: int, IS_SHOP?: string} $match
	 * @return list<array{LANDING_SITE_ID: int, IS_SHOP: string}> the primary keys of the matching rows
	 */
	private function rowsOf(array $match): array
	{
		$filter = [];
		foreach ($match as $field => $value)
		{
			$filter['=' . $field] = $value;
		}

		$rows = SiteB24Table::getList([
			'select' => ['LANDING_SITE_ID', 'IS_SHOP'],
			'filter' => $filter,
		]);

		$primaries = [];
		while ($row = $rows->fetch())
		{
			$primaries[] = [
				'LANDING_SITE_ID' => (int)$row['LANDING_SITE_ID'],
				'IS_SHOP' => (string)$row['IS_SHOP'],
			];
		}

		return $primaries;
	}
}
