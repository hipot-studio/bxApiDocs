<?php

namespace Bitrix\Crm\Component\EntityDetails\ClientContacts;

use Bitrix\Crm\Binding\DealContactTable;
use Bitrix\Crm\Binding\LeadContactTable;
use Bitrix\Crm\CompanyTable;
use Bitrix\Crm\ContactTable;
use Bitrix\Crm\CustomerType;
use Bitrix\Crm\DealTable;
use Bitrix\Crm\FieldMultiTable;
use Bitrix\Crm\Format\PersonNameFormatter;
use Bitrix\Crm\Integration\OpenLineManager;
use Bitrix\Crm\Item;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\LeadTable;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\EditorAdapter;
use Bitrix\Crm\V2\Internal\Service\SystemField\LegacyHistoryGuard;
use Bitrix\Crm\V2\Internal\Service\SystemField\LegacySurfaceGuard;
use Bitrix\Main\PhoneNumber\Parser;
use CCrmComponentHelper;
use CCrmCompany;
use CCrmContact;
use CCrmFieldMulti;
use CCrmLead;
use CCrmOwnerType;

/**
 * The addresses of the communication buttons of the header of a card (call, e-mail, chat).
 *
 * In the mode of the window the block "Client" gets the data of the contacts of the window only (its size is
 * {@see ContactsWindow::getSize()}), while the header keeps the addresses of the company and of all the readable
 * contacts, as before. The header is prepared here by batches: the number of
 * queries does not depend on the number of the contacts.
 */
final class ClientHeaderPreparer
{
	private const MULTIFIELD_TYPES = ['PHONE', 'EMAIL', 'IM'];

	/**
	 * The addresses of the header of a legacy card (deal, lead, company) put into $entityData as prepareEntityData()
	 * of the card puts them: MULTIFIELD_DATA and, for the own addresses of a general lead and of a company, the
	 * fields of the top level (PHONE, EMAIL, ...).
	 * - deal: the company and the contacts;
	 * - lead: by $options['LEAD_CUSTOMER_TYPE'] (CustomerType): general - its own, returning - the company and the
	 *   contacts;
	 * - company: its own.
	 * $options['COPY_MODE'] - the card is a copy: the ids of the own addresses are the ids of new values.
	 * $options['READER_ID'] - the user the card is opened for: the addresses of the types closed to him in the
	 * record that holds them are left out ({@see CCrmComponentHelper::prepareMultifieldData()}).
	 *
	 * @param int[] $contactIds
	 */
	public function fillLegacy(
		int $ownerTypeId,
		int $ownerId,
		int $companyId,
		array $contactIds,
		array &$entityData,
		array $options = [],
	): void
	{
		$isCopyMode = ($options['COPY_MODE'] ?? false) === true;
		$readerId = (int)($options['READER_ID'] ?? 0);
		// a reader nothing may be hidden from costs no read of the settings
		$reader = $readerId > 0 && (new LegacyHistoryGuard())->mayCloseAnythingTo($readerId)
			? ['READER_ID' => $readerId]
			: []
		;

		if ($ownerTypeId === CCrmOwnerType::Deal)
		{
			if ($companyId > 0)
			{
				CCrmComponentHelper::prepareMultifieldData(
					CCrmOwnerType::Company,
					[$companyId],
					self::MULTIFIELD_TYPES,
					$entityData,
					$reader,
				);
			}
			CCrmComponentHelper::prepareMultifieldData(
				CCrmOwnerType::Contact,
				$contactIds,
				self::MULTIFIELD_TYPES,
				$entityData,
				$reader,
			);
		}
		elseif ($ownerTypeId === CCrmOwnerType::Lead)
		{
			$customerType = (int)($options['LEAD_CUSTOMER_TYPE'] ?? CustomerType::GENERAL);
			if ($customerType === CustomerType::GENERAL)
			{
				if ($ownerId > 0)
				{
					CCrmComponentHelper::prepareMultifieldData(
						CCrmOwnerType::Lead,
						[$ownerId],
						[],
						$entityData,
						[
							'ADD_TO_DATA_LEVEL' => true,
							'COPY_MODE' => $isCopyMode,
						] + $reader,
					);
				}
			}
			elseif ($customerType === CustomerType::RETURNING)
			{
				if ($companyId > 0)
				{
					CCrmComponentHelper::prepareMultifieldData(
						CCrmOwnerType::Company,
						[$companyId],
						self::MULTIFIELD_TYPES,
						$entityData,
						[
							'ADD_TO_DATA_LEVEL' => false,
							'COPY_MODE' => $isCopyMode,
						] + $reader,
					);
				}
				if (!empty($contactIds))
				{
					CCrmComponentHelper::prepareMultifieldData(
						CCrmOwnerType::Contact,
						$contactIds,
						self::MULTIFIELD_TYPES,
						$entityData,
						$reader,
					);
				}
			}
		}
		elseif ($ownerTypeId === CCrmOwnerType::Company)
		{
			if ($ownerId > 0)
			{
				CCrmComponentHelper::prepareMultifieldData(
					CCrmOwnerType::Company,
					[$ownerId],
					[],
					$entityData,
					[
						'ADD_TO_DATA_LEVEL' => true,
						'COPY_MODE' => $isCopyMode,
					] + $reader,
				);
			}
		}
	}

