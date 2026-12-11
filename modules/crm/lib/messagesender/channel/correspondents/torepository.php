<?php

namespace Bitrix\Crm\MessageSender\Channel\Correspondents;

use Bitrix\Crm\Item;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Service\SystemField\LegacyHistoryGuard;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\InvalidOperationException;

final class ToRepository
{
	private int $userId;
	private bool $checkPermissions = true;

	private ?array $toListByType = null;
	private ?array $holderOrder = null;

	public static function create(ItemIdentifier $item): self
	{
		return new self($item);
	}

	private function __construct(
		private readonly ItemIdentifier $item,
	)
	{
		$this->userId = Container::getInstance()->getContext()->getUserId();
	}

	private function __clone(): void
	{
	}

	public function setCheckPermissions(bool $checkPermissions): self
	{
		$this->checkPermissions = $checkPermissions;
		$this->resetCache();

		return $this;
	}

	public function setUserId(int $userId): self
	{
		$this->userId = $userId;
		$this->resetCache();

		return $this;
	}

	public function getItemIdentifier(): ItemIdentifier
	{
		return $this->item;
	}

	/**
	 * @return To[]
	 */
	public function getAll(): array
	{
		$this->loadIfNeeded();

		return $this->prioritizeToList(array_merge(...array_values($this->toListByType)));
	}

	/**
	 * @return array<string, To[]>
	 */
	public function getAllSeparatedByType(): array
	{
		$this->loadIfNeeded();

		return $this->toListByType;
	}

	/**
	 * @return To[]
	 */
	public function getListByType(string $typeId, ?string $valueTypeId = null): array
	{
		$this->loadIfNeeded();

		$toList = $this->toListByType[$typeId] ?? [];
		if (empty($toList))
		{
			return [];
		}

		if ($valueTypeId !== null)
		{
			$toList = array_filter($toList, fn(To $to) => $to->getAddress()->getValueType() === $valueTypeId);
		}

		return $toList;
	}

	public function getFirstByType(string $typeId, ?string $valueTypeId = null): ?To
	{
		$list = $this->getListByType($typeId, $valueTypeId);

		return array_shift($list);
	}

	private function resetCache(): void
	{
		$this->toListByType = null;
		$this->holderOrder = null;
	}

	private function loadIfNeeded(): void
	{
		$this->toListByType ??= $this->load();
	}

	private function load(): array
	{
		$permissions = Container::getInstance()->getUserPermissions($this->userId);

		if ($this->checkPermissions && !$permissions->item()->canReadItemIdentifier($this->item))
		{
			return [];
		}

		$holders = self::getCommunicationsHolders($this->item);
		if ($this->checkPermissions)
		{
			foreach ($holders as $entityTypeId => &$itemIds)
			{
				$permissions->item()->preloadPermissionAttributes($entityTypeId, $itemIds);
				$itemIds = array_filter($itemIds, fn(int $id) => $permissions->item()->canRead($entityTypeId, $id));
			}
		}
		unset($itemIds);

		if (empty($holders))
		{
			return [];
		}

		if (
			\CCrmOwnerType::isPossibleDynamicTypeId($this->item->getEntityTypeId())
			&& isset($holders[$this->item->getEntityTypeId()])
		)
		{
			$this->holderOrder = [];
			foreach ($holders as $entityTypeId => $itemIds)
			{
				foreach ($itemIds as $id)
				{
					$holder = new ItemIdentifier($entityTypeId, $id);
					$this->holderOrder[$holder->getHash()] = count($this->holderOrder);
				}
			}
		}

		// A recipient closed to the reader is offered by no channel; a sending past the permissions has no reader.
		$guard = new LegacyHistoryGuard();
		$mayClose = $this->checkPermissions && $this->userId > 0 && $guard->mayCloseAnythingTo($this->userId);
		$closedClientTypeIds = $mayClose
			? $guard->closedClientTypeIdsOfRecord(
				$this->item->getEntityTypeId(),
				$this->item->getEntityId(),
				$this->userId,
			)
			: []
		;

		// What is closed is asked first, by the types: the addresses of a closed client are not read at all.
		$holders = self::withoutClosedClients($this->item, $holders, $closedClientTypeIds);
		$toList = self::toListOfHolders($this->item, $holders);
		$closed = $mayClose && $toList !== []
			? $guard->closedRecipients(
				array_map(self::recipientOf(...), $toList),
				self::recordsOf($this->item),
				$this->userId,
				$closedClientTypeIds,
			)
			: []
		;

		$toListByType = [];
		foreach ($toList as $index => $to)
		{
			if (!isset($closed[$index]))
			{
				$toListByType[$to->getAddress()->getTypeId()][] = $to;
			}
		}

		return array_map($this->prioritizeToList(...), $toListByType);
	}

