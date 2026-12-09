<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Integration\Crm;

use Bitrix\Crm\V2\Public\Provider\Item\AccessMode;
use Bitrix\Crm\V2\Public\Provider\Item\CompanyProvider;
use Bitrix\Crm\V2\Public\Provider\Item\ContactProvider;
use Bitrix\Main\Loader;

/**
 * Names of CRM clients, companies and contacts, read with the CRM permissions of the user: a client the user
 * cannot read does not come back at all.
 */
class ClientReader
{
	public const TYPE_COMPANY = 'company';
	public const TYPE_CONTACT = 'contact';

	private const COMPANY_SELECT = ['title'];
	private const CONTACT_SELECT = ['name', 'secondName', 'lastName'];

	/**
	 * Returns the names of the clients of one type that the user can read in CRM.
	 *
	 * @param int $userId
	 * @param string $type {@see self::TYPE_COMPANY} or {@see self::TYPE_CONTACT}; any other type has no clients
	 * @param int[] $ids
	 * @return array<int, string> client id => name; clients the user cannot read and clients that are gone are
	 *     absent
	 */
	public function names(int $userId, string $type, array $ids): array
	{
		$ids = array_values(array_unique(array_filter(
			array_map('intval', $ids),
			static fn (int $id): bool => $id > 0,
		)));
		if ($ids === [] || !Loader::includeModule('crm'))
		{
			return [];
		}

		$provider = match ($type)
		{
			self::TYPE_COMPANY => new CompanyProvider(),
			self::TYPE_CONTACT => new ContactProvider(),
			default => null,
		};
		if ($provider === null)
		{
			return [];
		}

		$items = $provider
			->withAccessCheck($userId, AccessMode::Filter)
			->getByIds($ids, $type === self::TYPE_COMPANY ? self::COMPANY_SELECT : self::CONTACT_SELECT)
		;

		$names = [];
		foreach ($items as $item)
		{
			$names[(int)$item->getId()] = $item->getCaption();
		}

		return $names;
	}
}