	/**
	 * The addresses of the header of a saved card, as at its opening, by type of address and owner:
	 * {"PHONE": {"<typeId>_<id>": [records]}, "EMAIL": ..., "IM": ...} - the format of MULTIFIELD_DATA and of the data
	 * of the communication buttons of the toolbar. The company and the contacts of the card are read here.
	 * The right to read the card is checked by the caller; the hidden clients have no addresses.
	 * The header is the one of the current user, as the opening shows it to him: no address of a type closed to him
	 * in the record that holds it, and none of the clients when a client field of the card is closed to him.
	 */
	public function prepareForOwner(ItemIdentifier $owner): array
	{
		$ownerTypeId = $owner->getEntityTypeId();
		$ownerId = $owner->getEntityId();
		if ($ownerId <= 0)
		{
			return [];
		}

		$readerId = $this->getReaderId();
		$reader = $readerId > 0 ? ['READER_ID' => $readerId] : [];

		if ($ownerTypeId === CCrmOwnerType::Deal)
		{
			$companyId = (int)(DealTable::getList([
				'select' => ['COMPANY_ID'],
				'filter' => ['=ID' => $ownerId],
			])->fetch()['COMPANY_ID'] ?? 0);

			return $this->withoutClientsClosedToReader($owner, $readerId, $this->prepareLegacy(
				$ownerTypeId,
				$ownerId,
				$companyId,
				DealContactTable::getDealContactIDs($ownerId),
				$reader,
			));
		}

		if ($ownerTypeId === CCrmOwnerType::Lead)
		{
			$customerType = CCrmLead::GetCustomerType($ownerId);
			if ($customerType !== CustomerType::RETURNING)
			{
				return $this->prepareLegacy(
					$ownerTypeId,
					$ownerId,
					0,
					[],
					['LEAD_CUSTOMER_TYPE' => $customerType] + $reader,
				);
			}

			$companyId = (int)(LeadTable::getList([
				'select' => ['COMPANY_ID'],
				'filter' => ['=ID' => $ownerId],
			])->fetch()['COMPANY_ID'] ?? 0);

			return $this->withoutClientsClosedToReader($owner, $readerId, $this->prepareLegacy(
				$ownerTypeId,
				$ownerId,
				$companyId,
				LeadContactTable::getLeadContactIDs($ownerId),
				['LEAD_CUSTOMER_TYPE' => $customerType] + $reader,
			));
		}

		if ($ownerTypeId === CCrmOwnerType::Company)
		{
			return $this->prepareLegacy($ownerTypeId, $ownerId, 0, [], $reader);
		}

		$factory = Container::getInstance()->getFactory($ownerTypeId);
		$item = $factory?->getItem($ownerId);
		if ($item === null)
		{
			return [];
		}

		if (CCrmOwnerType::isPossibleDynamicTypeId($ownerTypeId) && $factory->isMultiFieldsEnabled())
		{
			return $this->prepareSmartProcess($item);
		}

		return FieldMultiTable::rearrangeDataByTypesAndEntities(
			$this->prepareFactory($item, $this->getBoundContactIds($item)),
		);
	}