	/**
	 * The addresses of the records that hold them, read by one query per entity type.
	 *
	 * @param array<int, int[]> $holders entityTypeId => itemIds
	 * @return list<To>
	 */
	private static function toListOfHolders(ItemIdentifier $record, array $holders): array
	{
		$storage = Container::getInstance()->getMultifieldStorage();

		$toList = [];
		foreach ($holders as $entityTypeId => $multipleEntityIds)
		{
			if (empty($multipleEntityIds))
			{
				continue;
			}

			$multifieldsForMultipleOwners = $storage->getForMultipleOwners($entityTypeId, $multipleEntityIds);

			foreach ($multifieldsForMultipleOwners as $entityId => $multifields)
			{
				foreach ($multifields as $value)
				{
					$toList[] = new To(
						$record,
						new ItemIdentifier($entityTypeId, $entityId),
						$value,
					);
				}
			}
		}

		return $toList;
	}

	/**
	 * The holders without the clients of the types closed to the reader in the record; the record itself is
	 * named by the reader and stays.
	 *
	 * @param array<int, int[]> $holders entityTypeId => itemIds
	 * @param array<int, true> $closedClientTypeIds
	 * @return array<int, int[]>
	 */
	private static function withoutClosedClients(
		ItemIdentifier $record,
		array $holders,
		array $closedClientTypeIds,
	): array
	{
		foreach ($holders as $entityTypeId => $itemIds)
		{
			if (isset($closedClientTypeIds[(int)$entityTypeId]))
			{
				$holders[$entityTypeId] = array_filter(
					$itemIds,
					static fn ($id): bool => (int)$entityTypeId === $record->getEntityTypeId()
						&& (int)$id === $record->getEntityId(),
				);
			}
		}

		return $holders;
	}

	/**
	 * @return array{ENTITY_TYPE_ID: int, ENTITY_ID: int, TYPE: string}
	 */
	private static function recipientOf(To $to): array
	{
		return [
			'ENTITY_TYPE_ID' => $to->getAddressSource()->getEntityTypeId(),
			'ENTITY_ID' => $to->getAddressSource()->getEntityId(),
			'TYPE' => (string)$to->getAddress()->getTypeId(),
		];
	}

	/**
	 * @return list<array{ENTITY_TYPE_ID: int, ENTITY_ID: int}>
	 */
	private static function recordsOf(?ItemIdentifier $record): array
	{
		return $record === null ? [] : [[
			'ENTITY_TYPE_ID' => $record->getEntityTypeId(),
			'ENTITY_ID' => $record->getEntityId(),
		]];
	}

	/**
	 * The recipients the reader may neither be offered nor address from the record - the one rule of
	 * {@see LegacyHistoryGuard::closedRecipients()}, asked in the shape of this module. Without a record only
	 * the type of the address is looked at. A hit without a user composes nothing for a reader.
	 *
	 * @internal
	 * @param array<int|string, array<string, mixed>> $recipients `ENTITY_TYPE_ID`, `ENTITY_ID` and `TYPE` of each
	 * @return array<int|string, true> the keys of the closed recipients
	 */
	public static function closedRecipients(?ItemIdentifier $record, array $recipients, ?int $readerId = null): array
	{
		$readerId ??= (int)Container::getInstance()->getContext()->getUserId();
		if ($readerId <= 0 || $recipients === [])
		{
			return [];
		}

		return (new LegacyHistoryGuard())->closedRecipients($recipients, self::recordsOf($record), $readerId);
	}

	/**
	 * {@see self::closedRecipients()} for the records of one type asked about one type of an address (an e-mail,
	 * a phone, a messenger): the ones whose addresses of the type are no addresses to the reader.
	 *
	 * @internal
	 * @param array<int|string, mixed> $holderIds
	 * @return array<int, true> the identifiers of the records
	 */
	public static function holderIdsOfClosedAddressType(
		int $holderTypeId,
		array $holderIds,
		string $addressTypeId,
		?int $readerId = null,
	): array
	{
		$recipients = [];
		foreach ($holderIds as $holderId)
		{
			$recipients[(int)$holderId] = [
				'ENTITY_TYPE_ID' => $holderTypeId,
				'ENTITY_ID' => (int)$holderId,
				'TYPE' => $addressTypeId,
			];
		}

		return self::closedRecipients(null, $recipients, $readerId);
	}

