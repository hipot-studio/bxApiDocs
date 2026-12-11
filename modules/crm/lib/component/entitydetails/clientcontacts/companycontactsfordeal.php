<?php

namespace Bitrix\Crm\Component\EntityDetails\ClientContacts;

use Bitrix\Crm\Binding\ContactCompanyTable;
use Bitrix\Crm\Binding\DealContactTable;
use Bitrix\Crm\Service\Container;
use CCrmDeal;
use CCrmOwnerType;

/**
 * The contacts a deal gets with a chosen company: the contacts of the last deal of the user with the company,
 * which are in the company now, or else the contacts of the company. A contact the user cannot read is not given.
 */
final class CompanyContactsForDeal
{
	private const LAST_DEALS_LIMIT = 5;
	private const PERMISSIONS_PRELOAD_CHUNK = 100;

	/**
	 * @return int[] the ids of the contacts in the order of the deal or of the company
	 */
	public function resolve(int $companyId, int $userId): array
	{
		if ($companyId <= 0 || $userId <= 0)
		{
			return [];
		}

		$companyContactIds = ContactCompanyTable::getCompanyContactIDs($companyId);
		$isInCompany = array_flip($companyContactIds);

		foreach ($this->readLastDealIds($companyId, $userId) as $dealId)
		{
			$contactIds = array_values(array_filter(
				DealContactTable::getDealContactIDs($dealId),
				static fn(int $id): bool => isset($isInCompany[$id]),
			));
			$contactIds = $this->filterReadable($contactIds, $userId);
			if (!empty($contactIds))
			{
				return $contactIds;
			}
		}

		return $this->filterReadable($companyContactIds, $userId);
	}

	/**
	 * @return int[]
	 */
	private function readLastDealIds(int $companyId, int $userId): array
	{
		$dbResult = CCrmDeal::GetListEx(
			['ID' => 'DESC'],
			[
				'=COMPANY_ID' => $companyId,
				'=ASSIGNED_BY_ID' => $userId,
				'CHECK_PERMISSIONS' => 'N',
			],
			false,
			['nTopCount' => self::LAST_DEALS_LIMIT],
			['ID'],
		);

		$ids = [];
		while ($row = $dbResult->Fetch())
		{
			$ids[] = (int)$row['ID'];
		}

		return $ids;
	}

	/**
	 * @param int[] $contactIds
	 * @return int[]
	 */
	private function filterReadable(array $contactIds, int $userId): array
	{
		$permissions = Container::getInstance()->getUserPermissions($userId)->item();

		$readableIds = [];
		foreach (array_chunk($contactIds, self::PERMISSIONS_PRELOAD_CHUNK) as $chunk)
		{
			// one query by a chunk instead of one by a contact: the company may have thousands of them
			$permissions->preloadPermissionAttributes(CCrmOwnerType::Contact, $chunk);
			foreach ($chunk as $id)
			{
				if ($permissions->canRead(CCrmOwnerType::Contact, $id))
				{
					$readableIds[] = $id;
				}
			}
		}

		return $readableIds;
	}
}