	/**
	 * The header of a smart process with addresses of its own and of its clients. For the current user, as
	 * {@see self::prepareFactory()}: no address of the clients when the client of the card is closed to him, and no
	 * address of a type closed to him in the client that holds it. The addresses of the record itself are never
	 * configurable.
	 */
	public function prepareSmartProcess(Item $item): array
	{
		if ($item->isNew())
		{
			return [];
		}

		$readerId = $this->getReaderId();
		// a reader nothing may be hidden from costs no read of the settings
		$mayClose = $readerId > 0 && (new LegacyHistoryGuard())->mayCloseAnythingTo($readerId);
		$reader = $mayClose ? ['READER_ID' => $readerId] : [];

		$entityTypeId = $item->getEntityTypeId();
		$entityData = [];
		$ownerKeys = [$entityTypeId . '_' . $item->getId()];
		CCrmComponentHelper::prepareMultifieldData(
			$entityTypeId, [$item->getId()], self::MULTIFIELD_TYPES, $entityData,
		);

		if (
			Container::getInstance()->getFactory($entityTypeId)?->isClientEnabled()
			&& !($mayClose && $this->isClientOfFactoryItemClosedToReader($item))
		)
		{
			$contactIds = $this->filterReadableContactIds($this->getBoundContactIds($item));
			CCrmComponentHelper::prepareMultifieldData(
				CCrmOwnerType::Contact, $contactIds, self::MULTIFIELD_TYPES, $entityData, $reader,
			);
			foreach ($contactIds as $contactId)
			{
				$ownerKeys[] = CCrmOwnerType::Contact . '_' . $contactId;
			}

			$companyId = $item->hasField(Item::FIELD_NAME_COMPANY_ID) ? (int)$item->getCompanyId() : 0;
			if ($companyId > 0 && $this->canReadCompany($companyId))
			{
				CCrmComponentHelper::prepareMultifieldData(
					CCrmOwnerType::Company, [$companyId], self::MULTIFIELD_TYPES, $entityData, $reader,
				);
				$ownerKeys[] = CCrmOwnerType::Company . '_' . $companyId;
			}
		}

		$header = [];
		foreach (self::MULTIFIELD_TYPES as $type)
		{
			foreach ($ownerKeys as $key)
			{
				$records = $entityData['MULTIFIELD_DATA'][$type][$key] ?? [];
				if ($records !== [])
				{
					foreach ($records as &$record)
					{
						$record['TITLE'] = (string)$record['TITLE'];
					}
					unset($record);
					$header[$type][$key] = $records;
				}
			}
		}

		return $header;
	}

	/**
	 * The flat list of the records of a card on the factory, as getCommunicationToolbarParameters()['multiFields']
	 * builds it from the data of the block: the company, then the contacts in the given order, each with its
	 * phones, e-mails and open line chats in the format of CCrmEntitySelectorHelper::PrepareEntityInfo()
	 * (ENTITY_EDITOR_FORMAT, NORMALIZE_MULTIFIELDS); phones and e-mails carry their OWNER.
	 * Hidden and deleted clients have no records. For the current user, as the block "Client" of the opening: no
	 * record at all when the client of the card is closed to him, and no address of a type closed to him in the
	 * client that holds it.
	 *
	 * @param int[] $contactIds
	 */
	public function prepareFactory(Item $item, array $contactIds): array
	{
		$readerId = $this->getReaderId();
		$mayClose = $readerId > 0 && (new LegacyHistoryGuard())->mayCloseAnythingTo($readerId);
		if ($mayClose && $this->isClientOfFactoryItemClosedToReader($item))
		{
			return [];
		}

		$owners = [];

		$companyId = $item->hasField(Item::FIELD_NAME_COMPANY_ID) ? (int)$item->getCompanyId() : 0;
		if ($companyId > 0 && $this->canReadCompany($companyId))
		{
			$title = $this->getCompanyTitles([$companyId])[$companyId] ?? null;
			if ($title !== null)
			{
				$owners[] = [CCrmOwnerType::Company, $companyId, $title];
			}
		}

		$titles = $this->getContactTitles($this->filterReadableContactIds($contactIds));
		foreach ($titles as $contactId => $title)
		{
			$owners[] = [CCrmOwnerType::Contact, $contactId, $title];
		}

		return $this->buildRecords($owners, $mayClose ? $readerId : 0);
	}

	private function getReaderId(): int
	{
		return (int)Container::getInstance()->getContext()->getUserId();
	}

	/**
	 * The client of a card on the factory is a composite of the company and the contacts: a part closed to the reader
	 * closes the whole block, as {@see EditorAdapter::prepareClientEntityData()} does at the opening.
	 */
	private function isClientOfFactoryItemClosedToReader(Item $item): bool
	{
		return in_array(
			EditorAdapter::FIELD_CLIENT,
			EditorAdapter::getUnavailableSystemFieldNames(
				$item->getEntityTypeId(),
				$item->getCategoryIdForPermissions(),
			),
			true,
		);
	}

