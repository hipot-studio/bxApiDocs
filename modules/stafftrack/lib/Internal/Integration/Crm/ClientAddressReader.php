<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Integration\Crm;

use Bitrix\Crm\V2\Public\Entity\Address\OwnerAddress;
use Bitrix\Crm\V2\Public\OwnerType;
use Bitrix\Crm\V2\Public\Provider\Address\OwnerAddressProvider;
use Bitrix\Main\Loader;
use Bitrix\Main\ObjectNotFoundException;

/**
 * The address a new visit of a deal is prefilled with: the standard field «Address» of the primary contact of the
 * deal, and when the deal has no contact, the contact has no address or the user may not read the contact — the one
 * of the company of the deal ({@see DealReader::addressOwnersOf()}). Other contacts of the deal are not asked. The
 * address is read with the CRM permissions of the user through the owner address provider of CRM V2 Public: a client
 * the user may not read has no address.
 *
 * The provider answers no coordinates, so the address comes without them; the form finds the place on the map.
 *
 * @phpstan-type ClientAddress array{
 *     text: string,
 *     latitude: float|null,
 *     longitude: float|null,
 * }
 */
class ClientAddressReader
{
	/** The type of the standard field «Address» of a company and a contact, EntityAddressType::Primary of CRM. */
	private const PRIMARY_ADDRESS_TYPE = 1;

	/** The fields of an address in the order they are written in one line. */
	private const TEXT_FIELDS = [
		'address1',
		'address2',
		'city',
		'region',
		'province',
		'postalCode',
		'country',
	];

	public function __construct(
		private readonly DealReader $dealReader = new DealReader(),
	)
	{
	}

	/**
	 * @return ClientAddress|null null when neither the contact nor the company of the deal gives an address the user
	 *     may read, the deal is gone or crm is absent
	 */
	public function forDeal(int $userId, int $dealId): ?array
	{
		$owners = $this->dealReader->addressOwnersOf($dealId);
		if ($owners === null || !Loader::includeModule('crm'))
		{
			return null;
		}

		$address = $this->addressOf(OwnerType::CONTACT, $owners['contactId'], $userId)
			?? $this->addressOf(OwnerType::COMPANY, $owners['companyId'], $userId)
		;
		if ($address === null)
		{
			return null;
		}

		return [
			'text' => $this->textOf($address),
			'latitude' => null,
			'longitude' => null,
		];
	}

	/**
	 * The address of one client, null when there is no client, it has no address or the user may not read it.
	 */
	private function addressOf(int $ownerTypeId, ?int $ownerId, int $userId): ?OwnerAddress
	{
		if ($ownerId === null || $ownerId <= 0)
		{
			return null;
		}

		try
		{
			$addresses = (new OwnerAddressProvider())->getList(
				$ownerTypeId,
				$ownerId,
				$userId,
				self::PRIMARY_ADDRESS_TYPE,
			);
		}
		catch (ObjectNotFoundException)
		{
			return null;
		}

		return $this->pick($addresses);
	}

	/**
	 * The address stored on the client itself goes first, the one of a requisite after it; of equals — the least.
	 *
	 * @param list<OwnerAddress> $addresses in the order of identifiers
	 */
	private function pick(array $addresses): ?OwnerAddress
	{
		$picked = null;
		foreach ($addresses as $address)
		{
			if ($address->isEmpty())
			{
				continue;
			}

			if ($address->getRequisiteId() === 0)
			{
				return $address;
			}

			$picked ??= $address;
		}

		return $picked;
	}

	private function textOf(OwnerAddress $address): string
	{
		$values = $address->toArray();
		$parts = [];
		foreach (self::TEXT_FIELDS as $field)
		{
			$value = trim((string)($values[$field] ?? ''));
			if ($value !== '')
			{
				$parts[] = $value;
			}
		}

		return implode(', ', $parts);
	}
}