	/**
	 * {@see self::closedRecipients()} for one record asked about several types of an address: the types whose
	 * addresses in the record are no addresses to the reader.
	 *
	 * @internal
	 * @param list<string> $addressTypeIds
	 * @return array<string, true> the closed types
	 */
	public static function closedAddressTypeIds(
		int $holderTypeId,
		int $holderId,
		array $addressTypeIds,
		?int $readerId = null,
	): array
	{
		$recipients = [];
		foreach ($addressTypeIds as $addressTypeId)
		{
			$recipients[(string)$addressTypeId] = [
				'ENTITY_TYPE_ID' => $holderTypeId,
				'ENTITY_ID' => $holderId,
				'TYPE' => (string)$addressTypeId,
			];
		}

		return self::closedRecipients(null, $recipients, $readerId);
	}

	/**
	 * The types of the clients (a contact, a company) of a record that are neither offered nor accepted as
	 * the recipients of what the reader composes from the record: the client field that holds them is closed
	 * to him. A hit without a user composes nothing for a reader.
	 *
	 * @internal
	 * @return array<int, true>
	 */
	public static function closedClientTypeIds(ItemIdentifier $record, ?int $readerId = null): array
	{
		$readerId ??= (int)Container::getInstance()->getContext()->getUserId();
		if ($readerId <= 0)
		{
			return [];
		}

		return (new LegacyHistoryGuard())->closedClientTypeIdsOfRecord(
			$record->getEntityTypeId(),
			$record->getEntityId(),
			$readerId,
		);
	}

	/**
	 * Whether a record named as a recipient is closed to the reader who composes from the record
	 * ({@see self::closedRecipients()}); the type of the address (a phone, an e-mail) where the surface knows it.
	 *
	 * @internal
	 */
	public static function isClosedRecipient(
		ItemIdentifier $record,
		int $recipientTypeId,
		int $recipientId,
		?int $readerId = null,
		string $addressTypeId = '',
	): bool
	{
		$recipient = ['ENTITY_TYPE_ID' => $recipientTypeId, 'ENTITY_ID' => $recipientId, 'TYPE' => $addressTypeId];

		return self::closedRecipients($record, [$recipient], $readerId) !== [];
	}

	/**
	 * {@see self::isClosedRecipient()} for the recipients of one message: whether any of them is closed.
	 *
	 * @internal
	 * @param list<array<string, mixed>> $recipients `ENTITY_TYPE_ID`, `ENTITY_ID` and `TYPE` of each
	 */
	public static function hasClosedRecipient(ItemIdentifier $record, array $recipients, ?int $readerId = null): bool
	{
		return self::closedRecipients($record, $recipients, $readerId) !== [];
	}