	/**
	 * The header of a legacy card without the addresses of its clients when a client field of the card is closed to
	 * the reader - the way the card cuts its own data ({@see LegacySurfaceGuard::withoutMultifieldsOfClients()}).
	 */
	private function withoutClientsClosedToReader(ItemIdentifier $owner, int $readerId, array $header): array
	{
		if ($readerId <= 0 || $header === [])
		{
			return $header;
		}

		$closedClientTypeIds = (new LegacyHistoryGuard())->closedClientTypeIdsOfRecord(
			$owner->getEntityTypeId(),
			$owner->getEntityId(),
			$readerId,
		);
		if ($closedClientTypeIds === [])
		{
			return $header;
		}

		return LegacySurfaceGuard::withoutMultifieldsOfClients(['MULTIFIELD_DATA' => $header])['MULTIFIELD_DATA'] ?? [];
	}

	/**
	 * @param int[] $contactIds
	 */
	private function prepareLegacy(
		int $ownerTypeId,
		int $ownerId,
		int $companyId,
		array $contactIds,
		array $options = [],
	): array
	{
		$entityData = [];
		$this->fillLegacy($ownerTypeId, $ownerId, $companyId, $contactIds, $entityData, $options);

		return $entityData['MULTIFIELD_DATA'] ?? [];
	}

	/**
	 * @return int[] the contacts of the card in the order of the bindings, as the opening of the card has them
	 */
	private function getBoundContactIds(Item $item): array
	{
		if (!$item->hasField(Item::FIELD_NAME_CONTACT_BINDINGS))
		{
			return [];
		}

		$bindings = array_filter((array)$item->getContactBindings(), 'is_array');
		$order = static fn(array $binding): array => [(int)($binding['SORT'] ?? 0), (int)($binding['CONTACT_ID'] ?? 0)];
		usort($bindings, static fn(array $a, array $b): int => $order($a) <=> $order($b));

		return array_map(static fn(array $binding): int => (int)($binding['CONTACT_ID'] ?? 0), $bindings);
	}

	private function canReadCompany(int $companyId): bool
	{
		$permissions = Container::getInstance()->getUserPermissions();
		if (!$permissions->item()->canRead(CCrmOwnerType::Company, $companyId))
		{
			return false;
		}

		return !CCrmCompany::isMyCompany($companyId) || $permissions->myCompany()->canReadBaseFields($companyId);
	}

	/**
	 * @param int[] $contactIds
	 * @return int[]
	 */
	private function filterReadableContactIds(array $contactIds): array
	{
		$contactIds = array_values(array_unique(array_filter(
			array_map('intval', $contactIds),
			static fn(int $id): bool => $id > 0,
		)));
		if (empty($contactIds))
		{
			return [];
		}

		$permissions = Container::getInstance()->getUserPermissions()->item();
		$permissions->preloadPermissionAttributes(CCrmOwnerType::Contact, $contactIds);

		return array_values(array_filter(
			$contactIds,
			static fn(int $id): bool => $permissions->canRead(CCrmOwnerType::Contact, $id),
		));
	}

	/**
	 * @param int[] $companyIds
	 * @return array<int, string>
	 */
	private function getCompanyTitles(array $companyIds): array
	{
		$titles = [];
		$rows = CompanyTable::getList([
			'select' => ['ID', 'TITLE'],
			'filter' => ['@ID' => $companyIds],
		]);
		while ($row = $rows->fetch())
		{
			$titles[(int)$row['ID']] = (string)$row['TITLE'];
		}

		return $titles;
	}

	/**
	 * @param int[] $contactIds
	 * @return array<int, string> the formatted names of the existing contacts, in the given order
	 */
	private function getContactTitles(array $contactIds): array
	{
		if (empty($contactIds))
		{
			return [];
		}

		$names = [];
		$rows = ContactTable::getList([
			'select' => ['ID', 'HONORIFIC', 'NAME', 'SECOND_NAME', 'LAST_NAME'],
			'filter' => ['@ID' => $contactIds],
		]);
		while ($row = $rows->fetch())
		{
			$names[(int)$row['ID']] = $row;
		}

		$nameTemplate = PersonNameFormatter::getFormat();
		$titles = [];
		foreach ($contactIds as $contactId)
		{
			if (!isset($names[$contactId]))
			{
				continue;
			}

			$row = $names[$contactId];
			$titles[$contactId] = CCrmContact::PrepareFormattedName(
				[
					'HONORIFIC' => $row['HONORIFIC'] ?? '',
					'NAME' => $row['NAME'] ?? '',
					'LAST_NAME' => $row['LAST_NAME'] ?? '',
					'SECOND_NAME' => $row['SECOND_NAME'] ?? '',
				],
				$nameTemplate,
			);
		}

		return $titles;
	}

	/**
	 * @param array<int, array{0: int, 1: int, 2: string}> $owners [entity type id, entity id, title]
	 * @param int $readerId the user the types of the addresses are closed to by the client that holds them; 0 - none
	 */
	private function buildRecords(array $owners, int $readerId = 0): array
	{
		$idsByType = [];
		foreach ($owners as [$entityTypeId, $entityId])
		{
			$idsByType[$entityTypeId][] = $entityId;
		}

		$multifields = [];
		foreach ($idsByType as $entityTypeId => $entityIds)
		{
			$closedTypeIds = $readerId > 0
				? CCrmComponentHelper::getClosedMultifieldTypeIds($entityTypeId, $entityIds, $readerId)
				: []
			;
			$multifields[$entityTypeId] = $this->getMultifields($entityTypeId, $entityIds, $closedTypeIds);
		}

		$allIds = [];
		foreach ($multifields as $byOwner)
		{
			foreach ($byOwner as $rows)
			{
				foreach ($rows as $row)
				{
					$allIds[] = (int)$row['ID'];
				}
			}
		}
		$phoneCountryList = CCrmFieldMulti::GetPhoneCountryList($allIds);

		$records = [];
		foreach ($owners as [$entityTypeId, $entityId, $title])
		{
			$entityTypeName = CCrmOwnerType::ResolveName($entityTypeId);
			foreach ($multifields[$entityTypeId][$entityId] ?? [] as $row)
			{
				$records[] = $this->buildRecord(
					$row,
					$entityTypeId,
					$entityTypeName,
					$entityId,
					$title,
					$phoneCountryList,
				);
			}
		}

		return $records;
	}

	/**
	 * @param int[] $entityIds
	 * @param array<int, list<string>> $closedTypeIds entityId => the types of the addresses left out
	 * @return array<int, array[]> the phones, e-mails and open line chats by owner, in the order of their ids
	 */
	private function getMultifields(int $entityTypeId, array $entityIds, array $closedTypeIds = []): array
	{
		$result = [];
		$rows = FieldMultiTable::getList([
			'select' => ['ID', 'ELEMENT_ID', 'TYPE_ID', 'VALUE_TYPE', 'VALUE', 'COMPLEX_ID'],
			'filter' => [
				'=ENTITY_ID' => CCrmOwnerType::ResolveName($entityTypeId),
				'@ELEMENT_ID' => $entityIds,
				'@TYPE_ID' => self::MULTIFIELD_TYPES,
			],
			'order' => ['ID' => 'ASC'],
		]);
		while ($row = $rows->fetch())
		{
			if ($row['TYPE_ID'] === 'IM' && !OpenLineManager::isImOpenLinesValue($row['VALUE']))
			{
				continue;
			}

			$elementId = (int)$row['ELEMENT_ID'];
			if (in_array($row['TYPE_ID'], $closedTypeIds[$elementId] ?? [], true))
			{
				continue;
			}

			$result[$elementId][] = $row;
		}

		return $result;
	}

	private function buildRecord(
		array $row,
		int $entityTypeId,
		string $entityTypeName,
		int $entityId,
		string $title,
		array $phoneCountryList,
	): array
	{
		$isOpenLine = OpenLineManager::isImOpenLinesValue($row['VALUE']);
		$record = [
			// the legacy list of multifields reads the id as a string
			'ID' => (string)$row['ID'],
			'ENTITY_ID' => $entityId,
			'ENTITY_TYPE_NAME' => $entityTypeName,
			'TYPE_ID' => $row['TYPE_ID'],
			'VALUE_TYPE' => $row['VALUE_TYPE'],
			'VALUE' => $row['VALUE'],
			'VALUE_EXTRA' => [
				'COUNTRY_CODE' => $phoneCountryList[(int)$row['ID']] ?? '',
			],
			'VALUE_FORMATTED' => $row['TYPE_ID'] === 'PHONE'
				? Parser::getInstance()->parse($row['VALUE'])->format()
				: $row['VALUE']
			,
			'COMPLEX_ID' => $row['COMPLEX_ID'],
			'COMPLEX_NAME' => CCrmFieldMulti::GetEntityNameByComplex($row['COMPLEX_ID'], false),
			'TITLE' => $isOpenLine ? OpenLineManager::getOpenLineTitle($row['VALUE']) : '',
		];

		if ($row['TYPE_ID'] === 'PHONE' || $row['TYPE_ID'] === 'EMAIL')
		{
			$record['OWNER'] = [
				'ID' => $entityId,
				'TYPE_ID' => $entityTypeId,
				'TITLE' => $title,
			];
		}

		return $record;
	}
}