	/**
	 * {@see self::hasClosedRecipient()} for the records of one message, each record asked by itself: whether any of
	 * the recipients is closed to the reader in any of them. One guard answers for all the records, and the pipelines
	 * of the holders of the addresses are read before the first of them: once for the message, never per record.
	 *
	 * @internal
	 * @param list<ItemIdentifier> $records
	 * @param list<array<string, mixed>> $recipients `ENTITY_TYPE_ID`, `ENTITY_ID` and `TYPE` of each
	 */
	public static function hasClosedRecipientInSomeRecord(
		array $records,
		array $recipients,
		?int $readerId = null,
	): bool
	{
		$readerId ??= (int)Container::getInstance()->getContext()->getUserId();
		$guard = new LegacyHistoryGuard();
		if ($readerId <= 0 || $records === [] || $recipients === [] || !$guard->mayCloseAnythingTo($readerId))
		{
			return false;
		}

		$guard->readPipelinesOfHolders($recipients, $readerId);
		foreach ($records as $record)
		{
			if ($guard->closedRecipients($recipients, self::recordsOf($record), $readerId) !== [])
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * {@see self::isClosedRecipient()} for a recipient named by the identifier of its address (a phone, an e-mail).
	 *
	 * @internal
	 */
	public static function isClosedRecipientAddress(ItemIdentifier $record, int $addressId, ?int $readerId = null): bool
	{
		$readerId ??= (int)Container::getInstance()->getContext()->getUserId();
		$guard = new LegacyHistoryGuard();
		if ($addressId <= 0 || $readerId <= 0 || !$guard->mayCloseAnythingTo($readerId))
		{
			return false;
		}

		// What is closed is asked first, by the types: no address is read for a reader nothing of the record is
		// closed to, and the addresses of a closed client are read for nobody.
		$holders = self::getCommunicationsHolders($record);
		$closedClientTypeIds = $guard->closedClientTypeIdsOfRecord(
			$record->getEntityTypeId(),
			$record->getEntityId(),
			$readerId,
		);
		$holderList = [];
		foreach ($holders as $entityTypeId => $itemIds)
		{
			foreach ($itemIds as $itemId)
			{
				$holderList[] = ['ENTITY_TYPE_ID' => (int)$entityTypeId, 'ENTITY_ID' => (int)$itemId];
			}
		}
		if (
			$closedClientTypeIds === []
			&& array_filter($guard->closedCommunicationTypesOfHolders($holderList, $readerId)) === []
		)
		{
			return false;
		}

		$holders = self::withoutClosedClients($record, $holders, $closedClientTypeIds);
		foreach (self::toListOfHolders($record, $holders) as $to)
		{
			if ((int)$to->getAddress()->getId() === $addressId)
			{
				return $guard->closedRecipients(
					[self::recipientOf($to)],
					self::recordsOf($record),
					$readerId,
					$closedClientTypeIds,
				) !== [];
			}
		}

		// Not among the addresses the reader may write to from the record: with a client of the record closed
		// to him, it is refused whoever holds it, so the answer tells no address of the closed client apart.
		return $closedClientTypeIds !== [];
	}

	/**
	 * @param ItemIdentifier $source
	 * @return Array<int, int[]> entityTypeId => itemIds
	 */
	private static function getCommunicationsHolders(ItemIdentifier $source): array
	{
		if ($source->getEntityTypeId() === \CCrmOwnerType::Order)
		{
			return self::getCommunicationsHoldersForOrder($source);
		}

		if (!\CCrmOwnerType::isUseFactoryBasedApproach($source->getEntityTypeId()))
		{
			return [];
		}

		$sourceItem = self::fetchItem($source->getEntityTypeId(), $source->getEntityId());
		if (!$sourceItem)
		{
			return [];
		}

		$result = [
			\CCrmOwnerType::Contact => [],
			\CCrmOwnerType::Company => [],
			\CCrmOwnerType::Lead => [],
		];

		$factory = Container::getInstance()->getFactory($source->getEntityTypeId());
		$hasOwnMultifields = \CCrmOwnerType::isPossibleDynamicTypeId($source->getEntityTypeId())
			&& $factory->isMultiFieldsEnabled();
		if ($hasOwnMultifields)
		{
			$result = [$source->getEntityTypeId() => [$source->getEntityId() => $source->getEntityId()]] + $result;
			if (!$factory->isClientEnabled())
			{
				return $result;
			}
		}

		if (isset($result[$source->getEntityTypeId()]))
		{
			$result[$source->getEntityTypeId()][$source->getEntityId()] = $source->getEntityId();
		}

		if ($sourceItem->hasField(Item::FIELD_NAME_COMPANY_ID) && $sourceItem->getCompanyId() > 0)
		{
			$result[\CCrmOwnerType::Company][$sourceItem->getCompanyId()] = $sourceItem->getCompanyId();
		}

		if (
			$sourceItem->hasField(Item\Contact::FIELD_NAME_COMPANY_IDS)
			&& !empty($sourceItem->get(Item\Contact::FIELD_NAME_COMPANY_IDS))
		)
		{
			foreach ($sourceItem->get(Item\Contact::FIELD_NAME_COMPANY_IDS) as $companyId)
			{
				if ((int)$companyId > 0)
				{
					$result[\CCrmOwnerType::Company][$companyId] = (int)$companyId;
				}
			}
		}

		if ($sourceItem->hasField(Item::FIELD_NAME_CONTACT_ID) && $sourceItem->getContactId() > 0)
		{
			$result[\CCrmOwnerType::Contact][$sourceItem->getContactId()] = $sourceItem->getContactId();
		}

		if ($sourceItem->hasField(Item::FIELD_NAME_CONTACT_IDS) && !empty($sourceItem->getContactIds()))
		{
			foreach ($sourceItem->getContactIds() as $contactId)
			{
				if ((int)$contactId > 0)
				{
					$result[\CCrmOwnerType::Contact][$contactId] = (int)$contactId;
				}
			}
		}

		if ($hasOwnMultifields && $sourceItem->hasField(Item::FIELD_NAME_CONTACT_BINDINGS))
		{
			$bindings = $sourceItem->getContactBindings();
			$order = static fn(array $binding): array => [(int)($binding['SORT'] ?? 0), (int)($binding['CONTACT_ID'] ?? 0)];
			usort($bindings, static fn(array $a, array $b): int => $order($a) <=> $order($b));
			$result[\CCrmOwnerType::Contact] = [];
			foreach ($bindings as $binding)
			{
				$contactId = (int)($binding['CONTACT_ID'] ?? 0);
				if ($contactId > 0)
				{
					$result[\CCrmOwnerType::Contact][$contactId] = $contactId;
				}
			}
		}

		return $result;
	}

	/**
	 * @param ItemIdentifier $source
	 * @return Array<int, int[]> entityTypeId => itemIds
	 * @throws ArgumentException
	 */
	private static function getCommunicationsHoldersForOrder(ItemIdentifier $source): array
	{
		if ($source->getEntityTypeId() !== \CCrmOwnerType::Order)
		{
			throw new ArgumentException('Cant process anything but order in this method');
		}

		$dbRes = \Bitrix\Crm\Order\ContactCompanyCollection::getList([
			'select' => ['ENTITY_ID', 'ENTITY_TYPE_ID'],
			'filter' => [
				'=ORDER_ID' => $source->getEntityId(),
				'=IS_PRIMARY' => 'Y'
			]
		]);

		$result = [
			\CCrmOwnerType::Contact => [],
			\CCrmOwnerType::Company => [],
		];

		while ($entity = $dbRes->fetch())
		{
			$entityTypeId = (int)($entity['ENTITY_TYPE_ID'] ?? 0);
			if (!isset($result[$entityTypeId]))
			{
				continue;
			}

			$entityId = (int)($entity['ENTITY_ID'] ?? 0);
			if ($entityId <= 0)
			{
				continue;
			}

			$result[$entityTypeId][$entityId] = $entityId;
		}

		return $result;
	}

	private static function fetchItem(int $entityTypeId, int $id): ?Item
	{
		$factory = Container::getInstance()->getFactory($entityTypeId);
		if (!$factory || !\CCrmOwnerType::isUseFactoryBasedApproach($entityTypeId))
		{
			return null;
		}

		$possibleSelect = [
			Item::FIELD_NAME_ID,
			Item::FIELD_NAME_CONTACT_ID,
			Item::FIELD_NAME_CONTACT_IDS,
			Item::FIELD_NAME_COMPANY_ID,
			Item\Contact::FIELD_NAME_COMPANY_IDS,
		];
		if (\CCrmOwnerType::isPossibleDynamicTypeId($entityTypeId) && $factory->isMultiFieldsEnabled())
		{
			$possibleSelect[] = Item::FIELD_NAME_CONTACT_BINDINGS;
		}

		$filteredSelect = array_filter($possibleSelect, $factory->isFieldExists(...));
		if (empty($filteredSelect))
		{
			throw new InvalidOperationException('We have no fields to select, it should be impossible');
		}

		$items = $factory->getItems([
			'select' => $filteredSelect,
			'filter' => [
				'=ID' => $id,
			],
		]);

		return array_shift($items);
	}

	private function prioritizeToList(array $toList): array
	{
		static $entityPriority = [
			\CCrmOwnerType::Company => 100,
			\CCrmOwnerType::Contact => 50,
			\CCrmOwnerType::Lead => 10,
		];

		usort($toList, function(To $a, To $b) use ($entityPriority) {
			if ($this->holderOrder !== null)
			{
				return $this->holderOrder[$a->getAddressSource()->getHash()]
					<=> $this->holderOrder[$b->getAddressSource()->getHash()];
			}

			$priorityA = $entityPriority[$a->getAddressSource()->getEntityTypeId()] ?? 0;
			$priorityB = $entityPriority[$b->getAddressSource()->getEntityTypeId()] ?? 0;

			if ($priorityA === $priorityB)
			{
				return $a->getAddressSource()->getEntityId() <=> $b->getAddressSource()->getEntityId();
			}

			return $priorityA <=> $priorityB;
		});

		return $toList;
	}
}
